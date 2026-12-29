# Incoming mail fetch and retained local folders

The pull button submits POST with the existing admin role, HTTPS policy and CSRF
token and returns to the unfiltered inbox. A zero-new result is explicitly
successful. Archived and trashed local copies remain visible by direct links
and counts; the fetch will not resurrect them. No automatic folder moves,
credential changes, deletion or remote modification.

The IMAP transport uses the same validated public DNS/TLS provider, EXAMINE and
BODY.PEEK only. It now parses responses by complete untagged frame, supports
interleaved unsolicited EXISTS/RECENT during SEARCH, bounded ESEARCH UID sets and
SEARCH MODSEQ, and binds literals to the requested outer FETCH UID. Wrong,
ambiguous and out-of-range responses fail closed. Safe diagnostic categories
distinguish connection, authentication, read-only, search, message, busy,
local storage and cursor failures; no raw provider response or password is shown.
An interrupted import keeps its cursor at the unprocessed UID and retains all
previously saved copies. Last fetch time means last attempted cursor update.
