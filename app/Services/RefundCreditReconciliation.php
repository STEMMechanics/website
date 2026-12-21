<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\Payment;
use App\Models\SquareRefundOperation;
use Illuminate\Support\Facades\DB;

class RefundCreditReconciliation
{
    /**
     * Call inside a transaction holding the source payment lock.
     * Only an in-flight checkout may identify its own still-draft invoice.
     * Record evidence only; the original refund attempt and ledger are unchanged.
     */
    public function refresh(Payment $payment, ?int $checkoutInvoiceId = null): void
    {
        $operations = SquareRefundOperation::query()->where('payment_id', $payment->id)->lockForUpdate()->get();

        foreach ($operations as $operation) {
            if (! in_array($operation->status, [SquareRefundOperation::STATUS_FAILED, SquareRefundOperation::STATUS_MANUAL_REQUIRED], true)) {
                continue;
            }

            if ($operations->count() !== 1) {
                continue; // Overlapping refund requests must not compete for the same credit.
            }

            [$cents, $invoiceIds] = $this->evidence($payment, $operation, $checkoutInvoiceId);

            if ($operation->credit_reused_cents !== $cents || ($operation->credit_reuse_invoice_ids ?? []) !== $invoiceIds) {
                $operation->forceFill([
                    'credit_reused_cents' => $cents,
                    'credit_reuse_invoice_ids' => $invoiceIds ?: null,
                ])->save();
            }
        }
    }

    /** @return array{int, list<int>} */
    private function evidence(Payment $payment, SquareRefundOperation $operation, ?int $checkoutInvoiceId): array
    {
        $requested = (int) $operation->requested_cents;
        if ($requested <= 0 || ! $operation->tax_adjustment_id || ! $operation->invoice_id
            || ! $payment->user_id || $payment->kind !== Payment::KIND_PAYMENT
            || $payment->isPendingBankTransfer() || $operation->square_refund_id
            || (int) $operation->refunded_cents !== 0 || (int) $payment->square_refunded_money_amount > 0
            || $payment->refunds()->exists()) {
            return [0, []];
        }

        $rows = $payment->allocations()->with('invoice')->orderBy('id')->get();
        $negative = $rows->filter(fn ($row): bool => $this->cents($row->allocated_amount) < 0);
        $release = $negative->first();
        if ($negative->count() !== 1 || ! $release
            || (int) $release->tax_adjustment_id !== (int) $operation->tax_adjustment_id
            || (int) $release->invoice_id !== (int) $operation->invoice_id
            || $this->cents($release->allocated_amount) !== -$requested || ! $release->created_at) {
            return [0, []];
        }

        // The payment was fully tied up before this release. No older spare balance can be mistaken for this refund.
        $before = $rows->filter(fn ($row): bool => $row->id < $release->id)
            ->sum(fn ($row): int => $this->cents($row->allocated_amount));
        if ($before !== $this->cents($payment->total_amount)) {
            return [0, []];
        }

        $used = 0;
        $invoiceIds = [];
        foreach ($rows as $row) {
            if ($row->id <= $release->id || $this->cents($row->allocated_amount) <= 0) {
                continue;
            }

            $invoice = $row->invoice;
            if ($row->tax_adjustment_id || ! $invoice || (int) $invoice->id === (int) $operation->invoice_id
                || (string) $invoice->user_id !== (string) $payment->user_id
                || ! $invoice->created_at || $invoice->created_at->lt($release->created_at)
                // Workshop checkout marks its newly allocated draft issued/paid before this transaction commits.
                || ($invoice->status === Invoice::STATUS_DRAFT && (int) $invoice->id !== $checkoutInvoiceId)
                || in_array($invoice->status, [Invoice::STATUS_CANCELLED, Invoice::STATUS_WRITTEN_OFF], true)) {
                return [0, []];
            }

            $used += $this->cents($row->allocated_amount);
            $invoiceIds[(int) $invoice->id] = (int) $invoice->id;
        }

        return $used <= $requested ? [$used, array_values($invoiceIds)] : [0, []];
    }

    public function backfill(): void
    {
        SquareRefundOperation::query()
            ->whereIn('status', [SquareRefundOperation::STATUS_FAILED, SquareRefundOperation::STATUS_MANUAL_REQUIRED])
            ->whereNotNull('payment_id')
            ->select('id', 'payment_id')
            ->chunkById(100, function ($operations): void {
                foreach ($operations->pluck('payment_id')->unique() as $paymentId) {
                    DB::transaction(function () use ($paymentId): void {
                        $payment = Payment::query()->lockForUpdate()->find($paymentId);
                        if ($payment) {
                            $this->refresh($payment);
                        }
                    });
                }
            });
    }

    private function cents(mixed $amount): int
    {
        return (int) round((float) $amount * 100);
    }
}
