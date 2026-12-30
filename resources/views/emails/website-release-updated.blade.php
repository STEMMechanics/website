<x-mail::message>
# Website updated

The website has been successfully updated to a new published release.

Previous version: **{{ $fromVersion }}**

New version: **{{ $toVersion }}**

@if ($notesHtml !== null && trim((string) $notesHtml) !== '')
## Release notes

{{ $notesHtml }}

@else
Release notes are available on GitHub.

@endif
<x-mail::button :url="$releaseNotesUrl">
View release notes
</x-mail::button>

The deployment completed, including the database backup, migrations and deployment security checks.
</x-mail::message>
