-- Additive read-path indexes: safe on both new and existing schema 5 instances.
CREATE INDEX IF NOT EXISTS idx_media_usage_version_order
    ON content_media_usages (site_id, version_id, sort_order, usage_id);
CREATE INDEX IF NOT EXISTS idx_media_files_asset_variant_order
    ON media_files (site_id, media_id, variant_key, file_id);
CREATE INDEX IF NOT EXISTS idx_evidence_content_review_order
    ON evidence_links (site_id, content_id, review_status, block_id, evidence_id);
