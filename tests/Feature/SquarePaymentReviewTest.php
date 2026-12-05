<?php

namespace Tests\Feature;

use App\Jobs\SendEmail;
use App\Mail\SquarePaymentNeedsReview;
use App\Mail\WeeklyWorkplan;
use App\Models\InvoicePaymentAllocation;
use App\Models\Payment;
use App\Models\SquareIgnoredPayment;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\SquarePaymentReview;
use App\Services\WeeklyWorkplanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class SquarePaymentReviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_completed_unallocated_square_eftpos_payments_need_review(): void
    {
        $unallocated = $this->squarePayment();
        $this->squarePayment(['gateway_status' => 'PENDING']);
        $this->squarePayment(['gateway_status' => 'FAILED']);
        $this->squarePayment(['gateway_provider' => null]);
        $this->squarePayment(['payment_method' => Payment::PAYMENT_METHOD_BANK_TRANSFER]);
        $this->squarePayment(['square_payment_id' => null]);
        $this->squarePayment(['total_amount' => 0]);
        $this->squarePayment(['square_refunded_money_amount' => 4200]);
        $ignored = $this->squarePayment();
        SquareIgnoredPayment::query()->create(['square_payment_id' => $ignored->square_payment_id]);
        $refunded = $this->squarePayment();
        Payment::factory()->create([
            'kind' => Payment::KIND_REFUND,
            'refund_of_payment_id' => $refunded->id,
            'total_amount' => 42,
        ]);
        $allocated = $this->squarePayment();
        InvoicePaymentAllocation::factory()->create(['payment_id' => $allocated->id, 'allocated_amount' => 42]);

        $this->assertSame([$unallocated->id], app(SquarePaymentReview::class)->query()->get()->modelKeys());
    }

    public function test_badge_dashboard_and_sunday_email_reflect_the_current_queue(): void
    {
        $admin = $this->admin();
        $payment = $this->squarePayment();
        $this->squarePayment(['gateway_status' => 'PENDING']);
        $review = app(SquarePaymentReview::class);

        $this->actingAs($admin)->get(route('admin.dashboard'))->assertOk()
            ->assertSee('1 Square payment needs review')
            ->assertSee('Review Square payments')
            ->assertSee($review->url());

        $this->get($review->url())->assertOk()
            ->assertViewHas('customerPayments', fn ($payments): bool => $payments->getCollection()->modelKeys() === [$payment->id]);

        Queue::fake();
        $this->artisan('workplan:send-fortnightly')->assertSuccessful();
        Queue::assertPushed(SendEmail::class, function (SendEmail $job): bool {
            if (! $job->mailable instanceof WeeklyWorkplan) {
                return false;
            }

            $html = $job->mailable->render();

            return str_contains($html, 'Square payments to review (1)')
                && str_contains($html, 'square_review_only=1');
        });

        InvoicePaymentAllocation::factory()->create(['payment_id' => $payment->id, 'allocated_amount' => 42]);
        $this->get(route('admin.dashboard'))->assertOk()
            ->assertDontSee('1 Square payment needs review')->assertDontSee('Review Square payments');
        $this->assertStringNotContainsString('Square payments to review', (new WeeklyWorkplan(app(WeeklyWorkplanService::class)->build()))->render());
    }

    public function test_alert_emails_once_after_completion_and_only_to_opted_in_admins(): void
    {
        Queue::fake();
        $recipient = $this->admin();
        $this->admin(false);
        User::factory()->create(['dashboard_email_opt_in' => true]);
        $payment = $this->squarePayment(['gateway_status' => 'PENDING']);

        $this->artisan('payments:send-square-review-alerts')->assertSuccessful();
        Queue::assertNotPushed(SendEmail::class);

        $payment->update(['gateway_status' => 'COMPLETED']);
        $this->artisan('payments:send-square-review-alerts')->assertSuccessful();
        $this->artisan('payments:send-square-review-alerts')->assertSuccessful();

        Queue::assertPushed(SendEmail::class, 1);
        Queue::assertPushed(SendEmail::class, function (SendEmail $job) use ($payment, $recipient): bool {
            return $job->to === $recipient->email
                && $job->mailable instanceof SquarePaymentNeedsReview
                && $job->mailable->paymentId === (string) $payment->id
                && str_contains($job->mailable->render(), route('admin.payment.edit', $payment));
        });
        $this->assertNotNull($payment->fresh()->square_review_alert_queued_at);
    }

    private function squarePayment(array $attributes = []): Payment
    {
        return Payment::factory()->create(array_replace([
            'gateway_provider' => 'square',
            'gateway_status' => 'COMPLETED',
            'payment_method' => Payment::PAYMENT_METHOD_EFTPOS,
            'square_payment_id' => fake()->uuid(),
            'square_paid_money_amount' => 4200,
            'total_amount' => 42,
            'user_id' => null,
        ], $attributes));
    }

    private function admin(bool $optedIn = true): User
    {
        $user = User::factory()->create(['dashboard_email_opt_in' => $optedIn]);
        UserGroup::factory()->create(['user_id' => $user->id, 'slug' => 'admin']);

        return $user;
    }
}
