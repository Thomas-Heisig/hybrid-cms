<?php
declare(strict_types=1);

function splitContentTypeLabels(): array
{
    return [
        'page' => 'Seite', 'post' => 'Beitrag', 'chronology' => 'Chronikeintrag',
        'topic' => 'Thema', 'chapter' => 'Kapitel', 'source' => 'Quelle',
        'reference' => 'Referenz', 'category' => 'Kategorie', 'place' => 'Ort',
        'collection' => 'Sammlung', 'navigation' => 'Navigation', 'project' => 'Projekt',
        'service' => 'Leistung', 'person' => 'Person',
    ];
}

function splitContentTypeLabel(string $type): string
{
    return splitContentTypeLabels()[$type] ?? $type;
}

function splitMissingRequiredFieldQuery(PDO $database): PDOStatement
{
    return $database->prepare(
        'SELECT d.label, d.sensitive FROM content_field_definitions d LEFT JOIN content_field_values f '
        . 'ON f.site_id = d.site_id AND f.field_key = d.field_key AND f.version_id = :version '
        . "WHERE d.site_id = :site AND d.role_key = :role AND d.completeness_policy = 'required' "
        . "AND (f.field_key IS NULL OR f.value_status <> 'provided') ORDER BY d.field_key"
    );
}

function splitMissingRequiredFieldLabels(array $fields, bool $includeSensitive = false): array
{
    return array_map(
        static fn(array $field): string => (int) $field['sensitive'] === 1 && !$includeSensitive
            ? 'Vertrauliches Pflichtfeld (Admin)' : $field['label'],
        $fields
    );
}

function splitPublicOverviewTypes(): array
{
    return ['beitraege' => 'post', 'sagen' => 'post', 'chronik' => 'chronology', 'orte' => 'place',
        'themen' => 'topic', 'personen' => 'person', 'quellen' => 'source', 'sammlungen' => 'collection', 'alle' => ''];
}

function splitContentMetadata(
    PDO $database,
    string $siteId,
    string $contentId,
    string $metadataJson,
    ?string $eventDate,
    ?array $topicIds
): string {
    if ($eventDate === null && $topicIds === null) {
        return $metadataJson;
    }
    $metadata = json_decode($metadataJson, false, 64, JSON_THROW_ON_ERROR);
    if (!$metadata instanceof stdClass) {
        throw new InvalidArgumentException('Die Inhaltsmetadaten können nicht verlustfrei bearbeitet werden.');
    }
    if ($eventDate !== null) {
        $eventDate = trim($eventDate);
        require_once __DIR__ . '/chronology.php';
        if (!\HybridCms\Chronology\validEventDate($eventDate)) {
            throw new InvalidArgumentException('Ungültiges Ereignisdatum. Erlaubt sind z. B. 0860, 2024-06-02, um 860, im 19. Jahrhundert oder 3500–2800 v. Chr.');
        }
        $metadata->chronology_event_date = $eventDate;
    }
    if ($topicIds !== null) {
        if (!array_is_list($topicIds) || count($topicIds) > 100) {
            throw new InvalidArgumentException('Die Themenauswahl ist ungültig oder zu groß.');
        }
        $seen = [];
        $previousTopicIds = splitContentTopicIds($database, $siteId, $contentId, $metadataJson);
        $topic = $database->prepare(
            'SELECT 1 FROM content_versions v JOIN content_items i ON i.site_id = v.site_id '
            . 'AND i.content_id = v.content_id AND i.deleted_at IS NULL '
            . 'WHERE v.site_id = :site AND v.content_id = :content AND v.role_key = :role '
            . 'AND v.version_no = (SELECT MAX(v2.version_no) FROM content_versions v2 '
            . 'WHERE v2.site_id = v.site_id AND v2.content_id = v.content_id)'
        );
        foreach ($topicIds as $id) {
            if (!is_string($id) || preg_match('/\A[a-f0-9]{32}\z/D', $id) !== 1
                || $id === $contentId || isset($seen[$id])) {
                throw new InvalidArgumentException('Die Themenauswahl enthält eine ungültige oder doppelte Kennung.');
            }
            $topic->execute(['site' => $siteId, 'content' => $id, 'role' => 'topic']);
            if ($topic->fetchColumn() === false && !in_array($id, $previousTopicIds, true)) {
                throw new InvalidArgumentException('Ein ausgewähltes Thema ist nicht verfügbar.');
            }
            $seen[$id] = true;
        }
        $metadata->editorial_topic_ids = $topicIds;
    }
    return json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
}

