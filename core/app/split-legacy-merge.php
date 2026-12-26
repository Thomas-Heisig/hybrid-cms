<?php
declare(strict_types=1);

function splitMergeLegacyDrafts(PDO $database, string $siteId, bool $apply): array
{
    $database->beginTransaction();
    try {
        $query = $database->prepare(
            "SELECT d.*, i.deleted_at, v.version_id AS latest_id, v.version_no, v.role_key, v.template_key, "
            . 'v.title, v.slug, v.summary, v.language, v.body_format, v.body_json, v.metadata_json, '
            . 'v.lifecycle, v.schema_version FROM content_working_drafts d '
            . 'JOIN content_items i ON i.site_id = d.site_id AND i.content_id = d.content_id '
            . 'JOIN content_versions v ON v.site_id = d.site_id AND v.content_id = d.content_id '
            . 'AND v.version_no = (SELECT MAX(v2.version_no) FROM content_versions v2 '
            . 'WHERE v2.site_id = d.site_id AND v2.content_id = d.content_id) '
            . "WHERE d.site_id = :site AND d.resolution_status = 'pending-review' ORDER BY d.draft_id"
        );
        $query->execute(['site' => $siteId]);
        $drafts = $query->fetchAll();
        $query->closeCursor();
        $pending = $database->prepare(
            "SELECT COUNT(*) FROM content_working_drafts WHERE site_id = :site AND resolution_status = 'pending-review'"
        );
        $pending->execute(['site' => $siteId]);
        if ((int) $pending->fetchColumn() !== count($drafts)) {
            throw new RuntimeException('Nicht alle Altentwürfe haben einen zugehörigen Inhalt und eine Fassung.');
        }
        $counts = ['merged' => 0, 'manual_review' => 0];
        $seen = [];
        $insert = $database->prepare(
            'INSERT INTO content_versions (site_id, version_id, content_id, version_no, role_key, template_key, '
            . 'title, slug, summary, language, body_format, body_json, metadata_json, lifecycle, schema_version, '
            . 'created_by, created_at) VALUES (:site, :version, :content, :number, :role, :template, :title, :slug, '
            . ':summary, :language, :format, :body, :metadata, :lifecycle, :schema, NULL, :created)'
        );
        $update = $database->prepare(
            'UPDATE content_working_drafts SET resolution_status = :status '
            . "WHERE site_id = :site AND draft_id = :draft AND resolution_status = 'pending-review'"
        );
        foreach ($drafts as $draft) {
            if ($draft['legacy_namespace'] !== 'classic' || $draft['deleted_at'] !== null
                || $draft['base_version_id'] !== $draft['latest_id']
                || !in_array($draft['lifecycle'], ['draft', 'published'], true)
                || ($draft['conflict_marker'] !== null && $draft['conflict_marker'] !== '')
                || isset($seen[$draft['content_id']])) {
                throw new RuntimeException('Ein Altentwurf hat eine veraltete oder nicht unterstützte Basis: '
                    . $draft['draft_id']);
            }
            $seen[$draft['content_id']] = true;
            $snapshot = json_decode($draft['snapshot_json'], true, 64, JSON_THROW_ON_ERROR);
            if (!is_array($snapshot) || array_is_list($snapshot)) {
                throw new RuntimeException('Ein Altentwurf enthält keinen gültigen Snapshot: ' . $draft['draft_id']);
            }
            foreach (['title', 'slug', 'excerpt', 'body', 'body_format', 'type'] as $field) {
                if (!is_string($snapshot[$field] ?? null)) {
                    throw new RuntimeException('Ein Altentwurf enthält ein ungültiges Feld: ' . $draft['draft_id']);
                }
                if ($snapshot['type'] !== $draft['role_key']
                    || !in_array($snapshot['body_format'], ['plain', 'structured'], true)) {
                    throw new RuntimeException('Inhaltstyp oder Format des Altentwurfs wird nicht unterstützt: '
                        . $draft['draft_id']);
                }
            }
            $body = json_decode($draft['body_json'], true, 64, JSON_THROW_ON_ERROR);
            $different = $snapshot['title'] !== $draft['title'] || $snapshot['slug'] !== $draft['slug']
                || $snapshot['excerpt'] !== ($draft['summary'] ?? '')
                || $snapshot['body'] !== $body || $snapshot['body_format'] !== $draft['body_format']
                || $snapshot['type'] !== $draft['role_key'];
            $counts['merged']++;
            if ($different) {
                $counts['manual_review']++;
            }
            $metadata = json_decode($draft['metadata_json'], false, 64, JSON_THROW_ON_ERROR);
            if (!$metadata instanceof stdClass || property_exists($metadata, 'legacy_merge_source')) {
                throw new RuntimeException('Die Metadaten können nicht verlustfrei erweitert werden: ' . $draft['draft_id']);
            }
            $metadata->legacy_merge_source = [
                'draft_id' => $draft['draft_id'], 'base_version_id' => $draft['base_version_id'],
            ];
            $sourceId = bin2hex(random_bytes(16));
            $values = [
                'site' => $siteId, 'version' => $sourceId, 'content' => $draft['content_id'],
                'number' => (int) $draft['version_no'] + 1, 'role' => $draft['role_key'],
                'template' => $draft['template_key'], 'title' => $snapshot['title'], 'slug' => $snapshot['slug'],
                'summary' => $snapshot['excerpt'], 'language' => $draft['language'], 'format' => $snapshot['body_format'],
                'body' => json_encode($snapshot['body'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'metadata' => json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'lifecycle' => 'archived',
                'schema' => (int) $draft['schema_version'], 'created' => $draft['updated_at'],
            ];
            $insert->execute($values);
            splitCopyContentFieldValues($database, $siteId, $draft['latest_id'], $sourceId);
            splitCopyContentMediaUsagesExactly($database, $siteId, $draft['content_id'], $draft['latest_id'], $sourceId);
            $versionId = bin2hex(random_bytes(16));
            $values['version'] = $versionId;
            $values['number']++;
            $values['title'] = $draft['title'];
            $values['slug'] = $draft['slug'];
            $values['summary'] = $draft['summary'];
            $values['format'] = $draft['body_format'];
            $values['body'] = $draft['body_json'];
            $values['metadata'] = $draft['metadata_json'];
            $values['lifecycle'] = 'draft';
            $values['created'] = gmdate('Y-m-d\TH:i:s\Z');
            $insert->execute($values);
            splitCopyContentFieldValues($database, $siteId, $draft['latest_id'], $versionId);
            splitCopyContentMediaUsagesExactly($database, $siteId, $draft['content_id'], $draft['latest_id'], $versionId);
            $update->execute([
                'site' => $siteId, 'draft' => $draft['draft_id'],
                'status' => $different ? 'merge-review' : 'recovered',
            ]);
            if ($update->rowCount() !== 1) {
                throw new RuntimeException('Ein Altentwurf wurde zwischenzeitlich geändert: ' . $draft['draft_id']);
            }
        }
        if ($database->query('PRAGMA foreign_key_check')->fetch() !== false) {
            throw new RuntimeException('Die Zusammenführung würde ungültige Fremdschlüssel erzeugen.');
        }
        if ($apply) {
            $database->commit();
        } else {
            $database->rollBack();
        }

        return $counts;
    } catch (Throwable $error) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        throw $error;
    }
}

