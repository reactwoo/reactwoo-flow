# Email fallback (Connect P2-06)

Support emails become Flow items with the source **Support Email**. Flow never acts on an email request until its sender is verified, because anyone can put any address in From.

## How a message is handled

1. **Skipped, never filed:** out-of-office replies, bounces, mailing-list mail and mail from Flow's own address (`admin_email`, or the `rwf_email_own_address` filter). This prevents mail loops.
   - `List-Unsubscribe` alone does not count, because sending services add it to ordinary mail.
   - Skipped messages are listed under **Flow → Settings → Email intake**, with the last mailbox check.
2. **Deduplicated** by Message-ID, or by a hash of the message when it has none.
3. **Mapped:**
   - The sender is matched to a WordPress user by email address.
   - The Support Portal adds the customer's connected sites through `rwf_email_resolve_sender`.
   - The site is set when the customer has exactly one, or when the email names exactly one of theirs.
4. **Held:**
   - **Known customer:** a confirmation email goes to the address on their account. The link opens a page with a confirm button; only the button confirms, so mail scanners that open links don't. Links expire after 7 days, and an address gets at most 5 per hour.
   - **Unknown sender:** no email is sent. An operator checks who sent it, then clicks **I have verified the sender** on the item.
   - **While held**, the item can only move to Needs Triage, Awaiting Information, Closed, Duplicate or Won't Fix.

## Turning it on (choose one; both are off by default)

Either is a server configuration change. Agree it with Paul before it is made.

**A. Pipe (cPanel → Email → Forwarders → Pipe to a program)**

```
/usr/local/bin/wp --path=/home/<account>/public_html rwf email-ingest
```

The command reads one raw message from STDIN and prints `created item N`, `duplicate item N` or `skipped (reason)`.

**B. IMAP poll (every five minutes)**

This needs the PHP `imap` extension. Add the following to `wp-config.php`; credentials are never stored in the database:

```php
define( 'RWF_EMAIL_IMAP_MAILBOX', '{mail.example.com:993/imap/ssl}INBOX' );
define( 'RWF_EMAIL_IMAP_USER', 'support@example.com' );
define( 'RWF_EMAIL_IMAP_PASSWORD', '…' );
```

- Unread messages are filed, at most 20 per run, and marked read once handled.
- The last run is stored in the option `rwf_email_poll_status`.
