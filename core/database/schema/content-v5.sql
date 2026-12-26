ALTER TABLE content_items ADD COLUMN legacy_namespace TEXT;
ALTER TABLE content_items ADD COLUMN legacy_source_id TEXT;
ALTER TABLE content_versions ADD COLUMN legacy_namespace TEXT;
ALTER TABLE content_versions ADD COLUMN legacy_source_id TEXT;
ALTER TABLE content_relations ADD COLUMN legacy_namespace TEXT;
ALTER TABLE content_relations ADD COLUMN legacy_source_id TEXT;

CREATE UNIQUE INDEX content_items_legacy_source
    ON content_items (site_id, legacy_namespace, legacy_source_id);
CREATE UNIQUE INDEX content_versions_legacy_source
    ON content_versions (site_id, legacy_namespace, legacy_source_id);
CREATE UNIQUE INDEX content_relations_legacy_source
    ON content_relations (site_id, legacy_namespace, legacy_source_id);

CREATE TABLE content_working_drafts (
    site_id TEXT NOT NULL,
    draft_id TEXT NOT NULL,
    legacy_namespace TEXT NOT NULL,
    legacy_source_id TEXT NOT NULL,
    content_id TEXT NOT NULL,
    base_version_id TEXT,
    snapshot_json TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    updated_by TEXT,
    conflict_marker TEXT,
    resolution_status TEXT NOT NULL,
    PRIMARY KEY (site_id, draft_id),
    UNIQUE (site_id, legacy_namespace, legacy_source_id),
    FOREIGN KEY (site_id, content_id) REFERENCES content_items (site_id, content_id),
    FOREIGN KEY (site_id, base_version_id, content_id)
        REFERENCES content_versions (site_id, version_id, content_id)
);

CREATE TABLE content_redirects (
    site_id TEXT NOT NULL,
    redirect_id TEXT NOT NULL,
    legacy_namespace TEXT NOT NULL,
    legacy_source_id TEXT NOT NULL,
    old_path TEXT NOT NULL,
    new_path TEXT NOT NULL,
    source TEXT NOT NULL,
    created_at TEXT NOT NULL,
    target_content_id TEXT,
    resolution_status TEXT NOT NULL,
    PRIMARY KEY (site_id, redirect_id),
    UNIQUE (site_id, legacy_namespace, legacy_source_id),
    FOREIGN KEY (site_id, target_content_id) REFERENCES content_items (site_id, content_id)
);

CREATE TABLE legacy_import_records (
    site_id TEXT NOT NULL,
    source_system TEXT NOT NULL,
    record_type TEXT NOT NULL,
    source_id TEXT NOT NULL,
    source_path TEXT NOT NULL,
    payload_json TEXT NOT NULL,
    target_content_id TEXT,
    target_version_id TEXT,
    import_status TEXT NOT NULL,
    PRIMARY KEY (site_id, source_system, record_type, source_id),
    CHECK (target_version_id IS NULL OR target_content_id IS NOT NULL),
    FOREIGN KEY (site_id, target_content_id) REFERENCES content_items (site_id, content_id),
    FOREIGN KEY (site_id, target_version_id, target_content_id)
        REFERENCES content_versions (site_id, version_id, content_id)
);

CREATE TABLE legacy_import_runs (
    site_id TEXT NOT NULL,
    source_system TEXT NOT NULL,
    source_sha256 TEXT NOT NULL,
    source_path TEXT NOT NULL,
    imported_at TEXT NOT NULL,
    counts_json TEXT NOT NULL,
    PRIMARY KEY (site_id, source_system, source_sha256)
);

CREATE INDEX content_working_drafts_content
    ON content_working_drafts (site_id, content_id, updated_at);
CREATE INDEX content_redirects_old_path
    ON content_redirects (site_id, old_path);
CREATE INDEX legacy_import_records_target
    ON legacy_import_records (site_id, target_content_id, target_version_id);
