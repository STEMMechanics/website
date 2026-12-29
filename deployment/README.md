# Deployment templates

This directory contains optional configuration examples:

- `analytics-worker.conf`: process-manager template for an analytics queue worker.
- `nginx-location-controls.conf`: example Nginx location rules.

Adapt paths and settings to your own environment before use. These examples do
not describe the configuration of any running STEMMechanics infrastructure.
Keep environment-specific runbooks, credentials and infrastructure details
outside the public repository.

## Visitor IP addresses behind a proxy

Set `TRUSTED_PROXIES` to the comma-separated IP addresses or CIDRs of the trusted
ingress proxies seen by PHP as `REMOTE_ADDR`. Wildcards such as `*` are ignored.
The proxy must set or safely append `X-Forwarded-For` with the original client IP;
the application uses that header only when the immediate connection is trusted.
For a chain of proxies, configure each trusted hop so the nearest untrusted
address is correctly identified as the client.

After changing the deployment environment, rebuild Laravel's configuration cache
with `php artisan config:cache` and restart any long-running application workers.
The online visitors list refreshes the IP when the visitor next loads a tracked
page; already cached proxy addresses cannot be recovered retroactively.

## Large file backup imports

The admin file-backup restore flow uploads ZIP archives as sequential 8 MiB
requests, so the complete archive does not need to fit PHP's multipart upload
limit or a single web request. Configure the actual ingress/reverse proxy to
accept request bodies of at least 9 MiB (10 MiB is a practical setting), and set
PHP `post_max_size` above 8 MiB. `upload_max_filesize` does not limit these raw
chunk requests. The Nginx file in this directory is only an example; apply the
limit to the live origin and any CDN/proxy in front of it.

Uploads are staged on the private local disk and the queue worker unpacks the
archive into the file-backup store. The web process and queue worker therefore
need the same `storage/app` files, and the server needs free space for both the
uploaded ZIP and its expanded contents. The importer checks free space before
upload and unpacking and leaves a 256 MiB reserve. Keep the queue worker's
execution timeout and queue visibility/retry-after setting aligned: the
`RunServerBackup` job can run for up to one hour, so its queue visibility must
exceed 3,600 seconds. The database, Redis and Beanstalk defaults are 3,900
seconds; if an environment variable overrides them, keep it above the job
timeout. For SQS, set the queue's visibility timeout above the job timeout.

## Optional automatic website release updates

The site option `deployment.auto-update` is **off by default**. Administrators can
opt in through Site Options on each installation independently. The existing
Laravel scheduler checks for published releases at 03:30 in the configured app
timezone (not for arbitrary Git tags or raw main commits). If recent visitors
are online, the visitor count is unavailable, or the site is already in
maintenance mode, the check is deferred to the next night.

The updater accepts only a stable numeric version published by the verified
release workflow in `STEMMechanics/website` (the GitHub Actions bot).
The published release must explicitly target an exact commit; the tag must
still resolve to that same commit. Manually published releases or releases
pointing at a branch are not eligible for unattended updates. The updater
passes the version and exact commit as separate arguments to the existing
deployment script. The script uses
the same deployment lock as manual updates and checks the current opt-in again,
the deployed baseline, canonical tag and forward main ancestry before checkout.
A compressed, verified database backup must succeed before updating any code.
The configured deployment script needs to be executable by the scheduler user,
with the same write permissions and runtime tools as the existing manual
deployment.

The new application queues a release email for each administrator after a
successful deployment, including the previous version (or recorded main commit),
new version and release notes link. A skipped or failed deployment sends no
success email. Check the existing deployment log and optional Pushover alerts
for failures. An update that fails after modifying code leaves the site in
maintenance for operator recovery rather than exposing a partial deployment.
If the email queueing step fails after deployment, retry the exact
`website:release-notify` command printed in the deployment log; per-recipient
deduplication avoids re-queueing successful notifications. The existing
`website:release-update` Artisan command can also run the opt-in check manually;
it honours the same safety gates.
