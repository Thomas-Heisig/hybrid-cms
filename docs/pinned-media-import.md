# Operator-pinned additive media import

The existing authenticated Medienkatalog offers an import only when the private
site-bound trusted-presentation.json contains an explicit pinned_media object.
The keys must be existing hashed compatibility assets. Each entry declares title,
mime, alt, creator, note and the exact HTTPS original source URL; no field is
supplied by the browser. At most eight JPEG/PNG/GIF/WebP/PDF files, 20 MiB per file,
24 MiB overall. No network reads. Native rights are always unverified on creation,
existing media are never edited or re-keyed.

The admin-only POST first produces a dry-run list and a revision of the exact
configuration and plan. A second CSRF-protected POST requires explicit confirmation
and that revision. The write lock rechecks every pin and existing file, refuses
collisions and nonempty WAL, creates a byte-exact integrity-checked backup, writes
only new files/metadata, and checks database integrity before commit. Failures
roll back and clean only newly created upload paths. Audit requested/completed
records include the count and backup hash. Repeating an already-completed run
is a no-op after a refreshed dry run. Existing same-checksum IDs are preserved,
not forcibly changed. The deterministic IDs derive from site ID, source path and
SHA-256; site-specific import timestamps and audit records remain local.

The CLI wrapper invokes the identical checked routine. No public API, role grants,
free path or file import, or automatic publication. A normal site with no pin does
not show the action.
