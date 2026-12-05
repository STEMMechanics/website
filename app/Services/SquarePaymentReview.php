<?php

namespace App\Services;

use App\Models\Payment;
use Illuminate\Database\Eloquent\Builder;

class SquarePaymentReview
{
    public const FILTER = 'square_review_only';

    /** @return Builder<Payment> */
    public function apply(Builder $query): Builder
    {
        $gatewayRefund = $query->getQuery()->getGrammar()
            ->wrap('payments.square_integration_meta->square_refunded_money_amount');

        return $query
            ->whereNull('payments.refund_of_payment_id')
            ->where('payments.kind', Payment::KIND_PAYMENT)
            ->where('payments.gateway_provider', 'square')
            ->where('payments.gateway_status', 'COMPLETED')
            ->where('payments.payment_method', Payment::PAYMENT_METHOD_EFTPOS)
            ->whereNotNull('payments.square_integration_meta->square_payment_id')
            ->where('payments.square_integration_meta->square_payment_id', '<>', '')
            ->whereDoesntHave('allocations', fn (Builder $allocations) => $allocations->where('allocated_amount', '>', 0))
            ->whereNotExists(fn ($ignored) => $ignored->selectRaw('1')
                ->from('square_ignored_payments')
                ->whereColumn('square_ignored_payments.square_payment_id', 'payments.square_integration_meta->square_payment_id'))
            ->whereRaw('payments.total_amount > (select coalesce(sum(refunds.total_amount), 0) from payments as refunds where refunds.refund_of_payment_id = payments.id)')
            ->whereRaw("round(payments.total_amount * 100) > coalesce(cast({$gatewayRefund} as decimal(18, 0)), 0)");
    }

    /** @return Builder<Payment> */
    public function query(): Builder
    {
        return $this->apply(Payment::query());
    }

    public function count(): int
    {
        return $this->query()->count();
    }

    public function url(): string
    {
        return route('admin.payment.index', [self::FILTER => '1']);
    }
}
