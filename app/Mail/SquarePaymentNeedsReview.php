<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;

class SquarePaymentNeedsReview extends Mailable
{
    public function __construct(public string $paymentId) {}

    public function build(): static
    {
        return $this->subject('A Square payment needs allocating')
            ->markdown('emails.square-payment-needs-review', [
                'reviewUrl' => route('admin.payment.edit', $this->paymentId),
            ]);
    }
}
