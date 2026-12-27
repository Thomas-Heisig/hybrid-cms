CREATE TABLE content_items (
    site_id TEXT NOT NULL,
    content_id TEXT NOT NULL,
    legacy_id TEXT,
    created_at TEXT NOT NULL,
    created_by TEXT,
    deleted_at TEXT,
    PRIMARY KEY (site_id, content_id),
    UNIQUE (site_id, legacy_id)
);

CREATE TABLE content_versions (
    site_id TEXT NOT NULL,
    version_id TEXT NOT NULL,
    content_id TEXT NOT NULL,
    version_no INTEGER NOT NULL CHECK (version_no > 0),
    role_key TEXT NOT NULL,
    template_key TEXT NOT NULL,
    title TEXT NOT NULL,
    slug TEXT NOT NULL,
    summary TEXT,
    language TEXT NOT NULL,
    body_format TEXT NOT NULL,
    body_json TEXT NOT NULL,
    metadata_json TEXT NOT NULL DEFAULT '{}',
    lifecycle TEXT NOT NULL,
    schema_version INTEGER NOT NULL,
    created_by TEXT,
    created_at TEXT NOT NULL,
    source_commit TEXT,
    PRIMARY KEY (site_id, version_id),
    UNIQUE (site_id, content_id, version_no),
    UNIQUE (site_id, version_id, content_id),
    FOREIGN KEY (site_id, content_id) REFERENCES content_items (site_id, content_id)
);

CREATE TABLE content_publications (
    site_id TEXT NOT NULL,
    content_id TEXT NOT NULL,
    version_id TEXT NOT NULL,
    published_at TEXT,
    scheduled_at TEXT,
    expires_at TEXT,
    route TEXT NOT NULL,
    PRIMARY KEY (site_id, content_id, version_id),
    FOREIGN KEY (site_id, version_id, content_id)
        REFERENCES content_versions (site_id, version_id, content_id)
);

CREATE TABLE content_relations (
    site_id TEXT NOT NULL,
    relation_id TEXT NOT NULL,
    from_content_id TEXT NOT NULL,
    to_content_id TEXT NOT NULL,
    relation_type TEXT NOT NULL,
    sort_order INTEGER NOT NULL DEFAULT 0,
    label TEXT,
    created_at TEXT NOT NULL,
    PRIMARY KEY (site_id, relation_id),
    FOREIGN KEY (site_id, from_content_id) REFERENCES content_items (site_id, content_id),
    FOREIGN KEY (site_id, to_content_id) REFERENCES content_items (site_id, content_id)
);

CREATE TABLE content_field_definitions (
    site_id TEXT NOT NULL,
    role_key TEXT NOT NULL,
    field_key TEXT NOT NULL,
    value_type TEXT NOT NULL,
    label TEXT NOT NULL,
    public_visible INTEGER NOT NULL DEFAULT 0 CHECK (public_visible IN (0, 1)),
    sensitive INTEGER NOT NULL DEFAULT 0 CHECK (sensitive IN (0, 1)),
    validation_rules_json TEXT NOT NULL DEFAULT '{}',
    completeness_policy TEXT NOT NULL,
    PRIMARY KEY (site_id, role_key, field_key)
);

CREATE TABLE content_field_values (
    site_id TEXT NOT NULL,
    version_id TEXT NOT NULL,
    field_key TEXT NOT NULL,
    value_json TEXT NOT NULL,
    value_status TEXT NOT NULL,
    source_content_id TEXT,
    PRIMARY KEY (site_id, version_id, field_key),
    FOREIGN KEY (site_id, version_id) REFERENCES content_versions (site_id, version_id),
    FOREIGN KEY (site_id, source_content_id) REFERENCES content_items (site_id, content_id)
);

CREATE TABLE media_assets (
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
    PRIMARY KEY (site_id, media_id),
    UNIQUE (site_id, storage_key),
    UNIQUE (site_id, checksum)
);

CREATE TABLE evidence_links (
    evidence_id TEXT PRIMARY KEY NOT NULL,
    site_id TEXT NOT NULL,
    content_id TEXT NOT NULL,
    block_id TEXT,
    source_content_id TEXT NOT NULL,
    relation_type TEXT NOT NULL,
    locator TEXT,
    review_status TEXT NOT NULL,
    reviewed_by TEXT,
    reviewed_at TEXT,
    FOREIGN KEY (site_id, content_id) REFERENCES content_items (site_id, content_id),
    FOREIGN KEY (site_id, source_content_id) REFERENCES content_items (site_id, content_id)
);

CREATE TABLE editorial_tasks (
    site_id TEXT NOT NULL,
    task_id TEXT NOT NULL,
    content_id TEXT,
    field_key TEXT,
    task_type TEXT NOT NULL,
    status TEXT NOT NULL,
    assigned_to TEXT,
    created_at TEXT NOT NULL,
    completed_at TEXT,
    PRIMARY KEY (site_id, task_id),
    FOREIGN KEY (site_id, content_id) REFERENCES content_items (site_id, content_id)
);

CREATE INDEX content_versions_item_created
    ON content_versions (site_id, content_id, created_at);
CREATE INDEX content_publications_schedule
    ON content_publications (site_id, scheduled_at);
CREATE INDEX content_publications_route
    ON content_publications (site_id, route, published_at);
CREATE INDEX content_relations_from_order
    ON content_relations (site_id, from_content_id, sort_order);
CREATE INDEX editorial_tasks_status_assignee
    ON editorial_tasks (site_id, status, assigned_to);