function splitContentTopicIds(PDO $database, string $siteId, string $contentId, string $metadataJson): array
{
    $metadata = json_decode($metadataJson, false, 64, JSON_THROW_ON_ERROR);
    if (!$metadata instanceof stdClass) {
        throw new SplitRuntimeException('Die Inhaltsmetadaten sind ungültig.');
    }
    if (property_exists($metadata, 'editorial_topic_ids')) {
        if (!is_array($metadata->editorial_topic_ids) || !array_is_list($metadata->editorial_topic_ids)) {
            throw new SplitRuntimeException('Die gespeicherte Themenzuordnung ist ungültig.');
        }
        foreach ($metadata->editorial_topic_ids as $id) {
            if (!is_string($id) || preg_match('/\A[a-f0-9]{32}\z/D', $id) !== 1) {
                throw new SplitRuntimeException('Die gespeicherte Themenzuordnung ist ungültig.');
            }
        }
        return $metadata->editorial_topic_ids;
    }
    $query = $database->prepare(
        "SELECT to_content_id FROM content_relations WHERE site_id = :site AND from_content_id = :content "
        . "AND relation_type = 'belongsTo' ORDER BY sort_order, relation_id"
    );
    $query->execute(['site' => $siteId, 'content' => $contentId]);
    return array_values(array_unique($query->fetchAll(PDO::FETCH_COLUMN)));
}

function splitAvailableTopics(PDO $database, string $siteId, ?string $excludeId = null): array
{
    $query = $database->prepare(
        "SELECT v.content_id, v.title FROM content_versions v JOIN content_items i "
        . "ON i.site_id = v.site_id AND i.content_id = v.content_id AND i.deleted_at IS NULL "
        . "WHERE v.site_id = :site AND v.role_key = 'topic' AND (:exclude IS NULL OR v.content_id <> :exclude_id) "
        . 'AND v.version_no = (SELECT MAX(v2.version_no) FROM content_versions v2 '
        . 'WHERE v2.site_id = v.site_id AND v2.content_id = v.content_id) ORDER BY v.title, v.content_id'
    );
    $query->execute(['site' => $siteId, 'exclude' => $excludeId, 'exclude_id' => $excludeId]);
    return $query->fetchAll();
}

