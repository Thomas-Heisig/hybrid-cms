CREATE TABLE media_assets_v3 (
    site_id TEXT NOT NULL,
    media_id TEXT NOT NULL,
    storage_key TEXT NOT NULL,
    media_type TEXT NOT NULL,
    mime_type TEXT NOT NULL,
    checksum TEXT NOT NULL,
    title TEXT,
    alt_text TEXT,
    creator TEXT,
    license TEXT,
    rights_status TEXT NOT NULL,
    source_url TEXT,
    created_at TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'active',
    deleted INTEGER NOT NULL DEFAULT 0 CHECK (deleted IN (0, 1)),
    deleted_at TEXT,
    metadata_json TEXT NOT NULL DEFAULT '{}',
    PRIMARY KEY (site_id, media_id),
    UNIQUE (site_id, storage_key)
);

INSERT INTO media_assets_v3 (
    site_id, media_id, storage_key, media_type, mime_type, checksum, title,
    alt_text, creator, license, rights_status, source_url, created_at, status,
    deleted, deleted_at, metadata_json
)
SELECT
    site_id, media_id, storage_key, media_type, mime_type, checksum, title,
    alt_text, creator, license, rights_status, source_url, created_at, status,
    deleted, deleted_at, metadata_json
FROM media_assets;

DROP TABLE media_assets;
ALTER TABLE media_assets_v3 RENAME TO media_assets;
