<?php

namespace App\Mail;

use App\Services\WebsiteReleaseService;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class WebsiteReleaseUpdated extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public string $fromVersion, public string $toVersion) {}

    public function build(): static
    {
        return $this->subject('Website updated: '.$this->fromVersion.' to '.$this->toVersion)
            ->markdown('emails.website-release-updated', ['releaseNotesUrl' => WebsiteReleaseService::RELEASE_URL.$this->toVersion]);
    }
}
