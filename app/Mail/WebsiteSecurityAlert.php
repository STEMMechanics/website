<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;

class WebsiteSecurityAlert extends Mailable
{
    public function __construct(public string $eventId, public string $eventLabel, public bool $isCooldown) {}

    public function build(): static
    {
        return $this->subject('Website security: '.$this->eventLabel)->markdown('emails.website-security-alert', [
            'reviewUrl' => route('admin.server.security.show', $this->eventId),
        ]);
    }
}
