<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\Payment;
use App\Models\SquareRefundOperation;
use App\Models\TaxAdjustment;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\AccountCreditService;
use App\Services\RefundCreditReconciliation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RefundCreditReconciliationTest extends TestCase
{
    use RefreshDatabase;

    public function test_partial_then_full_checkout_credit_reuse_resolves_the_queue_without_recording_a_payout(): void
    {
        [$user, $payment, $operation] = $this->failedRefund();
        $credit = app(AccountCreditService::class);
        $first = Invoice::factory()->create(['user_id' => $user->id, 'invoice_number' => '8715', 'status' => Invoice::STATUS_DRAFT]);
        $second = Invoice::factory()->create(['user_id' => $user->id, 'status' => Invoice::STATUS_ISSUED]);

        $this->assertSame(15.0, DB::transaction(function () use ($credit, $first, $user): float {
            $applied = $credit->applyCreditToInvoice($first, $user, 15);
            $first->update(['status' => Invoice::STATUS_PAID]);

            return $applied;
        }));
        $this->assertSame(2500, $operation->fresh()->unresolvedCents());
        $this->assertTrue(SquareRefundOperation::query()->unfinished()->whereKey($operation->id)->exists());

        $admin = User::factory()->create();
        UserGroup::query()->create(['user_id' => $admin->id, 'slug' => 'admin']);
        $this->actingAs($admin)->get(route('admin.payment.refunds'))
            ->assertOk()->assertSee('Manual refund required.')
            ->assertSee('href="'.route('admin.invoice.edit', $first).'"', false)
            ->assertDontSee('href="'.route('admin.invoice.edit', $first->id).'"', false);
        $this->get(route('admin.invoice.edit', $first))->assertOk();

        $this->assertSame(25.0, DB::transaction(fn () => $credit->applyCreditToInvoice($second, $user, 30)));
        $operation->refresh();
        $this->assertSame([(int) $first->id, (int) $second->id], $operation->credit_reuse_invoice_ids);
        $this->assertSame(SquareRefundOperation::STATUS_FAILED, $operation->status);
        $this->assertSame(0, $operation->refunded_cents);
        $this->assertSame(0, $payment->refunds()->count());
        $this->assertSame(0.0, $credit->availableCreditForUser($user));
        $this->assertTrue($operation->isResolvedByCreditReuse());
        $this->assertStringContainsString('Manual refund required.', $operation->failure_message);

        $this->get(route('admin.payment.refunds'))
            ->assertOk()->assertSee('Credit used:')->assertDontSee('Manual refund required.');
        $this->get(route('admin.payment.refunds', ['hide_completed' => 1]))
            ->assertOk()->assertDontSee('Credit used:');
        $this->post(route('admin.payment.refunds.complete', $operation), [
            'amount' => 40,
            'payment_method' => Payment::PAYMENT_METHOD_CASH,
            'received_on' => now()->toDateString(),
        ])->assertRedirect();
        $this->assertSame(0, $payment->refunds()->count());
    }

    public function test_backfill_is_repeatable_and_leaves_competing_refunds_for_review(): void
    {
        [$user, $payment, $operation] = $this->failedRefund();
        [$otherUser, $otherPayment, $ambiguous] = $this->failedRefund();
        SquareRefundOperation::query()->create([
            'payment_id' => $otherPayment->id,
            'invoice_id' => $ambiguous->invoice_id,
            'tax_adjustment_id' => $ambiguous->tax_adjustment_id,
            'idempotency_key' => 'competing-refund-test',
            'requested_cents' => 1000,
            'status' => SquareRefundOperation::STATUS_MANUAL_REQUIRED,
        ]);

        foreach ([[$user, $payment], [$otherUser, $otherPayment]] as [$owner, $source]) {
            $invoice = Invoice::factory()->create(['user_id' => $owner->id, 'status' => Invoice::STATUS_PAID]);
            $source->allocations()->create(['invoice_id' => $invoice->id, 'allocated_amount' => 40]);
        }

        $service = app(RefundCreditReconciliation::class);
        $service->backfill();
        $service->backfill();

        $this->assertSame(4000, $operation->fresh()->credit_reused_cents);
        $this->assertSame(0, $ambiguous->fresh()->credit_reused_cents);
        $this->assertDatabaseCount('invoice_payment_allocations', 6);
        $this->assertDatabaseCount('payments', 2);
    }

    public function test_backfill_attributes_two_releases_from_the_same_payment_without_changing_the_ledger(): void
    {
        $user = User::factory()->create();
        $sale = Invoice::factory()->create(['user_id' => $user->id, 'status' => Invoice::STATUS_PAID]);
        $payment = Payment::factory()->create([
            'user_id' => $user->id, 'total_amount' => 82.50,
            'payment_method' => Payment::PAYMENT_METHOD_CASH,
        ]);
        foreach (range(1, 3) as $index) {
            $payment->allocations()->create(['invoice_id' => $sale->id, 'allocated_amount' => 27.50]);
        }
        $operations = [];
        foreach (range(1, 2) as $index) {
            $adjustment = TaxAdjustment::factory()->create(['invoice_id' => $sale->id, 'total_amount' => -27.50]);
            $payment->allocations()->create([
                'invoice_id' => $sale->id, 'tax_adjustment_id' => $adjustment->id, 'allocated_amount' => -27.50,
            ]);
            $operations[] = SquareRefundOperation::query()->create([
                'payment_id' => $payment->id, 'invoice_id' => $sale->id, 'tax_adjustment_id' => $adjustment->id,
                'idempotency_key' => 'shared-credit-'.$index, 'requested_cents' => 2750,
                'status' => SquareRefundOperation::STATUS_MANUAL_REQUIRED,
                'failure_message' => 'Manual refund required.',
            ]);
        }
        [$first, $second] = $operations;
        $replacement = Invoice::factory()->create(['user_id' => $user->id, 'status' => Invoice::STATUS_PAID]);
        $payment->allocations()->create(['invoice_id' => $replacement->id, 'allocated_amount' => 42]);
        $this->assertSame(0, (int) $first->fresh()->credit_reused_cents);
        $this->assertSame(0, (int) $second->fresh()->credit_reused_cents);

        $migration = require database_path('migrations/2026_12_21_100000_reconcile_shared_payment_refund_credit.php');
        $migration->up();
        $migration->up();
        $this->assertSame(2750, $first->fresh()->credit_reused_cents);
        $this->assertSame(1450, $second->fresh()->credit_reused_cents);
        $this->assertSame([(int) $replacement->id], $second->fresh()->credit_reuse_invoice_ids);
        $this->assertTrue($first->fresh()->isResolvedByCreditReuse());
        $this->assertSame(1300, $second->fresh()->unresolvedCents());
        $this->assertDatabaseCount('invoice_payment_allocations', 6);
        $this->assertDatabaseCount('payments', 1);

        $admin = User::factory()->create();
        UserGroup::query()->create(['user_id' => $admin->id, 'slug' => 'admin']);
        $this->actingAs($admin)->get(route('admin.payment.refunds', ['hide_completed' => 1]))
            ->assertOk()->assertSee('Remaining: $13.00')->assertDontSee('Remaining: $0.00')->assertDontSee('Originally requested:');
    }

    private function failedRefund(): array
    {
        $user = User::factory()->create();
        $invoice = Invoice::factory()->create(['user_id' => $user->id, 'status' => Invoice::STATUS_PAID]);
        $payment = Payment::factory()->create([
            'user_id' => $user->id,
            'total_amount' => 40,
            'payment_method' => Payment::PAYMENT_METHOD_CASH,
        ]);
        $payment->allocations()->create(['invoice_id' => $invoice->id, 'allocated_amount' => 40]);
        $adjustment = TaxAdjustment::factory()->create(['invoice_id' => $invoice->id, 'total_amount' => -40]);
        $payment->allocations()->create([
            'invoice_id' => $invoice->id,
            'tax_adjustment_id' => $adjustment->id,
            'allocated_amount' => -40,
        ]);
        $operation = SquareRefundOperation::query()->create([
            'payment_id' => $payment->id,
            'invoice_id' => $invoice->id,
            'tax_adjustment_id' => $adjustment->id,
            'idempotency_key' => 'reuse-'.(string) $payment->id,
            'status' => SquareRefundOperation::STATUS_FAILED,
            'requested_cents' => 4000,
            'failure_message' => 'Payment was not processed through Square. Manual refund required.',
            'refunded_cents' => 0,
        ]);

        return [$user, $payment, $operation];
    }
}
