<x-mail::message>
# Website updated

The website has been successfully updated to a new published release.

Previous version: **{{ $fromVersion }}**

New version: **{{ $toVersion }}**

<x-mail::button :url="$releaseNotesUrl">
View release notes
</x-mail::button>

The deployment completed, including the database backup, migrations and deployment security checks.
</x-mail::message>
