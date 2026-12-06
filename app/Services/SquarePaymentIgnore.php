<?php

namespace App\Services;

use App\Models\Payment;
use App\Models\SquareIgnoredPayment;
use App\Models\SquareWebhookEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SquarePaymentIgnore
{
    public const REASONS = [
        'wrong_business' => 'Transaction belongs to another business',
        'test_transaction' => 'Square test/training transaction',
        'duplicate_terminal_charge' => 'Duplicate terminal charge',
        'reconciled_elsewhere' => 'Reconciled outside STEMMechanics',
        'other' => 'Other',
    ];

    public function canIgnore(Payment $payment): bool
    {
        return $payment->isAutoImportedSquarePos()
            && ! $payment->allocations()->exists()
            && ! $payment->refunds()->exists();
    }

    public function record(string $squarePaymentId): ?SquareIgnoredPayment
    {
        return $squarePaymentId === '' ? null : SquareIgnoredPayment::query()
            ->where('square_payment_id', $squarePaymentId)
            ->first();
    }

    public function validationRules(): array
    {
        return [
            'reason_code' => ['required', 'string', Rule::in(array_keys(self::REASONS))],
            'reason_other' => ['required_if:reason_code,other', 'nullable', 'string', 'max:1000'],
        ];
    }

    public function ignore(string $squarePaymentId, array $validated, int|string|null $actorId, ?Payment $payment = null): void
    {
        if ($squarePaymentId === '') {
            throw ValidationException::withMessages(['square_ignore' => 'This record has no Square payment ID.']);
        }

        $reason = $validated['reason_code'] === 'other'
            ? 'Other: '.trim($validated['reason_other'])
            : self::REASONS[$validated['reason_code']];

        DB::transaction(function () use ($squarePaymentId, $reason, $actorId, $payment): void {
            $linkedPayments = Payment::query()
                ->where('square_integration_meta->square_payment_id', $squarePaymentId)
                ->lockForUpdate()
                ->get();
            if ($payment && ! $linkedPayments->contains($payment)) {
                throw ValidationException::withMessages(['square_ignore' => 'The Square payment has changed. Reload and try again.']);
            }
            foreach ($linkedPayments as $linkedPayment) {
                if (! $this->canIgnore($linkedPayment)) {
                    throw ValidationException::withMessages([
                        'square_ignore' => 'Only unallocated Square POS payments without refunds can be ignored.',
                    ]);
                }
            }

            SquareIgnoredPayment::query()->firstOrCreate(
                ['square_payment_id' => $squarePaymentId],
                ['reason' => $reason, 'created_by' => $actorId],
            );
        });
    }

    public function undo(string $squarePaymentId, SquareWebhookSyncService $sync): int
    {
        if ($squarePaymentId === '' || ! SquareIgnoredPayment::query()->where('square_payment_id', $squarePaymentId)->delete()) {
            return 0;
        }

        // Retained payments only need the rule removed. Older ignore rules may have deleted
        // the imported payment, so preserve webhook replay for IDs without a retained record.
        if (Payment::query()->where('square_integration_meta->square_payment_id', $squarePaymentId)->exists()) {
            return 0;
        }

        $errors = 0;
        $events = SquareWebhookEvent::query()
            ->where(fn ($query) => $query->where('payload->data->object->payment->id', $squarePaymentId)
                ->orWhere('payload->data->object->refund->payment_id', $squarePaymentId))
            ->orderByDesc('processed_at')
            ->orderByDesc('id')
            ->get();
        foreach ($events as $event) {
            try {
                $sync->syncPayload(is_array($event->payload) ? $event->payload : [], $event);
            } catch (\Throwable $exception) {
                report($exception);
                $errors++;
            }
        }

        return $errors;
    }
}
