<?php
declare(strict_types=1);

function splitListLegacyDrafts(PDO $database, string $siteId, string $search, string $status, int $page): array
{
    if (strlen($search) > 128 || !mb_check_encoding($search, 'UTF-8')
        || !in_array($status, ['', 'pending-review', 'recovered'], true) || $page < 1 || $page > 1000000) {
        throw new InvalidArgumentException('Suche, Status oder Seitennummer ist ungültig.');
    }
    $term = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], trim($search)) . '%';
    $from = ' FROM content_working_drafts d '
        . 'JOIN content_versions v ON v.site_id = d.site_id AND v.content_id = d.content_id '
        . 'AND v.version_no = (SELECT MAX(v2.version_no) FROM content_versions v2 '
        . 'WHERE v2.site_id = d.site_id AND v2.content_id = d.content_id) '
        . "WHERE d.site_id = :site_id AND (v.title LIKE :term1 ESCAPE '!' "
        . "OR d.legacy_source_id LIKE :term2 ESCAPE '!' OR d.legacy_namespace LIKE :term3 ESCAPE '!' "
        . "OR d.snapshot_json LIKE :term4 ESCAPE '!')";
    $parameters = ['site_id' => $siteId, 'term1' => $term, 'term2' => $term, 'term3' => $term, 'term4' => $term];
    if ($status !== '') {
        $from .= ' AND d.resolution_status = :status';
        $parameters['status'] = $status;
    }
    $count = $database->prepare('SELECT COUNT(*)' . $from);
    $count->execute($parameters);
    $total = (int) $count->fetchColumn();
    $query = $database->prepare(
        'SELECT d.draft_id, d.content_id, d.legacy_namespace, d.legacy_source_id, d.updated_at, '
        . 'd.resolution_status, v.title' . $from
        . ' ORDER BY d.updated_at DESC, d.draft_id ASC LIMIT 50 OFFSET :offset'
    );
    foreach ($parameters as $key => $value) {
        $query->bindValue(':' . $key, $value, PDO::PARAM_STR);
    }
    $query->bindValue(':offset', ($page - 1) * 50, PDO::PARAM_INT);
    $query->execute();
    return ['items' => $query->fetchAll(), 'total' => $total, 'page' => $page, 'pages' => max(1, (int) ceil($total / 50))];
}