function splitChangeContentType(string $contentId, int $expectedVersion, string $type, string $userId): int
{
    if (preg_match('/\A[a-f0-9]{32}\z/D', $contentId) !== 1 || $expectedVersion < 1
        || preg_match('/\A[a-z][a-z0-9_-]{0,63}\z/D', $type) !== 1) {
        throw new InvalidArgumentException('Inhaltskennung, Fassung oder Inhaltstyp ist ungültig.');
    }
    $siteId = splitSiteConfig()['site_id'];
    $db = splitContentDatabase();
    $cms = splitCmsDatabase();
    splitAssertContentActor($cms, $siteId, $userId);
    if (!in_array($type, splitContentRoles($db, $siteId), true)) {
        throw new InvalidArgumentException('Der Inhaltstyp ist nicht verfügbar.');
    }
    $db->beginTransaction();
    try {
        $query = $db->prepare(
            'SELECT v.* FROM content_versions v JOIN content_items i ON i.site_id = v.site_id '
            . 'AND i.content_id = v.content_id AND i.deleted_at IS NULL '
            . 'WHERE v.site_id = :site AND v.content_id = :content ORDER BY v.version_no DESC LIMIT 1'
        );
        $query->execute(['site' => $siteId, 'content' => $contentId]);
        $latest = $query->fetch();
        if (!is_array($latest) || !in_array($latest['lifecycle'], ['draft', 'published'], true)
            || (int) $latest['version_no'] !== $expectedVersion) {
            throw new InvalidArgumentException('Der Inhalt wurde geändert oder kann nicht bearbeitet werden. Bitte neu laden.');
        }
        if ($latest['role_key'] === $type) {
            throw new InvalidArgumentException('Dieser Inhaltstyp ist bereits ausgewählt.');
        }
        $fields = $db->prepare(
            'SELECT old.value_type AS old_type, old.sensitive AS old_sensitive, old.public_visible AS old_public, '
            . 'new.value_type AS new_type, new.sensitive AS new_sensitive, new.public_visible AS new_public '
            . 'FROM content_field_values f LEFT JOIN content_field_definitions old '
            . 'ON old.site_id = f.site_id AND old.role_key = :old_role AND old.field_key = f.field_key '
            . 'LEFT JOIN content_field_definitions new '
            . 'ON new.site_id = f.site_id AND new.role_key = :new_role AND new.field_key = f.field_key '
            . 'WHERE f.site_id = :site AND f.version_id = :version'
        );
        $fields->execute([
            'old_role' => $latest['role_key'], 'new_role' => $type,
            'site' => $siteId, 'version' => $latest['version_id'],
        ]);
        foreach ($fields->fetchAll() as $field) {
            if ($field['new_type'] !== null && ($field['old_type'] !== $field['new_type']
                || ($field['old_sensitive'] === null && !(int) $field['new_sensitive'])
                || ((int) $field['old_sensitive'] === 1 && !(int) $field['new_sensitive'])
                || (!(int) $field['old_public'] && (int) $field['new_public']))) {
                throw new InvalidArgumentException(
                    'Die Felddefinitionen des Zieltyps sind nicht kompatibel oder würden vertrauliche Angaben freigeben.'
                );
            }
        }
        $versionId = bin2hex(random_bytes(16));
        $number = $expectedVersion + 1;
        $details = ['version_id' => $versionId, 'version_no' => $number, 'old_type' => $latest['role_key'], 'new_type' => $type];
        splitRecordAudit($cms, $siteId, $userId, 'content.type_change_requested', 'content', $contentId,
            $details, gmdate('Y-m-d\TH:i:s\Z'));
        $insert = $db->prepare(
            'INSERT INTO content_versions (site_id, version_id, content_id, version_no, role_key, template_key, '
            . 'title, slug, summary, language, body_format, body_json, metadata_json, lifecycle, schema_version, created_by, created_at) '
            . 'SELECT site_id, :new_version, content_id, :number, :role, template_key, title, slug, summary, language, '
            . "body_format, body_json, metadata_json, 'draft', schema_version, :actor, :created "
            . 'FROM content_versions WHERE site_id = :site AND version_id = :base'
        );
        $insert->execute([
            'new_version' => $versionId, 'number' => $number, 'role' => $type, 'actor' => $userId,
            'created' => gmdate('Y-m-d\TH:i:s\Z'), 'site' => $siteId, 'base' => $latest['version_id'],
        ]);
        splitCopyContentFieldValues($db, $siteId, $latest['version_id'], $versionId);
        splitCopyContentMediaUsagesExactly($db, $siteId, $contentId, $latest['version_id'], $versionId);
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
    splitRecordAudit($cms, $siteId, $userId, 'content.type_changed', 'content', $contentId,
        $details, gmdate('Y-m-d\TH:i:s\Z'));
    return $number;
}

function splitChangeDraftLanguage(string $contentId, int $expectedVersion, string $language, string $userId): int
{
    if (preg_match('/\A[a-f0-9]{32}\z/D', $contentId) !== 1 || $expectedVersion < 1
        || $expectedVersion > 2147483646 || preg_match('/\A[a-z]{2}(?:-[A-Z]{2})?\z/D', $language) !== 1) {
        throw new InvalidArgumentException('Inhaltskennung, Fassung oder Sprache ist ungültig.');
    }
    $siteId = splitSiteConfig()['site_id'];
    $db = splitContentDatabase();
    $cms = splitCmsDatabase();
    splitAssertContentActor($cms, $siteId, $userId);
    $db->beginTransaction();
    try {
        $query = $db->prepare('SELECT v.version_id, v.version_no, v.language, v.lifecycle FROM content_versions v '
            . 'JOIN content_items i ON i.site_id = v.site_id AND i.content_id = v.content_id AND i.deleted_at IS NULL '
            . 'WHERE v.site_id = :site AND v.content_id = :content ORDER BY v.version_no DESC LIMIT 1');
        $query->execute(['site' => $siteId, 'content' => $contentId]);
        $latest = $query->fetch();
        $query->closeCursor();
        if (!is_array($latest) || $latest['lifecycle'] !== 'draft' || (int) $latest['version_no'] !== $expectedVersion) {
            throw new InvalidArgumentException('Der Entwurf wurde geändert oder ist nicht mehr verfügbar. Bitte neu laden.');
        }
        if ($latest['language'] === $language) {
            throw new InvalidArgumentException('Diese Sprache ist bereits zugewiesen.');
        }
        $versionId = bin2hex(random_bytes(16));
        $number = $expectedVersion + 1;
        $details = ['version_id' => $versionId, 'version_no' => $number,
            'old_language' => $latest['language'], 'new_language' => $language];
        splitRecordAudit($cms, $siteId, $userId, 'content.language_change_requested', 'content', $contentId,
            $details, gmdate('Y-m-d\TH:i:s\Z'));
        $insert = $db->prepare('INSERT INTO content_versions (site_id, version_id, content_id, version_no, role_key, '
            . 'template_key, title, slug, summary, language, body_format, body_json, metadata_json, lifecycle, '
            . 'schema_version, created_by, created_at) '
            . 'SELECT site_id, :version, content_id, :number, role_key, template_key, title, slug, summary, :language, '
            . "body_format, body_json, metadata_json, 'draft', schema_version, :actor, :created "
            . 'FROM content_versions WHERE site_id = :site AND version_id = :base');
        $insert->execute(['version' => $versionId, 'number' => $number, 'language' => $language,
            'actor' => $userId, 'created' => gmdate('Y-m-d\TH:i:s\Z'), 'site' => $siteId, 'base' => $latest['version_id']]);
        splitCopyContentFieldValues($db, $siteId, $latest['version_id'], $versionId);
        splitCopyContentMediaUsagesExactly($db, $siteId, $contentId, $latest['version_id'], $versionId);
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
    splitRecordAudit($cms, $siteId, $userId, 'content.language_changed', 'content', $contentId,
        $details, gmdate('Y-m-d\TH:i:s\Z'));
    return $number;
}

function splitArchiveContent(string $contentId, int $expectedVersion, string $userId): int
{
    if (preg_match('/\A[a-f0-9]{32}\z/D', $contentId) !== 1
        || $expectedVersion < 1 || $expectedVersion > 2147483646) {
        throw new InvalidArgumentException('Inhaltskennung oder Fassung ist ungültig.');
    }
    $siteId = splitSiteConfig()['site_id'];
    $db = splitContentDatabase();
    $cms = splitCmsDatabase();
    splitAssertAdminActor($cms, $siteId, $userId);
    $db->beginTransaction();
    try {
        $query = $db->prepare('SELECT v.version_id, v.version_no, v.lifecycle FROM content_versions v '
            . 'JOIN content_items i ON i.site_id = v.site_id AND i.content_id = v.content_id AND i.deleted_at IS NULL '
            . 'WHERE v.site_id = :site AND v.content_id = :content ORDER BY v.version_no DESC LIMIT 1');
        $query->execute(['site' => $siteId, 'content' => $contentId]);
        $latest = $query->fetch();
        $query->closeCursor();
        if (!is_array($latest) || !in_array($latest['lifecycle'], ['draft', 'published'], true)
            || (int) $latest['version_no'] !== $expectedVersion) {
            throw new InvalidArgumentException('Der Inhalt wurde geändert oder kann nicht archiviert werden. Bitte neu laden.');
        }
        $versionId = bin2hex(random_bytes(16));
        $number = $expectedVersion + 1;
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $details = ['version_id' => $versionId, 'version_no' => $number, 'base_version_id' => $latest['version_id']];
        splitRecordAudit($cms, $siteId, $userId, 'content.archive_requested', 'content', $contentId, $details, $now);
        splitInsertArchivedVersion($db, $siteId, $contentId, $latest['version_id'], $versionId, $number, $userId, $now);
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
    splitRecordAudit($cms, $siteId, $userId, 'content.archived', 'content', $contentId, $details, gmdate('Y-m-d\TH:i:s\Z'));
    return $number;
}

function splitInsertArchivedVersion(PDO $db, string $siteId, string $contentId, string $baseVersion,
    string $versionId, int $number, string $actor, string $now): void
{
    $expire = $db->prepare('UPDATE content_publications SET expires_at = :now '
        . 'WHERE site_id = :site AND content_id = :content AND (expires_at IS NULL OR expires_at > :cutoff)');
    $expire->execute(['now' => $now, 'site' => $siteId, 'content' => $contentId, 'cutoff' => $now]);
    $insert = $db->prepare(
        'INSERT INTO content_versions (site_id, version_id, content_id, version_no, role_key, template_key, '
        . 'title, slug, summary, language, body_format, body_json, metadata_json, lifecycle, schema_version, created_by, created_at) '
        . 'SELECT site_id, :new_version, content_id, :number, role_key, template_key, title, slug, summary, language, '
        . "body_format, body_json, metadata_json, 'archived', schema_version, :actor, :created "
        . 'FROM content_versions WHERE site_id = :site AND content_id = :content AND version_id = :base'
    );
    $insert->execute(['new_version' => $versionId, 'number' => $number, 'actor' => $actor,
        'created' => $now, 'site' => $siteId, 'content' => $contentId, 'base' => $baseVersion]);
    if ($insert->rowCount() !== 1) {
        throw new SplitRuntimeException('Die Archivfassung konnte nicht erstellt werden.');
    }
    splitCopyContentFieldValues($db, $siteId, $baseVersion, $versionId);
    splitCopyContentMediaUsagesExactly($db, $siteId, $contentId, $baseVersion, $versionId);
}

function splitCopyContentMediaUsagesExactly(
    PDO $database,
    string $siteId,
    string $contentId,
    string $sourceVersionId,
    string $targetVersionId
): void {
    $select = $database->prepare(
        'SELECT media_id, block_id, usage_role, sort_order, created_at FROM content_media_usages '
        . 'WHERE site_id = :site AND content_id = :content AND version_id = :version'
    );
    $select->execute(['site' => $siteId, 'content' => $contentId, 'version' => $sourceVersionId]);
    $insert = $database->prepare(
        'INSERT INTO content_media_usages '
        . '(site_id, usage_id, media_id, content_id, version_id, block_id, usage_role, sort_order, created_at) '
        . 'VALUES (:site, :usage, :media, :content, :version, :block, :role, :sort, :created)'
    );
    foreach ($select->fetchAll() as $usage) {
        $insert->execute([
            'site' => $siteId, 'usage' => bin2hex(random_bytes(16)), 'media' => $usage['media_id'],
            'content' => $contentId, 'version' => $targetVersionId, 'block' => $usage['block_id'],
            'role' => $usage['usage_role'], 'sort' => $usage['sort_order'], 'created' => $usage['created_at'],
        ]);
    }
}
