<?php

namespace Tests\Feature;

use App\Jobs\SendEmail;
use App\Mail\SquarePaymentNeedsReview;
use App\Mail\WeeklyWorkplan;
use App\Models\InvoicePaymentAllocation;
use App\Models\Payment;
use App\Models\SquareIgnoredPayment;
use App\Models\SquareWebhookEvent;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\AccountCreditService;
use App\Services\SquarePaymentReview;
use App\Services\SquareWebhookSyncService;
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

    public function test_ignoring_from_payment_details_preserves_history_and_excludes_review_until_undo(): void
    {
        $this->actingAs($this->admin());
        Queue::fake();
        $payment = $this->squarePayment(['square_review_alert_queued_at' => now()]);
        $original = $payment->fresh()->getRawOriginal();
        $editUrl = route('admin.payment.edit', $payment);
        $ignoreUrl = route('admin.payment.square.ignore', $payment);
        $review = app(SquarePaymentReview::class);

        $this->get($editUrl)->assertOk()->assertSee('Ignore Square Payment');
        $this->from($editUrl)->post($ignoreUrl, ['reason_code' => 'other'])
            ->assertRedirect($editUrl)->assertSessionHasErrors('reason_other');
        $this->post($ignoreUrl, ['reason_code' => 'wrong_business'])->assertRedirect($editUrl);
        $this->get($editUrl)->assertOk()->assertSee('Ignored')->assertSee('Undo ignore')
            ->assertSee('Transaction belongs to another business')->assertDontSee('Ignore Square Payment');
        $this->get(route('admin.payment.index'))->assertOk()
            ->assertViewHas('customerPayments', fn ($payments): bool => $payments->getCollection()->contains($payment));
        $this->get($review->url())->assertOk()
            ->assertViewHas('customerPayments', fn ($payments): bool => $payments->total() === 0);
        $this->get(route('admin.dashboard'))->assertOk()->assertDontSee('Review Square payments');
        $this->assertStringNotContainsString('Square payments to review', (new WeeklyWorkplan(app(WeeklyWorkplanService::class)->build()))->render());

        $this->delete($ignoreUrl)->assertRedirect($editUrl);
        $this->get($editUrl)->assertOk()->assertSee('Ignore Square Payment')->assertDontSee('Undo ignore');
        $this->assertSame([$payment->id], $review->query()->get()->modelKeys());
        $this->assertSame($original, $payment->fresh()->getRawOriginal());
        $this->artisan('payments:send-square-review-alerts')->assertSuccessful();
        Queue::assertNotPushed(SendEmail::class);
    }

    public function test_payments_list_can_ignore_an_eligible_square_payment_and_return_to_the_same_filter(): void
    {
        $this->actingAs($this->admin());
        $payment = $this->squarePayment();
        $allocated = $this->squarePayment();
        InvoicePaymentAllocation::factory()->create(['payment_id' => $allocated->id, 'allocated_amount' => 1]);
        $ignored = $this->squarePayment();
        SquareIgnoredPayment::query()->create(['square_payment_id' => $ignored->square_payment_id]);
        $indexUrl = route('admin.payment.index');
        $reviewUrl = app(SquarePaymentReview::class)->url();
        $ignoreUrl = route('admin.payment.square.ignore', $payment);

        $this->get($indexUrl)->assertOk()
            ->assertViewHas('squareIgnoreListActions', [$payment->id => $ignoreUrl])
            ->assertSee('data-square-ignore-id="'.$payment->id.'"', false)
            ->assertSee('id="square-ignore-dialog"', false);

        $form = ['square_ignore_from_list' => 1, 'square_ignore_payment_id' => $payment->id];
        $this->from($reviewUrl)->post($ignoreUrl, $form + ['reason_code' => 'other'])
            ->assertRedirect($reviewUrl)->assertSessionHasErrors('reason_other');
        $this->get($reviewUrl)->assertOk()->assertSee('dialog.showModal();', false);

        $this->from($reviewUrl)->post($ignoreUrl, $form + ['reason_code' => 'wrong_business'])
            ->assertRedirect($reviewUrl);
        $this->get($reviewUrl)->assertOk()->assertViewHas('squareIgnoreListActions', []);
        $this->assertDatabaseHas('payments', ['id' => $payment->id]);
    }

    public function test_square_events_share_the_same_ignore_and_undo_without_deleting_or_replaying_retained_payments(): void
    {
        $this->actingAs($this->admin());
        $payment = $this->squarePayment();
        $event = SquareWebhookEvent::factory()->create([
            'event_type' => 'payment.updated',
            'payment_id' => $payment->id,
            'payload' => ['type' => 'payment.updated', 'data' => ['object' => ['payment' => [
                'id' => $payment->square_payment_id,
                'amount_money' => ['amount' => 5000, 'currency' => 'AUD'],
            ]]]],
        ]);
        $eventUrl = route('admin.server.square-events.show', $event);
        $editUrl = route('admin.payment.edit', $payment);
        $sync = app(SquareWebhookSyncService::class);

        $this->from($eventUrl)->post(route('admin.server.square-events.ignore', $event), [
            'reason_code' => 'other', 'reason_other' => 'Settled outside the business',
        ])->assertRedirect($eventUrl);
        $this->get($eventUrl)->assertOk()->assertSee('Ignored for sync')->assertSee($editUrl);
        $this->get($editUrl)->assertOk()->assertSee('Other: Settled outside the business');

        $this->assertTrue($sync->syncPayload($event->payload, $event)['ignored']);
        $this->assertEquals($payment->id, $event->fresh()->payment_id);
        $this->assertEquals(42, $payment->fresh()->total_amount);
        $this->artisan('payments:send-square-review-alerts')->assertSuccessful();
        $this->assertNull($payment->fresh()->square_review_alert_queued_at);

        $this->from($eventUrl)->delete(route('admin.server.square-events.unignore', $event))
            ->assertRedirect($eventUrl);
        $this->assertEquals(42, $payment->fresh()->total_amount);
        $this->assertSame(1, Payment::query()->where('square_integration_meta->square_payment_id', $payment->square_payment_id)->count());
        $this->assertFalse($sync->syncPayload($event->payload, $event)['ignored']);
    }

    public function test_ignored_square_payment_is_not_income_or_available_credit_and_cannot_be_changed(): void
    {
        $this->actingAs($this->admin());
        $customer = User::factory()->create();
        $payment = $this->squarePayment([
            'user_id' => $customer->id,
            'received_on' => now()->subWeek()->startOfWeek()->addDay(),
        ]);
        $editUrl = route('admin.payment.edit', $payment);
        $ignoreUrl = route('admin.payment.square.ignore', $payment);
        $credit = app(AccountCreditService::class);
        $workplan = app(WeeklyWorkplanService::class);

        $this->assertSame(42.0, $credit->availableCreditForUser($customer));
        $this->assertSame(42.0, $workplan->build()['stats']['income']);
        $this->post($ignoreUrl, ['reason_code' => 'wrong_business'])->assertRedirect($editUrl);

        $this->get(route('admin.payment.index', ['unallocated_only' => 1]))->assertOk()
            ->assertViewHas('customerPayments', fn ($payments): bool => $payments->total() === 0);
        $this->assertSame(0.0, $credit->availableCreditForUser($customer));
        $this->assertSame(0.0, $workplan->build()['stats']['income']);
        $this->from($editUrl)->put(route('admin.payment.update', $payment), ['user_id' => $customer->id])
            ->assertSessionHasErrors('square_ignore');
        $this->from($editUrl)->post(route('admin.payment.square.refund', $payment))
            ->assertSessionHasErrors('square_ignore');

        $this->delete($ignoreUrl)->assertRedirect($editUrl);
        $this->assertSame(42.0, $credit->availableCreditForUser($customer));
        $this->assertSame(42.0, $workplan->build()['stats']['income']);
    }

    public function test_square_event_undo_still_recovers_legacy_payments_without_a_retained_row(): void
    {
        $this->actingAs($this->admin());
        $squarePaymentId = fake()->uuid();
        SquareIgnoredPayment::query()->create(['square_payment_id' => $squarePaymentId]);
        $event = SquareWebhookEvent::factory()->create([
            'payment_id' => null,
            'event_type' => 'payment.created',
            'payload' => ['type' => 'payment.created', 'data' => ['object' => ['payment' => [
                'id' => $squarePaymentId, 'status' => 'COMPLETED',
                'application_details' => ['square_product' => 'SQUARE_POS'],
                'amount_money' => ['amount' => 4200, 'currency' => 'AUD'],
            ]]]],
        ]);
        $eventUrl = route('admin.server.square-events.show', $event);

        $this->from($eventUrl)->delete(route('admin.server.square-events.unignore', $event))
            ->assertRedirect($eventUrl);

        $restored = $event->fresh()->customerPayment;
        $this->assertInstanceOf(Payment::class, $restored);
        $this->assertSame($squarePaymentId, $restored->square_payment_id);
        $this->assertSame([$restored->id], app(SquarePaymentReview::class)->query()->get()->modelKeys());
    }

    public function test_payment_page_cannot_ignore_non_square_or_allocated_payments(): void
    {
        $this->actingAs($this->admin());
        $nonSquare = Payment::factory()->create();
        $allocated = $this->squarePayment();
        InvoicePaymentAllocation::factory()->create(['payment_id' => $allocated->id, 'allocated_amount' => 1]);

        foreach ([$nonSquare, $allocated] as $payment) {
            $this->get(route('admin.payment.edit', $payment))->assertOk()->assertDontSee('Ignore Square Payment');
        }

        $reason = ['reason_code' => 'wrong_business'];
        $this->post(route('admin.payment.square.ignore', $nonSquare), $reason)->assertNotFound();
        $this->post(route('admin.payment.square.ignore', $allocated), $reason)->assertSessionHasErrors('square_ignore');
        $this->assertDatabaseCount('square_ignored_payments', 0);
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