function splitRecoverLegacyDraft(string $draftId, string $expectedVersionId, string $actorId): string
{
    foreach ([$draftId, $expectedVersionId] as $id) {
        if (preg_match('/\A[a-f0-9]{32}\z/D', $id) !== 1) {
            throw new InvalidArgumentException('Ungültige Entwurfs- oder Fassungskennung.');
        }
    }
    $siteId = splitSiteConfig()['site_id'];
    $cms = splitCmsDatabase();
    splitAssertAdminActor($cms, $siteId, $actorId);
    $database = splitContentDatabase();
    $database->beginTransaction();
    try {
        $query = $database->prepare(
            'SELECT d.*, i.deleted_at FROM content_working_drafts d '
            . 'JOIN content_items i ON i.site_id = d.site_id AND i.content_id = d.content_id '
            . 'WHERE d.site_id = :site AND d.draft_id = :draft'
        );
        $query->execute(['site' => $siteId, 'draft' => $draftId]);
        $draft = $query->fetch();
        if (!is_array($draft) || $draft['deleted_at'] !== null || $draft['legacy_namespace'] !== 'classic'
            || $draft['resolution_status'] !== 'pending-review') {
            throw new InvalidArgumentException('Dieser Arbeitsentwurf kann nicht übernommen werden.');
        }
        if ($draft['conflict_marker'] !== null && $draft['conflict_marker'] !== '') {
            throw new InvalidArgumentException('Der Altentwurf enthält einen Konfliktmarker und muss manuell geprüft werden.');
        }
        $latestQuery = $database->prepare(
            'SELECT version_id, version_no, role_key, template_key, language, schema_version, metadata_json, lifecycle, slug '
            . 'FROM content_versions WHERE site_id = :site AND content_id = :content '
            . 'ORDER BY version_no DESC LIMIT 1'
        );
        $latestQuery->execute(['site' => $siteId, 'content' => $draft['content_id']]);
        $latest = $latestQuery->fetch();
        if (!is_array($latest) || $latest['version_id'] !== $expectedVersionId
            || $latest['version_id'] !== $draft['base_version_id']
            || !in_array($latest['lifecycle'], ['draft', 'published'], true)) {
            throw new InvalidArgumentException('Die Basisfassung ist nicht mehr aktuell. Bitte den Konflikt manuell prüfen.');
        }
        $snapshot = json_decode($draft['snapshot_json'], true, 64, JSON_THROW_ON_ERROR);
        if (!is_array($snapshot) || array_is_list($snapshot)) {
            throw new InvalidArgumentException('Der Altentwurf enthält keinen gültigen Snapshot.');
        }
        foreach (['title' => 180, 'slug' => 100, 'excerpt' => 500, 'body' => 200000] as $key => $limit) {
            if (!is_string($snapshot[$key] ?? null) || strlen($snapshot[$key]) > $limit
                || !mb_check_encoding($snapshot[$key], 'UTF-8')) {
                throw new InvalidArgumentException('Der Altentwurf enthält ungültige oder zu lange Textfelder.');
            }
        }
        if (trim($snapshot['title']) === ''
            || preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $snapshot['slug']) !== 1
            || !in_array($snapshot['body_format'] ?? null, ['plain', 'structured'], true)
            || !in_array($snapshot['type'] ?? null, ['page', 'post'], true)
            || $snapshot['type'] !== $latest['role_key']
            || !is_array($snapshot['relations'] ?? null)) {
            throw new InvalidArgumentException('Adresse, Inhaltstyp, Format oder Beziehungen des Altentwurfs sind ungültig.');
        }
        $slugQuery = $database->prepare(
            'SELECT 1 FROM content_versions WHERE site_id = :site AND slug = :slug AND content_id <> :content LIMIT 1'
        );
        $slugQuery->execute(['site' => $siteId, 'slug' => $snapshot['slug'], 'content' => $draft['content_id']]);
        if ($snapshot['slug'] !== $latest['slug'] && $slugQuery->fetchColumn() !== false) {
            throw new InvalidArgumentException('Die Adresse des Altentwurfs ist einem anderen Inhalt zugeordnet.');
        }
        $metadata = json_decode($latest['metadata_json'], false, 64, JSON_THROW_ON_ERROR);
        if (!$metadata instanceof stdClass || property_exists($metadata, 'legacy_working_draft_recovery')) {
            throw new InvalidArgumentException('Die Metadaten der Basisfassung können nicht verlustfrei erweitert werden.');
        }
        $metadata->legacy_working_draft_recovery = [
            'draft_id' => $draftId,
            'base_version_id' => $draft['base_version_id'],
            'snapshot_json' => $draft['snapshot_json'],
        ];
        $versionId = bin2hex(random_bytes(16));
        $now = gmdate('Y-m-d\TH:i:s\Z');
        splitRecordAudit($cms, $siteId, $actorId, 'legacy_draft.recovery_requested', 'content', $draft['content_id'],
            ['draft_id' => $draftId, 'version_id' => $versionId], $now);
        $insert = $database->prepare(
            'INSERT INTO content_versions (site_id, version_id, content_id, version_no, role_key, template_key, '
            . 'title, slug, summary, language, body_format, body_json, metadata_json, lifecycle, schema_version, '
            . 'created_by, created_at) VALUES (:site, :version, :content, :number, :role, :template, :title, :slug, '
            . ':summary, :language, :format, :body, :metadata, :lifecycle, :schema, :actor, :created)'
        );
        $insert->execute([
            'site' => $siteId, 'version' => $versionId, 'content' => $draft['content_id'],
            'number' => (int) $latest['version_no'] + 1, 'role' => $latest['role_key'],
            'template' => $latest['template_key'], 'title' => $snapshot['title'], 'slug' => $snapshot['slug'],
            'summary' => $snapshot['excerpt'], 'language' => $latest['language'], 'format' => $snapshot['body_format'],
            'body' => json_encode($snapshot['body'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'metadata' => json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'lifecycle' => 'draft', 'schema' => (int) $latest['schema_version'], 'actor' => $actorId, 'created' => $now,
        ]);
        splitCopyContentFieldValues($database, $siteId, $latest['version_id'], $versionId);
        splitCopyContentMediaUsages($database, $siteId, $draft['content_id'], $latest['version_id'], $versionId);
        $update = $database->prepare(
            "UPDATE content_working_drafts SET resolution_status = 'recovered' "
            . "WHERE site_id = :site AND draft_id = :draft AND resolution_status = 'pending-review'"
        );
        $update->execute(['site' => $siteId, 'draft' => $draftId]);
        if ($update->rowCount() !== 1) {
            throw new RuntimeException('Der Altentwurf wurde zwischenzeitlich geändert.');
        }
        $database->commit();
        splitRecordAudit($cms, $siteId, $actorId, 'legacy_draft.recovered', 'content', $draft['content_id'],
            ['draft_id' => $draftId, 'version_id' => $versionId], $now);
        return $draft['content_id'];
    } catch (Throwable $error) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        throw $error;
    }
}
