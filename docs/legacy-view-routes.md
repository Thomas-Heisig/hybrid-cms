# Optional historical overview routes

For migrated installations only, the site operator may place a private file
`private/config/legacy-view-routes.json` (mode 0600 on Unix):

```json
{"schema_version":1,"site_id":"example-site","views":["themen","beitraege","seiten","galerie","suche"]}
```

The five names are a closed allowlist. Omit unused names; no arbitrary
destination URL can be specified. Without this file behavior is unchanged.
The exact historic `/index.php?view=...` addresses redirect to the
corresponding native themes/posts/all-content/gallery/search routes.
Gallery and search optionally translate a single `suche` parameter to
native `q` (valid UTF-8 ≤128 bytes, safely URL encoded). Duplicate, extra,
invalid, and unknown parameters are never redirected. Explicit registered
content aliases retain precedence; existing private, unlisted, unresolved,
or conflicting content aliases never fall back to a generic overview.
No alias writes data or accesses drafts. Existing native URLs and site-owned
compatibility presentation remain available.
