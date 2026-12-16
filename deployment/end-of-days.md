# End-of-days site mode

In **Admin → Site Options**, set `app.end-of-days` to **On**. It defaults to **Off**. Turning it off restores the normal site; the switch changes no bookings, customer records or payment settings. Do not stop Laravel, the database, or queue workers.

- Edit both pages under **Admin → Site Options → End of Days**. Saving this form only changes public copy and the contact email; it does not turn on the mode or change any download links.
- The home page shows the farewell without the site menu. `/minecraft` hosts both archives. Old URLs beginning with `/cairns-minecraft`, `/cairnsminecraft` or `/stemcraft` temporarily redirect there while the mode is on. The existing Cairns ZIPs keep their `/downloads/` URLs; leave that shared reverse proxy/download mapping in place. Only add a STEMCraft link once its export has been reviewed and explicitly published.
- `/login` accepts administrators only. Password, email-link and remembered-device sign-in still use the normal verification rules, including administrator MFA. Public registration and new ticket/store/sponsorship checkout are closed.
- Existing standalone ticket, invoice, signed quote and order links, and sponsor management/receipts remain open under their existing checks. This does not reopen the general customer account portal. Square and SMSFlow webhooks, health and security reporting remain live.
- End of Days pauses scheduled, manual, test and already-queued newsletters without changing the saved newsletter switch. Receipts, booking emails and other transactional mail keep working. Turning End of Days off restores the previous newsletter setting. The mode does not stop recurring Square charges, send refunds or cancel workshops.

Before enabling publicly, confirm a working administrator sign-in with MFA, test an existing invoice/receipt and ticket link, and check an archive download and the next expected Square delivery. Purge any public HTML cached by the edge if necessary; do not cache signed or payment responses. To roll back, turn the same option off.
