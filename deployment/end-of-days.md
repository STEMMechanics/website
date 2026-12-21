# End-of-days site mode

In **Admin → Site Options**, set `app.end-of-days` to **On**. It defaults to **Off**. Turning it off restores the normal site; the switch changes no bookings, customer records or payment settings. Do not stop Laravel, the database, or queue workers.

- Edit both pages under **Admin → Site Options → End of Days**. Saving this form only changes public copy and the contact email; it does not turn on the mode or change any download links.
- The home page shows the farewell without the site menu. `/minecraft` hosts both archives. Old URLs beginning with `/cairns-minecraft`, `/cairnsminecraft` or `/stemcraft` temporarily redirect there while the mode is on. The existing Cairns ZIPs keep their `/downloads/` URLs; leave that shared reverse proxy/download mapping in place. The old downloads share may be publicly browsable by filename, so do not use it to stage unpublished ZIPs. Stage files in the private application archive storage's **stemcraft-worlds** directory instead (by default, `storage/app/archive/stemcraft-worlds`). Create it if needed and make it readable by PHP. Set `STEMCRAFT_ARCHIVE_PATH` to override it, outside every public web-server mount.

  Review the ZIP before copying it into the private folder. In the **End of Days** editor under **STEMCraft downloads**, choose the ZIP, enter a title, edition and version, optionally paste a magnet link for the same ZIP, confirm the review and select **Publish download**. File size is detected automatically. The public link supports resumable downloads, even before End of Days is enabled. Unpublishing removes the listing and disables its URL without deleting the ZIP. Do not overwrite published ZIPs in place: unpublish first, use a new reviewed copy and publish it again.
- `/login` accepts administrators only. Password, email-link and remembered-device sign-in still use the normal verification rules, including administrator MFA. Public registration and new ticket/store/sponsorship checkout are closed.
- Existing standalone ticket, invoice, signed quote and order links, and sponsor management/receipts remain open under their existing checks. This does not reopen the general customer account portal. Square and SMSFlow webhooks, health and security reporting remain live.
- End of Days pauses scheduled, manual, test and already-queued newsletters without changing the saved newsletter switch. Receipts, booking emails and other transactional mail keep working. Turning End of Days off restores the previous newsletter setting. The mode does not stop recurring Square charges, send refunds or cancel workshops.

## Optional Nginx archive delivery

Laravel serves archive bytes by default. To let Nginx handle large ZIPs without occupying a PHP worker, mount the same **private** archive directory read-only in Nginx and configure this internal-only location (replace the example alias root with that mount):

```nginx
location ~ "^/_private_stemcraft_archives/(?<stemcraft_archive>[A-Za-z0-9][A-Za-z0-9 ._()\-]{0,179}\.[zZ][iI][pP])$" {
    internal;
    alias /path/to/private/stemcraft-worlds/$stemcraft_archive;
    types {}
    default_type application/zip;
}
```

Verify the internal file URL is not publicly accessible and that the PHP upstream honors `X-Accel-Redirect`. Then enable `STEMCRAFT_ARCHIVE_ACCEL_REDIRECT=true` in Laravel’s server environment and rebuild its configuration cache. The public archive URL uses the exact ZIP filename, and Laravel still checks the published record and file identity on every request. Verify a public range request returns `206`, ZIP attachment headers and private/no-store caching. To revert to PHP streaming, disable the flag and rebuild the cache before removing the Nginx location.

Before enabling publicly, confirm a working administrator sign-in with MFA, test an existing invoice/receipt and ticket link, and check an archive download and the next expected Square delivery. Purge any public HTML cached by the edge if necessary; do not cache signed or payment responses. To roll back, turn the same option off.

### Workshop portfolio

With End of Days enabled, **See what we made** on the farewell page opens `/work`.
The gallery is curated in `resources/views/end-of-days/work.blade.php`. It does not
pull from bookings, unpublished workshops, or participant galleries. Add or replace
optimised images in `public/finale/assets/work/` and provide a workshop title, visual
description and actual image dimensions. Keep dates and venues out of the captions.
Use workshop builds and hands-only images wherever possible. Do not add photos
with identifiable participants unless cleared for ongoing public portfolio use.

The initial six photos were selected from existing public STEMMechanics workshop
cover images. They are served locally so the test and live sites do not rely on
the old workshop pages or the media download route.
