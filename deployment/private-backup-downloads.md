# Private Nginx delivery for generated backup ZIPs

This option keeps administrator authorization, recent MFA, run ownership, and the
download audit in Laravel. Nginx sends the file bytes after those checks pass,
without PHP staying in the data path. Nginx handles Range requests normally.

1. Ensure both the website Nginx and PHP containers see the same generated
   backup directory. Add the following to the website origin's existing server
   block; adapt the absolute alias only if the mounted path differs.

```nginx
location ~ "^/_private_backup_zips/(?<backup_zip>[0-9a-fA-F-]{36}\.zip)$" {
    internal;
    alias /var/www/html/storage/app/backups/generated/$backup_zip;
    disable_symlinks on from=/var/www/html/storage/app/backups/generated;
    types {}
    default_type application/zip;
    sendfile on;
    add_header X-Accel-Buffering no always;
    add_header Cache-Control "private, no-store" always;
}
```

2. Validate configuration with `nginx -t`, reload the origin, and check a direct
   request for an existing archive under the internal URI returns 404, including
   from the public host. Never put the generated backups under the web root.
3. Set `BACKUP_ARCHIVE_ACCEL_REDIRECT=true` and reload the app's cached
   configuration. Verify the edge proxy honours `X-Accel-Buffering` and does
   not cache the backup route. Confirm an unverified download redirects to
   administrator verification, an authorized request gets an attachment, and a
   resumed request returns 206. Finally verify a complete large Safari download
   against the expected archive size.
4. To revert to PHP delivery, turn off the setting and refresh the config cache
   before removing the Nginx location.

No change is needed on hosts that leave the flag off. Small database exports and
selected-file downloads keep their existing behavior.
