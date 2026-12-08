# Website security monitoring

Open **Admin → Server → Website Security** (also linked from the Audit Log).
Security events are separate from the model-change audit log and its prune button.

- Five rejected password or code attempts for the same identity and trusted source
  start a two-minute cooldown. Existing route throttles, anti-bot checks, MFA,
  permissions and Square signature validation still apply. No permanent bans are
  created. Bulk reading signals are observation only.
- High-priority alerts go to admins who opted into dashboard email. The message
  contains a read-only review link. An admin with fresh two-factor verification can
  lift a particular, still-active cooldown from that page using the POST form.
  The link is not a login link. An already-signed-in admin session (or waiting for
  the two-minute timeout) is needed when the affected login is blocked.
- Sensitive downloads and administrator role changes require a recent (five-minute)
  MFA proof in production. A remembered browser isn't sufficient. A verification
  redirect never replays an admin write. Reopen and submit the action after verifying.
  `SENSITIVE_ACTION_MFA` can override the production default for staged rollout;
  it never disables the MFA requirement for lifting a cooldown.
- The dashboard shows unreviewed high-priority events. The Sunday workplan includes
  seven-day warning totals. Success for an export means a download response was
  prepared, not that the client received or saved every byte. No request bodies,
  credentials, webhook signatures or exported rows are stored here.

Before turning on the changes in production, apply migrations, verify dashboard
email recipients and the mail worker, verify trusted proxy configuration so source
addresses are correct, and test the MFA flow with an enrolled admin. Protect and
retain backups of the security table separately from the web host; central,
tamper-resistant log forwarding and monitoring traffic that bypasses Laravel are
infrastructure work, not provided by this change.
