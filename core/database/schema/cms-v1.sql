CREATE TABLE cms_instance (
    site_id TEXT PRIMARY KEY NOT NULL,
    site_key TEXT NOT NULL UNIQUE,
    site_name TEXT NOT NULL,
    core_version TEXT NOT NULL,
    core_schema_version INTEGER NOT NULL,
    data_schema_version INTEGER NOT NULL,
    active_data_revision TEXT,
    last_sync_at TEXT,
    sync_status TEXT NOT NULL DEFAULT 'idle'
);

CREATE TABLE cms_users (
    site_id TEXT NOT NULL,
    user_id TEXT NOT NULL,
    login_name TEXT NOT NULL,
    display_name TEXT NOT NULL,
    email TEXT,
    password_hash TEXT NOT NULL,
    status TEXT NOT NULL,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    last_login_at TEXT,
    PRIMARY KEY (site_id, user_id),
    UNIQUE (site_id, login_name),
    UNIQUE (site_id, email),
    FOREIGN KEY (site_id) REFERENCES cms_instance (site_id)
);

CREATE TABLE cms_roles (
    site_id TEXT NOT NULL,
    role_key TEXT NOT NULL,
    name TEXT NOT NULL,
    description TEXT,
    PRIMARY KEY (site_id, role_key),
    FOREIGN KEY (site_id) REFERENCES cms_instance (site_id)
);

CREATE TABLE cms_user_roles (
    site_id TEXT NOT NULL,
    user_id TEXT NOT NULL,
    role_key TEXT NOT NULL,
    granted_by TEXT,
    granted_at TEXT NOT NULL,
    PRIMARY KEY (site_id, user_id, role_key),
    FOREIGN KEY (site_id, user_id) REFERENCES cms_users (site_id, user_id),
    FOREIGN KEY (site_id, role_key) REFERENCES cms_roles (site_id, role_key),
    FOREIGN KEY (site_id, granted_by) REFERENCES cms_users (site_id, user_id)
);

CREATE TABLE cms_sync_runs (
    run_id TEXT PRIMARY KEY NOT NULL,
    site_id TEXT NOT NULL,
    source_revision TEXT NOT NULL,
    started_at TEXT NOT NULL,
    finished_at TEXT,
    status TEXT NOT NULL,
    created_count INTEGER NOT NULL DEFAULT 0 CHECK (created_count >= 0),
    updated_count INTEGER NOT NULL DEFAULT 0 CHECK (updated_count >= 0),
    error_summary TEXT,
    FOREIGN KEY (site_id) REFERENCES cms_instance (site_id)
);

CREATE TABLE cms_audit_events (
    event_id TEXT PRIMARY KEY NOT NULL,
    site_id TEXT NOT NULL,
    actor_id TEXT,
    action TEXT NOT NULL,
    object_type TEXT NOT NULL,
    object_id TEXT,
    created_at TEXT NOT NULL,
    details_json TEXT NOT NULL DEFAULT '{}',
    FOREIGN KEY (site_id) REFERENCES cms_instance (site_id),
    FOREIGN KEY (site_id, actor_id) REFERENCES cms_users (site_id, user_id)
);

CREATE INDEX cms_sync_runs_site_started
    ON cms_sync_runs (site_id, started_at);
CREATE INDEX cms_audit_events_site_created
    ON cms_audit_events (site_id, created_at);
