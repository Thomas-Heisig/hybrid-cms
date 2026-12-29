# Private additive recovery of local incoming/outgoing mail history

Use only a verified offline copy of the two previous local mail databases, not
an entire private/state directory, auth databases, passwords, SMTP/IMAP
configuration or credentials. Prepare a private operator package at
private/state/mail-recovery (directory 0700, files 0600 on Unix):

- mail-inbox.sqlite, SQLite schema v3 (mail_cursor and mail_messages)
- mail-outbox.sqlite, schema v0 (mail_attempts, mail_outbound_messages and
  mail_outbound_references)
- recovery-manifest.json: {"schema_version":1,"site_id":"SITE","mailbox_key":"HASH",
  "files":{"mail-inbox.sqlite":{"bytes":123,"sha256":"64 LOWERCASE HEX"},
  "mail-outbox.sqlite":{"bytes":456,"sha256":"64 LOWERCASE HEX"}}}

The mailbox key is the existing SHA-256 of the current incoming account identity
(site ID, validated IMAP host, username, port 993 and INBOX); never put a mailbox
password in the package. Verify source hashes and SQLite integrity under an
offline read lock; no pending WAL/SHM/journal. Protect copies as private
correspondence and never commit or place them under public/. The package is
never fetched over the network by the CMS.

In the existing admin mail settings choose Mail-Wiederherstellung
(admin-mail-recovery.php). The real admin account, HTTPS and CSRF are required.
First choose Bereitgestellte Maildaten prüfen: counts only, exact source hashes,
new/existing rows and conflicts; no changes. Check the explicit confirmation
and Geprüfte Maildaten wiederherstellen. A stale revision or conflict refuses the
whole review. The current mail-server account is not contacted; nothing is sent.

Absent destination files are created with an exclusive atomic hard link of a
verified temporary copy, never rename-over-existing. If the filesystem disables
hard links, fail closed. Existing destination data is locked, verified and
backed up byte-for-byte before inserting any missing known-table rows; exact
overlaps no-op, different same-key rows refuse, existing retrieval cursor
preserved. Existing send receipts, outgoing references, folder placement and
editorial status are not overwritten or re-keyed. Each destination is atomic;
a failure after one destination committed reports partial completion and allows
a new verified dry run. The complete package and backups remain private.
Do not enable outgoing mail before recovery of the previous send receipts.
No account recovery or password transfer is performed by this feature.
