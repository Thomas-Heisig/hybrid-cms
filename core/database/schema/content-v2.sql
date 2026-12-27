ALTER TABLE media_assets ADD COLUMN status TEXT NOT NULL DEFAULT 'active';
ALTER TABLE media_assets ADD COLUMN deleted INTEGER NOT NULL DEFAULT 0 CHECK (deleted IN (0, 1));
ALTER TABLE media_assets ADD COLUMN deleted_at TEXT;
ALTER TABLE media_assets ADD COLUMN metadata_json TEXT NOT NULL DEFAULT '{}';

CREATE TABLE media_asset_sources (
    site_id TEXT NOT NULL,
    media_id TEXT NOT NULL,
    source_system TEXT NOT NULL,
    legacy_id TEXT NOT NULL,
    source_path TEXT,
    PRIMARY KEY (site_id, source_system, legacy_id),
    FOREIGN KEY (site_id, media_id) REFERENCES media_assets (site_id, media_id)
);

CREATE TABLE media_files (
    site_id TEXT NOT NULL,
    file_id TEXT NOT NULL,
    media_id TEXT NOT NULL,
    variant_key TEXT NOT NULL,
    storage_key TEXT NOT NULL,
    mime_type TEXT NOT NULL,
    byte_size INTEGER NOT NULL CHECK (byte_size >= 0),
    checksum TEXT NOT NULL,
    PRIMARY KEY (site_id, file_id),
    UNIQUE (site_id, storage_key),
    FOREIGN KEY (site_id, media_id) REFERENCES media_assets (site_id, media_id)
);

CREATE TABLE media_asset_versions (
    site_id TEXT NOT NULL,
    media_version_id TEXT NOT NULL,
    media_id TEXT NOT NULL,
    legacy_version_id TEXT,
    version_no INTEGER NOT NULL CHECK (version_no > 0),
    created_at TEXT NOT NULL,
    change_summary TEXT,
    snapshot_json TEXT NOT NULL,
    PRIMARY KEY (site_id, media_version_id),
    UNIQUE (site_id, media_id, version_no),
    UNIQUE (site_id, legacy_version_id),
    FOREIGN KEY (site_id, media_id) REFERENCES media_assets (site_id, media_id)
);

CREATE TABLE content_media_usages (
    site_id TEXT NOT NULL,
    usage_id TEXT NOT NULL,
    media_id TEXT NOT NULL,
    content_id TEXT,
    version_id TEXT,
    block_id TEXT,
    usage_role TEXT NOT NULL,
    sort_order INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL,
    PRIMARY KEY (site_id, usage_id),
    CHECK ((content_id IS NULL) = (version_id IS NULL)),
    FOREIGN KEY (site_id, media_id) REFERENCES media_assets (site_id, media_id),
    FOREIGN KEY (site_id, version_id, content_id)
        REFERENCES content_versions (site_id, version_id, content_id)
);

CREATE INDEX media_files_asset_variant
    ON media_files (site_id, media_id, variant_key);
CREATE INDEX media_files_checksum
    ON media_files (site_id, checksum);
CREATE INDEX media_asset_versions_history
    ON media_asset_versions (site_id, media_id, version_no);
CREATE INDEX content_media_usages_media
    ON content_media_usages (site_id, media_id);
CREATE INDEX content_media_usages_content
    ON content_media_usages (site_id, content_id, version_id);
