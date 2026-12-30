Website updated

The website has been successfully updated to a new published release.

Previous version: {{ $fromVersion }}
New version: {{ $toVersion }}

@if ($notesText !== '')
Release notes

{{ $notesText }}

@else
Release notes are available on GitHub.

@endif
View release notes: {{ $releaseNotesUrl }}

The deployment completed, including the database backup, migrations and deployment security checks.
