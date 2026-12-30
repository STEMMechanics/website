<?php

namespace App\Mail;

use App\Services\WebsiteReleaseService;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

class WebsiteReleaseUpdated extends Mailable
{
    use Queueable, SerializesModels;

    public ?string $releaseNotes = null;

    public function __construct(public string $fromVersion, public string $toVersion, ?string $releaseNotes = null)
    {
        $this->releaseNotes = $releaseNotes;
    }

    public function build(): static
    {
        // GitHub notes may include contributor-supplied Markdown. Strip raw HTML,
        // embedded images and links, keeping the canonical GitHub release button.
        $notesHtml = $this->releaseNotes === null ? null : strip_tags(
            Str::markdown($this->releaseNotes, ['html_input' => 'strip', 'allow_unsafe_links' => false]),
            '<p><ul><ol><li><strong><em><code><pre><blockquote><h1><h2><h3><h4><h5><h6><hr><br>',
        );

        $notesText = $notesHtml === null ? '' : trim(html_entity_decode(strip_tags(str_replace('<li>', '- ', $notesHtml)), ENT_QUOTES, 'UTF-8'));

        return $this->subject('Website updated: '.$this->fromVersion.' to '.$this->toVersion)
            ->markdown('emails.website-release-updated', [
                'releaseNotesUrl' => WebsiteReleaseService::RELEASE_URL.$this->toVersion,
                'notesHtml' => $notesHtml === null ? null : new HtmlString($notesHtml),
                'notesText' => $notesText,
            ])
            ->text('emails.website-release-updated-text');
    }
}
