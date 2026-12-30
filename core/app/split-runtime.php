<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/split-themes.php';
require_once __DIR__ . '/split-media-metadata.php';
require_once __DIR__ . '/split-content-types.php';
require_once __DIR__ . '/split-content-layout.php';
require_once __DIR__ . '/split-localization.php';
require_once __DIR__ . '/split-child-content.php';

const SPLIT_PUBLIC_MEDIA_LIMIT = 20971520;
const SPLIT_PUBLIC_AV_LIMIT = 104857600;

final class SplitRuntimeException extends RuntimeException
{
}

function splitRuntimeRoot(): string
{
    static $root = null;
    if ($root !== null) {
        return $root;
    }
    $configured = getenv('CMS_INSTANCE_ROOT');
    $candidate = is_string($configured) && $configured !== '' ? $configured : ROOT;
    $resolved = realpath($candidate);
    if ($resolved === false || !is_dir($resolved) || is_link($candidate)) {
        throw new SplitRuntimeException('Das Instanzverzeichnis ist nicht verfügbar.');
    }
    $root = $resolved;
    return $root;
}

/**
 * PDO SQLite authorizes ATTACH during SQL preparation under open_basedir.
 * Only fixed instance databases are eligible; a quoted literal preserves that check.
 */
function splitAttachStateDatabase(PDO $database, string $alias): void
{
    $filename = match ($alias) {
        'content_db' => 'content.sqlite',
        'editorial_workflow' => 'editorial-workflow.sqlite',
        'content_trash_db' => 'content-trash.sqlite',
        default => throw new InvalidArgumentException('Unbekannte Datenbankverbindung.'),
    };
    $state = splitRuntimeRoot() . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'state';
    $path = $state . DIRECTORY_SEPARATOR . $filename;
    $canonicalState = realpath($state);
    $canonicalPath = realpath($path);
    if ($canonicalState === false || is_link($state) || $canonicalPath === false
        || is_link($path) || !is_file($canonicalPath) || dirname($canonicalPath) !== $canonicalState) {
        throw new SplitRuntimeException('Die benötigte Instanzdatenbank ist nicht verfügbar.');
    }
    $quoted = $database->quote($canonicalPath, PDO::PARAM_STR);
    if ($quoted === false) {
        throw new SplitRuntimeException('Die Instanzdatenbank konnte nicht verbunden werden.');
    }
    $database->exec('ATTACH DATABASE ' . $quoted . ' AS ' . $alias);
}

function splitSiteConfig(): array
{
    static $config = null;
    if ($config !== null) {
        return $config;
    }
    $path = splitRuntimeRoot() . DIRECTORY_SEPARATOR . 'content-data' . DIRECTORY_SEPARATOR
        . 'site-config' . DIRECTORY_SEPARATOR . 'site.json';
    if (is_link($path) || !is_file($path) || !is_readable($path)) {
        throw new SplitRuntimeException('Die Website-Konfiguration fehlt.');
    }
    $contents = file_get_contents($path, false, null, 0, 8193);
    if ($contents === false || strlen($contents) > 8192) {
        throw new SplitRuntimeException('Die Website-Konfiguration ist nicht lesbar oder zu groß.');
    }
    $decoded = json_decode($contents, true, 8, JSON_THROW_ON_ERROR);
    if (!is_array($decoded)) {
        throw new SplitRuntimeException('Die Website-Konfiguration enthält ungültige Werte.');
    }
    $mediaCatalogFormat = $decoded['media_catalog_format'] ?? 'hybrid-cms-media-catalog';
    $reviewRequired = array_key_exists('require_review_before_publish', $decoded)
        ? $decoded['require_review_before_publish'] : false;
    $separateReviewer = array_key_exists('require_separate_reviewer', $decoded)
        ? $decoded['require_separate_reviewer'] : false;
    $requiredFields = array_key_exists('require_complete_fields_before_publish', $decoded)
        ? $decoded['require_complete_fields_before_publish'] : false;
    $themeApproval = $decoded['require_theme_approval'] ?? false;
    $chronologyStart = $decoded['chronology_default_from'] ?? null;
    if (($decoded['schema_version'] ?? null) !== 1
        || !is_string($decoded['site_id'] ?? null)
        || preg_match('/\A[a-z0-9][a-z0-9._-]{0,62}\z/D', $decoded['site_id']) !== 1
        || !is_string($decoded['site_key'] ?? null)
        || preg_match('/\A[a-z0-9][a-z0-9-]{0,62}\z/D', $decoded['site_key']) !== 1
        || !is_string($decoded['site_name'] ?? null)
        || trim($decoded['site_name']) === ''
        || strlen($decoded['site_name']) > 120
        || !mb_check_encoding($decoded['site_name'], 'UTF-8')
        || !is_string($decoded['language'] ?? null)
        || preg_match('/\A[a-z]{2}(?:-[A-Z]{2})?\z/D', $decoded['language']) !== 1
        || !is_string($mediaCatalogFormat)
        || preg_match('/\A[a-z0-9][a-z0-9.-]{0,80}\z/D', $mediaCatalogFormat) !== 1
        || !is_bool($reviewRequired) || !is_bool($separateReviewer) || !is_bool($themeApproval) || !is_bool($requiredFields)
        || ($chronologyStart !== null && (!is_int($chronologyStart) || $chronologyStart < 1 || $chronologyStart > 9999))
        || ($separateReviewer && !$reviewRequired)) {
        throw new SplitRuntimeException('Die Website-Konfiguration enthält ungültige Werte.');
    }
    $decoded['media_catalog_format'] = $mediaCatalogFormat;
    $decoded['require_review_before_publish'] = $reviewRequired;
    $decoded['require_separate_reviewer'] = $separateReviewer;
    $decoded['require_complete_fields_before_publish'] = $requiredFields;
    $decoded['require_theme_approval'] = $themeApproval;
    $config = $decoded;
    return $config;
}

/** Legacy IDs derive from the immutable, validated site key; historic IDs remain stable. */
function splitLegacyNamespace(): string
{
    return splitSiteConfig()['site_key'] . '-native';
}

function splitDatabase(string $filename, int $schemaVersion): PDO
{
    static $connections = [];
    if (!in_array($filename, ['cms.sqlite', 'content.sqlite'], true)) {
        throw new LogicException('Unbekannte Split-Datenbank.');
    }
    if (isset($connections[$filename])) {
        return $connections[$filename];
    }
    $statePath = splitRuntimeRoot() . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'state';
    $stateDirectory = realpath($statePath);
    if ($stateDirectory === false || !is_dir($stateDirectory) || is_link($statePath)) {
        throw new SplitRuntimeException('Das private Laufzeitverzeichnis ist nicht verfügbar.');
    }
    $path = $stateDirectory . DIRECTORY_SEPARATOR . $filename;
    if (is_link($path) || !is_file($path)) {
        throw new SplitRuntimeException('Eine erforderliche Datenbank fehlt.');
    }
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        throw new SplitRuntimeException('PDO SQLite ist nicht verfügbar.');
    }
    $database = new PDO('sqlite:' . $path, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $database->exec('PRAGMA foreign_keys = ON');
    $database->exec('PRAGMA busy_timeout = 5000');
    if ((int) $database->query('PRAGMA user_version')->fetchColumn() !== $schemaVersion) {
        throw new SplitRuntimeException('Die Datenbankversion stimmt nicht mit dem Laufzeitschema überein.');
    }
    $connections[$filename] = $database;
    return $database;
}

function splitCmsDatabase(): PDO
{
    return splitDatabase('cms.sqlite', 1);
}

function splitAssertAdminActor(PDO $cms, string $siteId, string $actorId): void
{
    $actor = $cms->prepare(
        "SELECT 1 FROM cms_users u JOIN cms_user_roles r ON r.site_id = u.site_id AND r.user_id = u.user_id "
        . "WHERE u.site_id = :site AND u.user_id = :actor AND u.status = 'active' AND r.role_key = 'admin'"
    );
    $actor->execute(['site' => $siteId, 'actor' => $actorId]);
    if ($actor->fetchColumn() === false) {
        throw new InvalidArgumentException('Nur aktive Admins dürfen diese Änderung vornehmen.');
    }
}

function splitAssertContentActor(PDO $cms, string $siteId, string $actorId): void
{
    $actor = $cms->prepare(
        "SELECT 1 FROM cms_users u JOIN cms_user_roles r ON r.site_id = u.site_id AND r.user_id = u.user_id "
        . "WHERE u.site_id = :site AND u.user_id = :actor AND u.status = 'active' "
        . "AND r.role_key IN ('admin', 'editor') LIMIT 1"
    );
    $actor->execute(['site' => $siteId, 'actor' => $actorId]);
    if ($actor->fetchColumn() === false) {
        throw new InvalidArgumentException('Nur aktive Redaktionskonten dürfen Inhalte ändern.');
    }
}

function splitContentDatabase(): PDO
{
    return splitDatabase('content.sqlite', 5);
}

function splitText(array $input, string $key, int $max): string
{
    $value = $input[$key] ?? '';
    if (!is_string($value) || strlen($value) > $max || !mb_check_encoding($value, 'UTF-8')) {
        throw new InvalidArgumentException('Ungültige Eingabe: ' . $key);
    }
    return trim($value);
}

function splitSiteInstance(): array
{
    $config = splitSiteConfig();
    $query = splitCmsDatabase()->prepare(
        'SELECT site_id, site_key, site_name, core_schema_version, data_schema_version '
        . 'FROM cms_instance WHERE site_id = :site_id'
    );
    $query->execute(['site_id' => $config['site_id']]);
    $instance = $query->fetch();
    if (!is_array($instance)
        || $instance['site_key'] !== $config['site_key']
        || $instance['site_name'] !== $config['site_name']
        || (int) $instance['core_schema_version'] !== 1
        || (int) $instance['data_schema_version'] !== 5) {
        throw new SplitRuntimeException('Die CMS-Instanz ist noch nicht eingerichtet oder stimmt nicht überein.');
    }
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'split-website-elements.php';
    $config['site_name'] = splitWebsiteDisplayName($config['site_name']);
    return $config;
}

function splitPublishedPages(
    ?string $slug = null,
    ?int $limit = null,
    int $offset = 0,
    ?string $search = null,
    ?string $type = null,
    string $sort = 'published_desc',
    ?string $language = null,
    ?callable $queryObserver = null,
    ?array $contentIds = null,
    bool $includeUnlisted = false
): array {
    if (($includeUnlisted && $slug === null) || ($limit !== null && ($limit < 1 || $limit > 101)) || $offset < 0
        || ($limit === null && $offset !== 0)
        || ($search !== null && (strlen($search) > 128 || !mb_check_encoding($search, 'UTF-8')))
        || ($type !== null && preg_match('/\A[a-z][a-z0-9_-]{0,63}\z/D', $type) !== 1)
        || !in_array($sort, ['published_desc', 'published_asc', 'title_asc', 'title_desc'], true)
        || ($language !== null && preg_match('/\A[a-z]{2}(?:-[A-Z]{2})?\z/D', $language) !== 1)) {
        throw new InvalidArgumentException('Ungültige Seitennavigation.');
    }
    if ($contentIds !== null) {
        if (!array_is_list($contentIds) || count($contentIds) > 48 || $contentIds === []) {
            throw new InvalidArgumentException('Ungültige Inhaltsauswahl.');
        }
        foreach ($contentIds as $id) {
            if (!is_string($id) || preg_match('/\A[a-f0-9]{32}\z/D', $id) !== 1) {
                throw new InvalidArgumentException('Ungültige Inhaltskennung.');
            }
        }
        $contentIds = array_values(array_unique($contentIds));
    }
    $siteId = splitSiteConfig()['site_id'];
    $now = gmdate('Y-m-d\TH:i:s\Z');
    $sql = <<<'SQL'
SELECT v.content_id, v.version_id, v.version_no, v.role_key, v.title, v.slug, v.summary, v.language,
       v.body_format, v.body_json, v.metadata_json, p.published_at, p.route
FROM content_publications p
JOIN content_versions v
  ON v.site_id = p.site_id AND v.version_id = p.version_id AND v.content_id = p.content_id
JOIN content_items i
  ON i.site_id = p.site_id AND i.content_id = p.content_id AND i.deleted_at IS NULL
WHERE p.site_id = :site_outer
  AND v.lifecycle = 'published'
  AND COALESCE(p.published_at, p.scheduled_at) <= :now_outer
  AND (p.expires_at IS NULL OR p.expires_at > :now_expiry)
  AND p.version_id = (
      SELECT p2.version_id
      FROM content_publications p2
      JOIN content_versions v2
        ON v2.site_id = p2.site_id AND v2.version_id = p2.version_id AND v2.content_id = p2.content_id
      WHERE p2.site_id = :site_inner
        AND p2.content_id = p.content_id
        AND v2.lifecycle = 'published'
        AND COALESCE(p2.published_at, p2.scheduled_at) <= :now_inner
        AND (p2.expires_at IS NULL OR p2.expires_at > :now_inner_expiry)
      ORDER BY COALESCE(p2.published_at, p2.scheduled_at) DESC, v2.version_no DESC
      LIMIT 1
  )
SQL;
    $database = splitContentDatabase();
    // Older fixture and legacy schemas may lack the revision timestamp.
    static $revisionTimeColumns = null;
    $revisionTimeColumns ??= new WeakMap();
    if (!isset($revisionTimeColumns[$database])) {
        $revisionTimeColumns[$database] = $database->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite'
            || in_array('created_at', array_column($database->query('PRAGMA table_info(content_versions)')
                ->fetchAll(PDO::FETCH_ASSOC), 'name'), true);
    }
    $modified = $revisionTimeColumns[$database] ? 'COALESCE(v.created_at, p.published_at, p.scheduled_at)'
        : 'COALESCE(p.published_at, p.scheduled_at)';
    $sql = str_replace('p.published_at, p.route', 'p.published_at, p.route, ' . $modified . ' AS modified_at', $sql);
    $parameters = [
        'site_outer' => $siteId,
        'now_outer' => $now,
        'now_expiry' => $now,
        'site_inner' => $siteId,
        'now_inner' => $now,
        'now_inner_expiry' => $now,
    ];
    // Restrict only after selecting the current publication: never expose an older listed revision.
    if (!$includeUnlisted) {
        $sql .= " AND COALESCE(json_type(v.metadata_json, '$.public_unlisted'), '') <> 'true'";
    }
    if ($contentIds !== null) {
        $selection = [];
        foreach ($contentIds as $index => $id) {
            $key = 'selected_content_' . $index;
            $selection[] = ':' . $key;
            $parameters[$key] = $id;
        }
        $sql .= ' AND v.content_id IN (' . implode(', ', $selection) . ')';
    }
    if ($slug !== null) {
        $sql .= ' AND v.slug = :slug';
        $parameters['slug'] = $slug;
    }
    if ($search !== null && trim($search) !== '') {
        $term = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], trim($search)) . '%';
        $sql .= " AND (v.title LIKE :search_title ESCAPE '!' OR v.slug LIKE :search_slug ESCAPE '!' "
            . "OR v.summary LIKE :search_summary ESCAPE '!')";
        $parameters['search_title'] = $term;
        $parameters['search_slug'] = $term;
        $parameters['search_summary'] = $term;
    }
    if ($type !== null) {
        $sql .= ' AND v.role_key = :type';
        $parameters['type'] = $type;
    }
    if ($language !== null) {
        $sql .= ' AND v.language = :language';
        $parameters['language'] = $language;
    }
    $sql .= match ($sort) {
        'published_desc' => ' ORDER BY COALESCE(p.published_at, p.scheduled_at) DESC, v.title COLLATE NOCASE ASC, v.content_id ASC',
        'published_asc' => ' ORDER BY COALESCE(p.published_at, p.scheduled_at) ASC, v.title COLLATE NOCASE ASC, v.content_id ASC',
        'title_asc' => ' ORDER BY v.title COLLATE NOCASE ASC, v.content_id ASC',
        'title_desc' => ' ORDER BY v.title COLLATE NOCASE DESC, v.content_id ASC',
    };
    if ($limit !== null) {
        $sql .= ' LIMIT :limit OFFSET :offset';
        $parameters['limit'] = $limit;
        $parameters['offset'] = $offset;
    }
    $database = splitContentDatabase();
    $queryStartedAt = $queryObserver === null ? null : hrtime(true);
    try {
        $query = $database->prepare($sql);
        foreach ($parameters as $key => $value) {
            $query->bindValue(':' . $key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $query->execute();
        $pages = $query->fetchAll();
    } finally {
        if ($queryObserver !== null && $queryStartedAt !== null) {
            $queryObserver((hrtime(true) - $queryStartedAt) / 1000000);
        }
    }
    $fieldQuery = splitPublicFieldQuery($database);
    // Keep SQL prepared only for this projection. Each execution still observes
    // current asset rights, original file restrictions and independent review.
    $imageQuery = $pages === [] ? null : splitPublicMediaUsageQuery($database);
    $attachmentQuery = $pages === [] ? null : splitPublicMediaUsageQuery($database, true);
    $childLookup = null;
    foreach ($pages as &$page) {
        $page['public_media'] = splitReadPublicMediaUsages($imageQuery, $siteId, $page['version_id']);
        $page['public_attachments'] = splitReadPublicMediaUsages($attachmentQuery, $siteId, $page['version_id']);
        $page['public_fields'] = splitPublicFields($fieldQuery, $siteId, $page['version_id'], $page['role_key']);
        $metadata = json_decode($page['metadata_json'], false, 64, JSON_THROW_ON_ERROR);
        if (!$metadata instanceof stdClass || (isset($metadata->chronology_event_date)
            && !is_string($metadata->chronology_event_date))) {
            throw new SplitRuntimeException('Die veröffentlichten Inhaltsmetadaten sind ungültig.');
        }
        $page['public_unlisted'] = ($metadata->public_unlisted ?? false) === true;
        $page['event_date'] = $metadata->chronology_event_date ?? '';
        $page['chronology_details'] = [];
        if ($page['role_key'] === 'chronology' && ($metadata->native_chronology ?? null) instanceof stdClass) {
            $native = $metadata->native_chronology;
            foreach (['kind', 'verification'] as $key) {
                if (is_string($native->$key ?? null)) {
                    $page['chronology_details'][$key] = $native->$key;
                }
            }
            $body = json_decode($page['body_json'], true, 64, JSON_THROW_ON_ERROR);
            foreach (['place' => 'Ort', 'source' => 'Quelle'] as $key => $label) {
                if ($page['body_format'] === 'structured' && is_string($body)
                    && is_string($native->$key ?? null) && trim($native->$key) !== ''
                    && str_contains($body, '**' . $label . ':** ' . $native->$key)) {
                    $page['chronology_details'][$key] = $native->$key;
                }
            }
        }
        $page['topic_ids'] = splitContentTopicIds($database, $siteId, $page['content_id'], $page['metadata_json']);
        $page['page_layout'] = splitContentLayoutPublic($page['metadata_json']);
        if (property_exists($metadata, SPLIT_CHILD_ARTICLE_KEY) && splitChildArticleEligible($page['role_key'])) {
            $childLookup ??= splitChildArticlePublicLookup($database, $siteId, $now);
            $child = splitChildArticleProjection($database, $siteId, $page['content_id'], $page['role_key'], $page['language'],
                $page['metadata_json'], $page['page_layout'], $page['topic_ids'], $childLookup);
            $page['page_layout'] = $child['layout'];
            $page['topic_ids'] = $child['topics'];
            if ($child['parent'] !== null) {
                $page['parent_article'] = $child['parent'];
                if (is_string($child['modified_at']) && (!is_string($page['modified_at']) || strcmp($child['modified_at'],$page['modified_at'])>0)) {
                    $page['modified_at'] = $child['modified_at'];
                }
            }
        }
        unset($page['metadata_json']);
    }
    unset($page);
    $evidenceQuery = splitPublicEvidenceQuery($database);
    foreach ($pages as &$page) {
        $page['public_evidence'] = splitPublicEvidence($evidenceQuery, $siteId, $page['content_id'], $now);
    }
    unset($page);
    return $pages;
}

function splitPublishedTranslationLinks(PDO $database, string $siteId, array $page, array $publishedPages): array
{
    $query = $database->prepare(
        "SELECT from_content_id, to_content_id FROM content_relations WHERE site_id = :site "
        . "AND relation_type = 'translation-public' "
        . 'AND (from_content_id = :source OR to_content_id = :target)'
    );
    $query->execute(['site' => $siteId, 'source' => $page['content_id'], 'target' => $page['content_id']]);
    $related = [];
    foreach ($query->fetchAll() as $relation) {
        $id = $relation['from_content_id'] === $page['content_id']
            ? $relation['to_content_id'] : $relation['from_content_id'];
        $related[$id] = true;
    }
    $byLanguage = [];
    foreach ($publishedPages as $candidate) {
        $language = $candidate['language'];
        if (!isset($related[$candidate['content_id']]) || $candidate['role_key'] !== $page['role_key']
            || !is_string($language) || preg_match('/\A[a-z]{2}(?:-[A-Z]{2})?\z/D', $language) !== 1
            || $language === $page['language']) {
            continue;
        }
        $byLanguage[$language][] = $candidate;
    }
    $links = [];
    foreach ($byLanguage as $language => $candidates) {
        if (count($candidates) !== 1) {
            error_log('Mehrdeutige öffentliche Übersetzungsbeziehung: ' . $page['content_id'] . ' / ' . $language);
            continue;
        }
        $links[] = $candidates[0];
    }
    usort($links, static fn(array $a, array $b): int => strcmp($a['language'], $b['language']));
    return $links;
}

function splitPublicEvidenceQuery(PDO $database): PDOStatement
{
    return $database->prepare(
        'SELECT e.source_content_id, e.block_id, e.relation_type, e.locator, '
        . 'v.title AS source_title, v.slug AS source_slug FROM evidence_links e '
        . 'JOIN content_items i ON i.site_id = e.site_id AND i.content_id = e.source_content_id '
        . 'AND i.deleted_at IS NULL '
        . 'JOIN content_versions v ON v.site_id = e.site_id AND v.content_id = e.source_content_id '
        . 'AND v.version_id = (SELECT p2.version_id FROM content_publications p2 '
        . 'JOIN content_versions v2 ON v2.site_id = p2.site_id AND v2.version_id = p2.version_id '
        . 'AND v2.content_id = p2.content_id WHERE p2.site_id = e.site_id '
        . 'AND p2.content_id = e.source_content_id AND v2.lifecycle = :published '
        . 'AND COALESCE(p2.published_at, p2.scheduled_at) <= :now '
        . 'AND (p2.expires_at IS NULL OR p2.expires_at > :expiry) '
        . 'ORDER BY COALESCE(p2.published_at, p2.scheduled_at) DESC, v2.version_no DESC LIMIT 1) '
        . "AND COALESCE(json_type(v.metadata_json, '$.public_unlisted'), '') <> 'true' "
        . 'WHERE e.site_id = :site_id AND e.content_id = :content_id AND e.review_status = :review_status '
        . 'ORDER BY e.block_id, e.evidence_id'
    );
}

function splitPublicEvidence(PDOStatement $query, string $siteId, string $contentId, string $now): array
{
    $query->execute([
        'site_id' => $siteId,
        'content_id' => $contentId,
        'review_status' => 'verified',
        'published' => 'published',
        'now' => $now,
        'expiry' => $now,
    ]);
    return $query->fetchAll();
}

function splitRenderPublicEvidence(array $evidenceLinks): string
{
    if ($evidenceLinks === []) {
        return '';
    }
    $html = '<section><h2>Quellen</h2><ul>';
    foreach ($evidenceLinks as $evidence) {
        $html .= '<li><a href="index.php?seite=' . rawurlencode($evidence['source_slug']) . '">'
            . h($evidence['source_title']) . '</a> · ' . h($evidence['relation_type']);
        if ($evidence['locator'] !== null && $evidence['locator'] !== '') {
            $html .= ' · ' . h($evidence['locator']);
        }
        $html .= '</li>';
    }
    return $html . '</ul></section>';
}

function splitPublicFieldQuery(PDO $database): PDOStatement
{
    return $database->prepare(
        'SELECT d.field_key, d.label, d.value_type, f.value_json FROM content_field_values f '
        . 'JOIN content_field_definitions d ON d.site_id = f.site_id AND d.field_key = f.field_key '
        . 'AND d.role_key = :role_key '
        . 'WHERE f.site_id = :site_id AND f.version_id = :version_id AND f.value_status = :value_status '
        . 'AND d.public_visible = 1 AND d.sensitive = 0 ORDER BY d.field_key'
    );
}

function splitPublicFields(PDOStatement $query, string $siteId, string $versionId, string $roleKey): array
{
    $query->execute(['site_id' => $siteId, 'version_id' => $versionId,
        'role_key' => $roleKey, 'value_status' => 'provided']);
    return array_map(static function (array $field): array {
        $field['value'] = json_decode($field['value_json'], true, 32, JSON_THROW_ON_ERROR);
        unset($field['value_json']);
        return $field;
    }, $query->fetchAll());
}

/** Renderable, complete HTTP(S) address only. This never fetches a resource,
 * and no credentials, control characters, backslashes or relative URLs become links. */
function splitPublicFieldHttpUrl(mixed $value): ?string
{
    if (!is_string($value) || $value === '' || strlen($value) > 20000 || !mb_check_encoding($value, 'UTF-8')
        || preg_match('~[\x00-\x20\x7f\\\\]~', $value) === 1 || filter_var($value, FILTER_VALIDATE_URL) === false) {
        return null;
    }
    $parts = parse_url($value);
    if (!is_array($parts) || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
        || !is_string($parts['host'] ?? null) || $parts['host'] === '' || isset($parts['user']) || isset($parts['pass'])) {
        return null;
    }
    return $value;
}

function splitRenderPublicFields(array $fields): string
{
    if ($fields === []) {
        return '';
    }
    $html = '<dl>';
    foreach ($fields as $field) {
        $value = $field['value'];
        if (is_bool($value)) {
            $text = $value ? 'Ja' : 'Nein';
        } elseif (is_scalar($value)) {
            $text = (string) $value;
        } else {
            $text = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }
        $url = ($field['value_type'] ?? null) === 'url' ? splitPublicFieldHttpUrl($value) : null;
        $display = $url === null ? h($text) : '<a class="public-field-url" href="' . h($url)
            . '" rel="noopener noreferrer" aria-label="' . h($field['label'] . ': ' . $url) . '">' . h($text) . '</a>';
        $html .= '<dt>' . h($field['label']) . '</dt><dd>' . $display . '</dd>';
    }
    return $html . '</dl>';
}

function splitPlainBody(string $bodyJson, int $maxLength = 20000): string
{
    try {
        $body = json_decode($bodyJson, true, 64, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        return mb_substr($bodyJson, 0, $maxLength, 'UTF-8');
    }
    if (is_string($body)) {
        return mb_substr($body, 0, $maxLength, 'UTF-8');
    }
    $parts = [];
    $collect = static function (mixed $value, string $key = '') use (&$collect, &$parts): void {
        if (is_string($value) && in_array($key, ['', 'text', 'paragraph', 'content', 'summary', 'caption'], true)) {
            $text = trim($value);
            if ($text !== '') {
                $parts[] = $text;
            }
            return;
        }
        if (is_array($value)) {
            foreach ($value as $childKey => $child) {
                $collect($child, is_string($childKey) ? $childKey : '');
            }
        }
    };
    $collect($body);
    return mb_substr(implode("\n\n", $parts), 0, $maxLength, 'UTF-8');
}

function splitEditableBody(string $bodyJson): string
{
    try {
        $body = json_decode($bodyJson, true, 64, JSON_THROW_ON_ERROR);
    } catch (JsonException $error) {
        throw new InvalidArgumentException('Der gespeicherte Text kann nicht sicher bearbeitet werden.', 0, $error);
    }
    if (!is_string($body) || strlen($body) > 200000 || !mb_check_encoding($body, 'UTF-8')) {
        throw new InvalidArgumentException('Dieser Inhalt benötigt einen geeigneten Editor und kann hier nicht sicher bearbeitet werden.');
    }
    return $body;
}

function splitRenderBody(string $bodyJson, string $format = 'plain', array $inlineMedia = []): string
{
    $text = splitPlainBody($bodyJson, 200000);
    if ($text === '') {
        return '';
    }
    if ($format === 'structured') {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'split-format.php';
        return splitRenderStructuredBody($text, $inlineMedia);
    }
    $paragraphs = preg_split('/\R{2,}/u', $text) ?: [$text];
    $html = '';
    foreach ($paragraphs as $paragraph) {
        $paragraph = trim($paragraph);
        if ($paragraph !== '') {
            $html .= '<p>' . nl2br(h($paragraph), false) . '</p>';
        }
    }
    return $html;
}

function splitSecurityHeaders(bool $admin = false): void
{
    header("Content-Security-Policy: default-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'; object-src 'none'");
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Cache-Control: no-store');
    if ($admin) {
        header('X-Robots-Tag: noindex, nofollow');
    }
    header('Content-Type: text/html; charset=UTF-8');
}

function splitPublicMediaAiIllustration(array $media): bool
{
    return is_string($media['creator'] ?? null)
        && preg_match('/\bKI[-\s]+gestützt(?:e[nr]?)?\s+(?:Sagen)?Illustration\b/iu', $media['creator']) === 1;
}

function splitRenderPublicMedia(array $media, ?string $url = null, bool $decorative = false, bool $compactCredit = false, bool $hoverCredit = false, bool $readingImage = false, ?string $previewHref = null, bool $coverIllustration = false, ?string $inlineCaption = null): string
{
    $url ??= 'media.php?id=' . rawurlencode($media['media_id']) . '&file=' . rawurlencode($media['file_id']);
    $alt = $decorative ? '' : (is_string($media['alt_text']) && $media['alt_text'] !== ''
        ? $media['alt_text'] : (is_string($media['title']) ? $media['title'] : ''));
    $photoClass = '';
    if (str_starts_with((string) ($media['storage_key'] ?? ''), 'uploads/')) {
        try {
            $photoClass = splitPublicPhotoDisplay(splitMediaReview(splitSiteInstance()['site_id'], $media['media_id']));
        } catch (Throwable) {
            // Presentation may fail independently; the existing rights gate remains authoritative.
        }
    }
    if ($coverIllustration || $previewHref !== null) {
        $photoClass = trim($photoClass . ' atlas-cover-motif');
    }
    $imageUrl = $url;
    // Preview only: full-size image and rights-checked source remain available via the original link.
    if (str_starts_with($url, 'media.php?id=') && ($compactCredit || $readingImage || $previewHref !== null)) {
        $imageUrl .= '&thumb=' . ($readingImage ? '1280' : '640');
    }
    $image = '<img src="' . h($imageUrl) . '" alt="' . h($alt) . '" loading="lazy" decoding="async"'
        . ($photoClass === '' ? '' : ' class="' . h($photoClass) . '"') . '>';
    // Existing bounded previews gain a mobile-specific rendition, retaining the exact desktop fallback.
    // Media queries instead of width descriptors avoid false intrinsic widths for tiny/portrait originals.
    // Preview/administrative URLs are not changed and every source uses the same public rights gate.
    if (preg_match('~\Amedia\.php\?id=[a-f0-9]{32}&file=[a-f0-9]{64}\z~D', $url) === 1
        && ($compactCredit || $readingImage || $previewHref !== null)) {
        $small = $readingImage ? '640' : '320';
        $image = '<picture class="responsive-public-image"><source media="(max-width: 480px) and (max-resolution: 1.5dppx)" srcset="'
            . h($url . '&thumb=' . $small) . '">' . $image . '</picture>';
    }
    $readingImage = $readingImage && !$decorative;
    if (!$readingImage && $previewHref !== null) {
        $image = '<a class="atlas-preview-image-link" href="' . h($previewHref)
            . '" aria-label="' . h($alt !== '' ? $alt . ' – zum Beitrag' : 'Zum Beitrag') . '">' . $image . '</a>';
    }
    $html = $readingImage
        ? '<figure class="atlas-reading-image"><a class="atlas-image-zoom" href="' . h($url)
            . '" aria-label="Bild größer anzeigen: ' . h($alt) . '">' . $image . '</a>'
        : '<figure>' . $image;
    // The full title, origin, licence and source stay on the linked media detail page.
    $creator = is_string($media['creator'] ?? null) ? trim($media['creator']) : '';
    $aiIllustration = splitPublicMediaAiIllustration($media);
    $unknown = $creator === '' || preg_match('/\A(?:unbekannt|(?:urheber|fotograf(?:\/in)?|verfasser)\s*(?:\/in)?\s*(?:nicht\s+(?:angegeben|ausgewiesen|bekannt)|unbekannt))/iu', $creator) === 1;
    if (!$unknown) {
        $creator = trim(explode(';', $creator, 2)[0]);
        if ($aiIllustration) {
            $creator = preg_replace('/\s*\(\s*KI[-\s]+gestützt.*\z/isu', '', $creator) ?? $creator;
        }
        // Abbreviate editorial role prefixes/suffixes only in the public credit, never in the stored record.
        $creator = trim(preg_replace('/\ARedaktion\s+|\s*[-–]\s*Redaktion\z/iu', '', $creator) ?? $creator);
        $creator = preg_replace('~\s*/\s*Wikimedia Commons\z~iu', '', $creator) ?? $creator;
    }
    $sourceHref = 'bilderbibliothek.php?id=' . rawurlencode($media['media_id'])
        . '&file=' . rawurlencode($media['file_id']);
    $caption = '';
    if ($readingImage && $inlineCaption !== null) {
        $caption = trim($inlineCaption);
        if ($caption === '') {
            foreach ([$media['title'] ?? '', $alt] as $candidate) {
                if (is_string($candidate) && trim($candidate) !== '' && mb_strlen(trim($candidate), 'UTF-8') <= 140
                    && preg_match('/(?:\.(?:jpe?g|png|gif|webp)\z|\A(?:IMG|DSC|PXL|DSCF)[_ -]?\d+\z|\A[a-f0-9]{24,}\z)/iu', trim($candidate)) !== 1) {
                    $caption = trim($candidate);
                    break;
                }
            }
        }
    }
    $captionContext = '';
    if ($caption !== '' && preg_match('/\A(.+?\.?)\s+((?:Quelle|Foto|Urheber|Fotograf(?:\/in)?)\s*:.*)\z/isu', $caption, $parts) === 1
        && trim($parts[1]) !== '') {
        $caption = trim($parts[1]);
        $captionContext = trim($parts[2]);
    }
    $html .= '<figcaption class="atlas-image-credit">'
        . ($caption !== '' ? '<span class="atlas-image-description">' . h($caption) . '</span>' : '')
        . '<span class="atlas-credit-author" title="' . h('Urheber: ' . ($unknown ? 'unbekannt' : $creator)) . '">'
        . h('© ' . ($unknown ? 'unbekannt' : $creator))
        . ($aiIllustration ? ' <span class="atlas-ai-symbol" role="img" aria-label="KI-gestützte Illustration" title="KI-gestützte Illustration">✦</span>' : '')
        . '</span><a href="' . h($sourceHref) . '" aria-label="Bildquelle, Lizenz und weitere Angaben"><span class="atlas-credit-divider" aria-hidden="true">·</span> Quelle →</a>'
        . ($captionContext !== '' ? '<details class="atlas-caption-context"><summary>Quellenhinweis</summary><span>'
            . h($captionContext) . '</span></details>' : '') . '</figcaption>';

    return $html . '</figure>';
}

function splitInlineLegacyMedia(
    PDO $database,
    string $siteId,
    string $bodyJson,
    string $format,
    array $approvedMedia,
    ?array $previewUrls = null
): array {
    if ($format !== 'structured' || $approvedMedia === []) {
        return [];
    }
    $text = splitPlainBody($bodyJson, 200000);
    if (!str_contains($text, 'media:') && !str_contains($text, 'assets/') && !str_contains($text, ':::block')) {
        return [];
    }
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'split-format.php';
    $referenced = [];
    $nativeReferenced = [];
    $localPaths = [];
    foreach (splitDocumentBlocks($text, false) as $block) {
        if (($block['kind']??'')==='functional-block' && ($block['name']??'')==='gallery') {
            foreach($block['fields']['ids'] as $id)$nativeReferenced[$id]=true;
        } elseif ($block['kind'] === 'media-image' && is_string($block['media_id'])) {
            $nativeReferenced[$block['media_id']] = true;
        } elseif ($block['kind'] === 'media-image') {
            $referenced[(string) $block['media_id']] = true;
        } elseif ($block['kind'] === 'image'
            && preg_match('~\Aassets/images/[a-zA-Z0-9][a-zA-Z0-9._-]{0,199}\z~D', $block['src']) === 1) {
            $localPaths[$block['src']] = true;
        }
    }
    if ($referenced === [] && $nativeReferenced === [] && $localPaths === []) {
        return [];
    }
    $available = [];
    foreach ($approvedMedia as $media) {
        $id = $media['media_id'];
        if ($previewUrls !== null && !isset($previewUrls[$id])) {
            continue;
        }
        $media['inline_url'] = $previewUrls === null
            ? 'media.php?id=' . rawurlencode($id) . '&file=' . rawurlencode($media['file_id'])
            : $previewUrls[$id];
        $available[$id] = $media;
    }
    $result = [];
    // The available list is the current revision's attached, rights-cleared public projection.
    // Native IDs are never used to query or reveal an unrelated asset.
    foreach (array_keys($nativeReferenced) as $id) {
        if (isset($available[$id])) {
            $result[$id] = $available[$id];
        }
    }
    foreach (array_chunk(array_keys($referenced), 250) as $ids) {
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $query = $database->prepare(
            "SELECT legacy_id, media_id FROM media_asset_sources WHERE site_id = ? "
            . "AND source_system = ? AND legacy_id IN ($placeholders)"
        );
        $query->execute([$siteId, splitLegacyNamespace(), ...$ids]);
        while ($source = $query->fetch(PDO::FETCH_ASSOC)) {
            if (isset($available[$source['media_id']])) {
                $result[$source['legacy_id']] = $available[$source['media_id']];
            }
        }
    }
    if ($localPaths !== []) {
        $site = splitSiteConfig();
        $catalog = splitMediaCatalog(splitRuntimeRoot(), $site['site_key'], $site['media_catalog_format']);
        $matches = [];
        foreach ($catalog as $asset) {
            $path = $asset['legacy_record']['legacyArchiveFile'] ?? null;
            if (is_string($path) && isset($localPaths[$path])) {
                $matches[$path][] = $asset;
            }
        }
        foreach ($matches as $path => $assets) {
            if (count($assets) === 1 && !$assets[0]['deleted'] && isset($available[$assets[0]['asset_key']])) {
                $result['local:' . $path] = $available[$assets[0]['asset_key']];
            }
        }
    }
    return $result;
}

function splitInlineGalleryItems(string $bodyJson, string $format, array $inlineMedia): array
{
    if ($format !== 'structured' || $inlineMedia === []) {
        return [];
    }
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'split-format.php';
    $items = [];
    foreach (splitDocumentBlocks(splitPlainBody($bodyJson, 200000), false) as $block) {
        if (($block['kind']??'')==='functional-block' && ($block['name']??'')==='gallery') {
            foreach($block['fields']['ids'] as $id)if(isset($inlineMedia[$id]))$items[]=$inlineMedia[$id];
            continue;
        }
        if ($block['kind'] === 'media-image' && !$block['decorative']) {
            $media = $inlineMedia[(string) $block['media_id']] ?? null;
        } elseif ($block['kind'] === 'image' && $block['purpose'] !== 'decorative') {
            $media = $inlineMedia['local:' . $block['src']] ?? null;
        } else {
            continue;
        }
        if (is_array($media)) {
            $items[] = splitNativeMediaAlt($media, $block);
        }
    }
    return $items;
}

function splitPublicAssetHref(string $name): string
{
    if (preg_match('/\A[a-z0-9][a-z0-9._-]{0,100}\z/D', $name) !== 1) {
        throw new InvalidArgumentException('Ungültiger öffentlicher Assetname.');
    }
    $script = $_SERVER['SCRIPT_FILENAME'] ?? '';
    $directory = is_string($script) && $script !== '' ? dirname($script) : dirname(__DIR__, 2) . '/public';
    $path = $directory . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . $name;
    $version = is_file($path) && is_readable($path) ? hash_file('sha256', $path) : false;
    return 'assets/' . $name . (is_string($version) ? '?v=' . substr($version, 0, 16) : '');
}

function splitHtmlStart(
    array $site,
    string $title,
    bool $admin = false,
    bool $guest = false,
    ?string $description = null,
    ?array $seoMetadata = null,
    bool $noindex = false,
    ?array $publicPages = null
): void
{
    if ($admin) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'split-admin-layout.php';
        $user = $guest ? null : splitCurrentUser();
        if (!$guest && $user === null) {
            redirect('login.php');
        }
        splitAdminHtmlStart($site, $title, $user);
        return;
    }
    if (!splitLocaleRequest()['initialized']) {
        $filter = splitLocaleFilterQuery();
        $language = ($filter['sprache'] ?? '') === '' ? null : $filter['sprache'];
        splitLocaleInitialize($site,splitLocalizationPolicy($site),$language,$language,$filter !== []);
    }
    $preview = splitThemePreview();
    $theme = $preview['id'] ?? splitThemeSelection();
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'split-website-elements.php';
    $elements = splitWebsiteElementsPublic();
    $brand = splitWebsiteBranding();
    $site['site_name'] = splitWebsiteDisplayName($site['site_name']);
    $claim = $brand['enabled'] && $brand['claim'] !== '' ? '<small class="website-brand-claim">' . h($brand['claim']) . '</small>' : '';
    $navigation = '<a href="' . h(splitLocaleListingHref()) . '">' . splitL('nav.home') . '</a><a href="suche.php">' . splitL('nav.search') . '</a>'
        . '<a href="admin.php">' . splitL('nav.editor') . '</a>';
    $atlasSearch = false;
    if ($elements !== null) {
        if ($theme === 'heimatatlas') {
            foreach ($elements['navigation'] as $link) {
                if ($link['href'] === 'suche.php' && ($link['parent_href'] ?? '') === '') {
                    $atlasSearch = true;
                    break;
                }
            }
        }
        $navigation = splitWebsiteNavigationHtml($elements['navigation'], $atlasSearch, $theme === 'heimatatlas' ? 'desktop' : '');
    }
    $logo = '';
    $favicon = '';
    $options = [];
    if ($theme !== null) {
        $options = splitThemeEffectiveSettings($theme);
        $published = null;
        foreach (['logo' => 'site-logo atlas-logo', 'favicon' => 'site-favicon'] as $key => $class) {
            $value = $options[$key] ?? '';
            if ($value === '' || $value === 'none') {
                continue;
            }
            if (!str_starts_with($value, 'asset:') && !str_starts_with($value, 'siteasset:')) {
                $published ??= splitPublishedPages();
            }
            $url = splitThemeMediaUrl($value, $published ?? []);
            if ($url === null) {
                continue;
            }
            if ($key === 'logo') {
                $logo = '<img class="' . h($class) . '" alt="" src="' . h($url) . '">';
            } else {
                $favicon = '<link rel="icon" href="' . h($url) . '">';
            }
        }
    }
    if ($theme === 'heimatatlas') {
        if ($elements === null || $elements['navigation'] === []) {
            require_once __DIR__ . '/split-atlas-editorial.php';
            $publicPages ??= splitPublishedPages();
            $availability = splitAtlasOverviewAvailability($publicPages, $elements);
            $navigation = '<a href="' . h(splitLocaleListingHref()) . '">' . splitL('nav.home') . '</a>';
            foreach (['orte','chronik','themen','beitraege','sagen','personen','quellen','sammlungen','alle'] as $view) {
                if (!isset($availability[$view])) continue;
                $navigation .= '<a href="' . h(splitLocaleListingHref($view)) . '"'
                    . (($_GET['ansicht'] ?? null) === $view ? ' aria-current="page"' : '') . '>' . h(splitWebsiteOverviewLabel($view,true,$elements)) . '</a>';
            }
            foreach ($publicPages as $item) {
                if (($item['public_media'] ?? []) !== []) {
                    $navigation .= '<a href="bilderbibliothek.php">' . splitL('nav.sources_media') . '</a>';
                    break;
                }
            }
            $atlasSearch = true;
        }
    }
    $navigationHtml = '<nav class="public-nav" aria-label="' . splitL('nav.main') . '">' . $navigation . '</nav>';
    $headerActions = '';
    if ($theme !== null) {
        $mobileNavigation = $elements !== null && $elements['navigation'] !== []
            ? splitWebsiteNavigationHtml($elements['navigation'], $atlasSearch, 'mobile') : $navigation;
        // Separate native mobile disclosure avoids inaccessible CSS-only hidden navigation.
        $navigationHtml = '<div class="atlas-desktop-menu">' . $navigationHtml . '</div>';
        $headerActions = '<details class="atlas-mobile-menu"><summary>' . splitL('nav.menu') . '</summary><nav aria-label="' . splitL('nav.main') . '">'
             . $mobileNavigation . '</nav></details>';
        if ($atlasSearch) {
            $headerActions .= '<details class="atlas-search-disclosure"><summary aria-label="' . splitL('nav.search_open') . '">'
                . '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true" focusable="false"><circle cx="10.5" cy="10.5" r="6.5"/><path d="m15.5 15.5 5 5"/></svg>'
                . '<span class="atlas-sr-only">' . splitL('nav.search') . '</span></summary>'
                . '<form class="atlas-header-search" action="suche.php" method="get" role="search">'
                . '<label for="atlas-search-query" class="atlas-sr-only">' . splitL('nav.search_website') . '</label>'
                . '<input id="atlas-search-query" type="search" name="q" maxlength="128" placeholder="' . splitL('nav.search_placeholder') . '">'
                . '<button type="submit">' . splitL('nav.search_submit') . '</button></form></details>';
        }
    }
    // Dynamic theme.php already sends no-store; only cacheable static assets need versioning.
    $themeStylesheet = $theme === null ? '' : '<link rel="stylesheet" href="theme.php'
        . ($preview === null ? '' : '?' . h($preview['query'])) . '">';
    $bodyClass = 'split-public' . ($theme === null ? '' : ' starter design-' . $theme);
    $seoHtml = '';
    if ($seoMetadata !== null) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'split-search-metadata.php';
        $seoHtml = splitPublishedSeoHtml($seoMetadata);
    }
    $readerSize = (string) ($options['reader_size_default'] ?? '100');
    $readerContrast = $options['reader_contrast_default'] ?? 'normal';
    $readerVisible = ($options['reader_controls'] ?? 'on') === 'on';
    $readerMessages = [];
    foreach (['adjusted','temporary','pause','resume','no_text','finished','error','started','paused','continued'] as $name)
        $readerMessages[$name] = splitLocaleText('reader.' . $name);
    echo '<!doctype html><html lang="' . h(splitLocaleRequest()['document']) . '"'
        . ($readerSize === '100' ? '' : ' data-reader-size="' . h($readerSize) . '"')
        . ($readerContrast === 'normal' ? '' : ' data-reader-contrast="' . h($readerContrast) . '"')
        . '><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . ($noindex ? '<meta name="robots" content="noindex, nofollow">' : '')
        . '<title>' . h($title . ' · ' . $site['site_name']) . '</title>'
        . $favicon
        . ($description !== null && trim($description) !== ''
            ? '<meta name="description" content="' . h($description) . '">' : '')
        . $seoHtml
        . '<link rel="stylesheet" href="' . h(splitPublicAssetHref('public.css')) . '"><link rel="stylesheet" href="'
        . h(splitPublicAssetHref('style.css')) . '">'
        . $themeStylesheet . ($preview === null ? '' : '<script src="' . h(splitPublicAssetHref('theme-preview.js')) . '" defer></script>')
        . '<link rel="stylesheet" href="' . h(splitPublicAssetHref('reader-preferences.css'))
        . '"><script src="' . h(splitPublicAssetHref('reader-preferences.js')) . '" defer></script>'
        . '<link rel="stylesheet" href="' . h(splitPublicAssetHref('ux-interactions.css'))
        . '"><script src="' . h(splitPublicAssetHref('ux-interactions.js')) . '" defer></script>'
        . '</head><body class="' . h($bodyClass) . '">'
        . '<a class="skip" href="#inhalt">' . splitL('nav.skip') . '</a>'
        . '<header class="header"><a class="brand" href="' . h(splitLocaleListingHref()) . '">' . $logo . ($claim === '' ? h($site['site_name']) : '<span>' . h($site['site_name']) . ' ' . $claim . '</span>') . '</a>'
        . $navigationHtml . '<div class="public-header-actions">' . $headerActions
        . '<details class="reader-preferences reader-preferences--header" data-reader-preferences data-reader-site="'
        . h($site['site_id']) . '" data-reader-default-size="' . h($readerSize)
        . '" data-reader-default-contrast="' . h($readerContrast)
        . '" data-reader-visible="' . ($readerVisible ? 'on' : 'off') . '" data-reader-messages="'
        . h(json_encode($readerMessages,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)) . '" hidden>'
        . '<summary aria-label="' . splitL('reader.title') . '" title="' . splitL('reader.title') . '"><span class="reader-icon" aria-hidden="true">Aa</span>'
        . '<span class="reader-label">' . splitL('reader.title') . '</span></summary><div class="reader-fields">'
        . '<label for="reader-size">' . splitL('reader.size') . '<select id="reader-size" name="reader_size">'
        . '<option value="100">' . splitL('reader.normal_size') . '</option><option value="125">' . splitL('reader.larger') . '</option><option value="150">' . splitL('reader.large') . '</option><option value="200">' . splitL('reader.max_size') . '</option></select></label>'
        . '<label for="reader-contrast">' . splitL('reader.contrast') . '<select id="reader-contrast" name="reader_contrast">'
        . '<option value="normal">' . splitL('reader.design') . '</option><option value="high">' . splitL('reader.high_contrast') . '</option></select></label>'
        . '<label for="reader-spacing">' . splitL('reader.spacing') . '<select id="reader-spacing" name="reader_spacing"><option value="normal">' . splitL('reader.design') . '</option><option value="wide">' . splitL('reader.readable') . '</option></select></label>'
        . '<label for="reader-width">' . splitL('reader.width') . '<select id="reader-width" name="reader_width"><option value="normal">' . splitL('reader.design') . '</option><option value="narrow">' . splitL('reader.narrow') . '</option></select></label>'
        . '<label for="reader-motion">' . splitL('reader.motion') . '<select id="reader-motion" name="reader_motion"><option value="normal">' . splitL('reader.system_design') . '</option><option value="off">' . splitL('reader.reduce_motion') . '</option></select></label>'
        . '<label for="reader-links">' . splitL('reader.links') . '<select id="reader-links" name="reader_links"><option value="normal">' . splitL('reader.design') . '</option><option value="underline">' . splitL('reader.underline') . '</option></select></label>'
        . '<div data-reader-speech hidden><p>' . splitL('reader.speech_help') . '</p><button type="button" data-reader-read>' . splitL('reader.read') . '</button> <button type="button" data-reader-pause disabled>' . splitL('reader.pause') . '</button> <button type="button" data-reader-stop disabled>' . splitL('reader.stop') . '</button></div>'
        . '<button type="button" data-reader-reset>' . splitL('reader.reset') . '</button>'
        . '<p class="reader-note">' . splitL('reader.note') . '</p>'
        . '<p data-reader-status role="status" aria-live="polite"></p></div></details></div></header><main id="inhalt" class="starter-main" tabindex="-1">'
        . ($preview === null ? '' : '<p role="status">Theme-Vorschau · Nicht aktiviert. '
            . '<a href="admin-theme.php">Zur Theme-Verwaltung</a></p>'
            . '<noscript><p>Für die Navigation innerhalb der Vorschau ist JavaScript erforderlich.</p></noscript>');
}

function splitHtmlEnd(string $publicFooter = '', bool $admin = false, bool $guest = false, string $breadcrumb = ''): void
{
    if ($admin) {
        echo $guest ? '</main></body></html>' : '</main></div></div></body></html>';
        return;
    }
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'split-website-elements.php';
    $elements = splitWebsiteElementsPublic();
    $preview = splitThemePreview();
    $footerTheme = $preview['id'] ?? splitThemeSelection();
    $footer = $footerTheme === 'heimatatlas'
        ? '<span>' . h(splitWebsiteDisplayName(splitSiteConfig()['site_name'])) . ' · ' . splitL('footer.atlas') . '</span>'
        : '<span>' . splitL('footer.cms') . '</span>';
    if ($elements !== null) {
        $footer = $elements['footer_note'] === '' ? '' : '<span>' . h($elements['footer_note']) . '</span>';
        if ($elements['footer_links'] !== []) {
            $footer .= '<nav aria-label="' . splitL('nav.footer') . '">';
            foreach ($elements['footer_links'] as $link) {
                $footer .= '<a href="' . h($link['href']) . '">' . h($link['label']) . '</a>';
            }
            $footer .= '</nav>';
        }
    }
    require_once __DIR__ . '/split-cms-version.php';
    echo '</main><footer class="starter-footer">' . $breadcrumb . $footer . splitWebsiteBrandFooter() . $publicFooter . splitCmsVersionPublicBadge() . '</footer></body></html>';
}

function splitCurrentUser(): ?array
{
    startSession();
    $userId = $_SESSION['split_admin_user_id'] ?? null;
    $passwordVersion = $_SESSION['split_password_version'] ?? null;
    $lastActivity = $_SESSION['split_last_activity'] ?? 0;
    if (!is_string($userId) || !is_string($passwordVersion)
        || !is_int($lastActivity) || $lastActivity < time() - 3600) {
        unset($_SESSION['split_admin_user_id'], $_SESSION['split_password_version'], $_SESSION['split_last_activity']);
        return null;
    }
    $query = splitCmsDatabase()->prepare(
        'SELECT user_id, login_name, display_name, password_hash, status '
        . 'FROM cms_users WHERE site_id = :site_id AND user_id = :user_id'
    );
    $query->execute(['site_id' => splitSiteConfig()['site_id'], 'user_id' => $userId]);
    $user = $query->fetch();
    if (!is_array($user) || $user['status'] !== 'active'
        || !hash_equals(hash('sha256', $user['password_hash']), $passwordVersion)) {
        unset($_SESSION['split_admin_user_id'], $_SESSION['split_password_version'], $_SESSION['split_last_activity']);
        return null;
    }
    $roleQuery = splitCmsDatabase()->prepare(
        'SELECT role_key FROM cms_user_roles WHERE site_id = :site_id AND user_id = :user_id '
        . "AND role_key IN ('admin', 'editor', 'reviewer') ORDER BY role_key LIMIT 1"
    );
    $roleQuery->execute(['site_id' => splitSiteConfig()['site_id'], 'user_id' => $userId]);
    $role = $roleQuery->fetchColumn();
    if (!is_string($role)) {
        unset($_SESSION['split_admin_user_id'], $_SESSION['split_password_version'], $_SESSION['split_last_activity']);
        return null;
    }
    if ($role === 'reviewer') {
        $script = $_SERVER['SCRIPT_FILENAME'] ?? '';
        $allowed = ['admin-review.php', 'preview.php', 'logout.php', 'api-admin.php'];
        if (!is_string($script) || !in_array(strtolower(basename($script)), $allowed, true)) {
            http_response_code(403);
            exit('Dieser Bereich ist für den lesenden Prüfzugang nicht freigegeben.');
        }
    }
    $_SESSION['split_last_activity'] = time();
    $user['role_key'] = $role;
    return $user;
}

function splitCreateUser(
    string $loginName,
    string $displayName,
    string $email,
    string $password,
    string $roleKey,
    string $actorId
): string {
    $loginName = strtolower(trim($loginName));
    $displayName = trim($displayName);
    $email = trim($email);
    if (preg_match('/\A[a-z0-9._-]{1,64}\z/D', $loginName) !== 1
        || $displayName === '' || strlen($displayName) > 120 || !mb_check_encoding($displayName, 'UTF-8')
        || ($email !== '' && (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false))
        || !splitValidPassword($password)
        || !in_array($roleKey, ['admin', 'editor', 'reviewer'], true)
        || preg_match('/\A[a-f0-9]{32}\z/D', $actorId) !== 1) {
        throw new InvalidArgumentException('Benutzerangaben oder Kennwort sind ungültig.');
    }

    $database = splitCmsDatabase();
    $siteId = splitSiteConfig()['site_id'];
    $database->beginTransaction();
    try {
        $actor = $database->prepare(
            "SELECT 1 FROM cms_users u JOIN cms_user_roles r "
            . "ON r.site_id = u.site_id AND r.user_id = u.user_id "
            . "WHERE u.site_id = :site_id AND u.user_id = :actor_id "
            . "AND u.status = 'active' AND r.role_key = 'admin' LIMIT 1"
        );
        $actor->execute(['site_id' => $siteId, 'actor_id' => $actorId]);
        if ($actor->fetchColumn() === false) {
            throw new InvalidArgumentException('Nur aktive Admins dürfen Benutzer anlegen.');
        }
        splitEnsureReviewerRole($database, $siteId, $roleKey);
        $role = $database->prepare(
            'SELECT 1 FROM cms_roles WHERE site_id = :site_id AND role_key = :role_key'
        );
        $role->execute(['site_id' => $siteId, 'role_key' => $roleKey]);
        if ($role->fetchColumn() === false) {
            throw new RuntimeException('Die angeforderte CMS-Rolle ist nicht eingerichtet.');
        }

        $userId = bin2hex(random_bytes(16));
        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        if (!is_string($passwordHash)) {
            throw new RuntimeException('Das Kennwort konnte nicht sicher gehasht werden.');
        }
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $insertUser = $database->prepare(
            'INSERT INTO cms_users '
            . '(site_id, user_id, login_name, display_name, email, password_hash, status, created_at, updated_at) '
            . 'VALUES (:site_id, :user_id, :login_name, :display_name, :email, :password_hash, :status, :created_at, :updated_at)'
        );
        $insertUser->execute([
            'site_id' => $siteId,
            'user_id' => $userId,
            'login_name' => $loginName,
            'display_name' => $displayName,
            'email' => $email === '' ? null : $email,
            'password_hash' => $passwordHash,
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $grant = $database->prepare(
            'INSERT INTO cms_user_roles (site_id, user_id, role_key, granted_by, granted_at) '
            . 'VALUES (:site_id, :user_id, :role_key, :actor_id, :granted_at)'
        );
        $grant->execute([
            'site_id' => $siteId,
            'user_id' => $userId,
            'role_key' => $roleKey,
            'actor_id' => $actorId,
            'granted_at' => $now,
        ]);
        splitRecordAudit($database, $siteId, $actorId, 'user.created', 'cms_user', $userId, [
            'role_key' => $roleKey,
        ], $now);
        $database->commit();
    } catch (PDOException $exception) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        if (str_contains($exception->getMessage(), 'cms_users.site_id, cms_users.login_name')
            || str_contains($exception->getMessage(), 'cms_users.site_id, cms_users.email')) {
            throw new InvalidArgumentException('Login oder E-Mail ist bereits vergeben.', 0, $exception);
        }
        throw $exception;
    } catch (Throwable $exception) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        throw $exception;
    }
    return $userId;
}

function splitValidPassword(string $password): bool
{
    return strlen($password) <= 72 && !str_contains($password, "\0")
        && mb_check_encoding($password, 'UTF-8') && mb_strlen($password, 'UTF-8') >= 16;
}

function splitEnsureReviewerRole(PDO $database, string $siteId, string $roleKey): void
{
    if ($roleKey !== 'reviewer') {
        return;
    }
    $role = $database->prepare(
        'INSERT INTO cms_roles (site_id, role_key, name, description) VALUES (:site, :role, :name, :description) '
        . 'ON CONFLICT (site_id, role_key) DO NOTHING'
    );
    $role->execute(['site' => $siteId, 'role' => 'reviewer', 'name' => 'Prüfung',
        'description' => 'Lesender Prüfzugang zu Inhalten und Fassungen.']);
}

function splitResetUserPassword(string $userId, string $password, string $actorId): void
{
    if (preg_match('/\A[a-f0-9]{32}\z/D', $userId) !== 1
        || preg_match('/\A[a-f0-9]{32}\z/D', $actorId) !== 1 || !splitValidPassword($password)) {
        throw new InvalidArgumentException('Benutzerkennung oder Kennwort ist ungültig.');
    }
    $database = splitCmsDatabase();
    $siteId = splitSiteConfig()['site_id'];
    $database->beginTransaction();
    try {
        splitAssertAdminActor($database, $siteId, $actorId);
        $target = $database->prepare('SELECT 1 FROM cms_users WHERE site_id = :site AND user_id = :user');
        $target->execute(['site' => $siteId, 'user' => $userId]);
        if ($target->fetchColumn() === false) {
            throw new InvalidArgumentException('Der Benutzer wurde nicht gefunden.');
        }
        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        if (!is_string($passwordHash)) {
            throw new RuntimeException('Das Kennwort konnte nicht sicher gehasht werden.');
        }
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $update = $database->prepare(
            'UPDATE cms_users SET password_hash = :password_hash, updated_at = :updated '
            . 'WHERE site_id = :site AND user_id = :user'
        );
        $update->execute(['password_hash' => $passwordHash, 'updated' => $now, 'site' => $siteId, 'user' => $userId]);
        splitRecordAudit($database, $siteId, $actorId, 'user.password_reset', 'cms_user', $userId, [], $now);
        $database->commit();
    } catch (Throwable $exception) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        throw $exception;
    }
}

function splitSetUserAccess(string $userId, string $roleKey, bool $active, string $actorId): void
{
    if (preg_match('/\A[a-f0-9]{32}\z/D', $userId) !== 1
        || preg_match('/\A[a-f0-9]{32}\z/D', $actorId) !== 1
        || !in_array($roleKey, ['admin', 'editor', 'reviewer'], true)) {
        throw new InvalidArgumentException('Benutzerkennung oder Rolle ist ungültig.');
    }

    $database = splitCmsDatabase();
    $siteId = splitSiteConfig()['site_id'];
    $database->beginTransaction();
    try {
        $actor = $database->prepare(
            "SELECT 1 FROM cms_users u JOIN cms_user_roles r "
            . "ON r.site_id = u.site_id AND r.user_id = u.user_id "
            . "WHERE u.site_id = :site_id AND u.user_id = :actor_id "
            . "AND u.status = 'active' AND r.role_key = 'admin' LIMIT 1"
        );
        $actor->execute(['site_id' => $siteId, 'actor_id' => $actorId]);
        if ($actor->fetchColumn() === false) {
            throw new InvalidArgumentException('Nur aktive Admins dürfen Benutzer ändern.');
        }
        splitEnsureReviewerRole($database, $siteId, $roleKey);
        $target = $database->prepare(
            'SELECT u.status, r.role_key FROM cms_users u '
            . 'LEFT JOIN cms_user_roles r ON r.site_id = u.site_id AND r.user_id = u.user_id '
            . 'WHERE u.site_id = :site_id AND u.user_id = :user_id'
        );
        $target->execute(['site_id' => $siteId, 'user_id' => $userId]);
        $current = $target->fetch();
        if (!is_array($current)) {
            throw new InvalidArgumentException('Der Benutzer wurde nicht gefunden.');
        }
        $willRemainAdmin = $active && $roleKey === 'admin';
        if ($current['status'] === 'active' && $current['role_key'] === 'admin' && !$willRemainAdmin) {
            $otherAdmins = $database->prepare(
                "SELECT COUNT(*) FROM cms_users u JOIN cms_user_roles r "
                . "ON r.site_id = u.site_id AND r.user_id = u.user_id "
                . "WHERE u.site_id = :site_id AND u.status = 'active' "
                . "AND r.role_key = 'admin' AND u.user_id <> :user_id"
            );
            $otherAdmins->execute(['site_id' => $siteId, 'user_id' => $userId]);
            if ((int) $otherAdmins->fetchColumn() === 0) {
                throw new InvalidArgumentException('Das letzte aktive Admin-Konto kann nicht herabgestuft oder deaktiviert werden.');
            }
        }
        $role = $database->prepare(
            'SELECT 1 FROM cms_roles WHERE site_id = :site_id AND role_key = :role_key'
        );
        $role->execute(['site_id' => $siteId, 'role_key' => $roleKey]);
        if ($role->fetchColumn() === false) {
            throw new RuntimeException('Die angeforderte CMS-Rolle ist nicht eingerichtet.');
        }

        $now = gmdate('Y-m-d\TH:i:s\Z');
        $updateUser = $database->prepare(
            'UPDATE cms_users SET status = :status, updated_at = :updated_at '
            . 'WHERE site_id = :site_id AND user_id = :user_id'
        );
        $updateUser->execute([
            'status' => $active ? 'active' : 'disabled',
            'updated_at' => $now,
            'site_id' => $siteId,
            'user_id' => $userId,
        ]);
        $database->prepare(
            'DELETE FROM cms_user_roles WHERE site_id = :site_id AND user_id = :user_id'
        )->execute(['site_id' => $siteId, 'user_id' => $userId]);
        $grant = $database->prepare(
            'INSERT INTO cms_user_roles (site_id, user_id, role_key, granted_by, granted_at) '
            . 'VALUES (:site_id, :user_id, :role_key, :actor_id, :granted_at)'
        );
        $grant->execute([
            'site_id' => $siteId,
            'user_id' => $userId,
            'role_key' => $roleKey,
            'actor_id' => $actorId,
            'granted_at' => $now,
        ]);
        splitRecordAudit($database, $siteId, $actorId, 'user.access_changed', 'cms_user', $userId, [
            'role_key' => $roleKey,
            'status' => $active ? 'active' : 'disabled',
        ], $now);
        $database->commit();
    } catch (Throwable $exception) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        throw $exception;
    }
}

function splitRecordAudit(
    PDO $database,
    string $siteId,
    ?string $actorId,
    string $action,
    string $objectType,
    string $objectId,
    array $details,
    string $createdAt
): void {
    $insert = $database->prepare(
        'INSERT INTO cms_audit_events '
        . '(event_id, site_id, actor_id, action, object_type, object_id, created_at, details_json) '
        . 'VALUES (:event_id, :site_id, :actor_id, :action, :object_type, :object_id, :created_at, :details_json)'
    );
    $insert->execute([
        'event_id' => bin2hex(random_bytes(16)),
        'site_id' => $siteId,
        'actor_id' => $actorId,
        'action' => $action,
        'object_type' => $objectType,
        'object_id' => $objectId,
        'created_at' => $createdAt,
        'details_json' => json_encode($details, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
    ]);
}

function splitContentRoles(PDO $database, string $siteId): array
{
    $query = $database->prepare(
        'SELECT role_key FROM content_field_definitions WHERE site_id = :site_id '
        . 'UNION SELECT role_key FROM content_versions WHERE site_id = :versions_site ORDER BY role_key'
    );
    $query->execute(['site_id' => $siteId, 'versions_site' => $siteId]);
    return array_values(array_unique([...array_keys(splitContentTypeLabels()), ...$query->fetchAll(PDO::FETCH_COLUMN)]));
}

function splitContentFieldDefinitions(PDO $database, string $siteId, string $roleKey): array
{
    $query = $database->prepare(
        'SELECT field_key, value_type, label, public_visible, sensitive, completeness_policy, validation_rules_json '
        . 'FROM content_field_definitions WHERE site_id = :site_id AND role_key = :role_key '
        . 'ORDER BY field_key COLLATE NOCASE'
    );
    $query->execute(['site_id' => $siteId, 'role_key' => $roleKey]);
    return $query->fetchAll();
}

function splitContentFieldValues(PDO $database, string $siteId, string $versionId): array
{
    $query = $database->prepare(
        'SELECT field_key, value_json FROM content_field_values WHERE site_id = :site_id AND version_id = :version_id'
    );
    $query->execute(['site_id' => $siteId, 'version_id' => $versionId]);
    $values = [];
    foreach ($query->fetchAll() as $row) {
        $values[$row['field_key']] = json_decode($row['value_json'], true, 32, JSON_THROW_ON_ERROR);
    }
    return $values;
}

function splitUpsertContentFieldDefinition(
    PDO $database,
    string $siteId,
    string $roleKey,
    string $fieldKey,
    string $valueType,
    string $label,
    bool $publicVisible,
    bool $sensitive,
    string $completenessPolicy,
    ?array $validationRules = null
): void {
    if (preg_match('/\A[a-z][a-z0-9_-]{0,63}\z/D', $roleKey) !== 1
        || preg_match('/\A[a-z][a-z0-9_-]{0,63}\z/D', $fieldKey) !== 1
        || !in_array($valueType, ['text', 'textarea', 'number', 'boolean', 'date', 'url', 'json'], true)
        || !in_array($completenessPolicy, ['required', 'recommended', 'optional'], true)
        || ($sensitive && $publicVisible)
        || trim($label) === '' || strlen($label) > 240 || !mb_check_encoding($label, 'UTF-8')) {
        throw new InvalidArgumentException('Die Felddefinition ist ungültig.');
    }
    if ($validationRules !== null) {
        splitValidateFieldRules($valueType, $validationRules);
    }
    $ownsTransaction = !$database->inTransaction();
    if ($ownsTransaction) {
        $database->beginTransaction();
    }
    try {
        $existing = $database->prepare(
            'SELECT value_type, completeness_policy, validation_rules_json FROM content_field_definitions '
            . 'WHERE site_id = :site_id AND role_key = :role_key AND field_key = :field_key'
        );
        $existing->execute(['site_id' => $siteId, 'role_key' => $roleKey, 'field_key' => $fieldKey]);
        $existingDefinition = $existing->fetch(PDO::FETCH_ASSOC);
        $existing->closeCursor();
        if (is_array($existingDefinition) && $existingDefinition['value_type'] !== $valueType) {
            throw new InvalidArgumentException('Der Feldtyp kann nach dem Anlegen nicht geändert werden.');
        }
        $effectiveRules = $validationRules ?? (is_array($existingDefinition)
            ? splitFieldRules($valueType, $existingDefinition['validation_rules_json']) : []);
        if ($validationRules !== null || ($completenessPolicy === 'required'
            && (!is_array($existingDefinition) || $existingDefinition['completeness_policy'] !== 'required'))) {
            splitAssertScheduledFieldDefinition($database, $siteId, $roleKey, $fieldKey, $valueType,
                $completenessPolicy, $effectiveRules);
        }
        $save = $database->prepare(
            'INSERT INTO content_field_definitions '
            . '(site_id, role_key, field_key, value_type, label, public_visible, sensitive, validation_rules_json, completeness_policy) '
            . 'VALUES (:site_id, :role_key, :field_key, :value_type, :label, :public_visible, :sensitive, :validation_rules_json, :completeness_policy) '
            . 'ON CONFLICT (site_id, role_key, field_key) DO UPDATE SET '
            . 'label = excluded.label, public_visible = excluded.public_visible, sensitive = excluded.sensitive, '
            . 'completeness_policy = excluded.completeness_policy, '
            . 'validation_rules_json = COALESCE(:updated_rules, content_field_definitions.validation_rules_json)'
        );
        $save->execute([
            'site_id' => $siteId,
            'role_key' => $roleKey,
            'field_key' => $fieldKey,
            'value_type' => $valueType,
            'label' => trim($label),
            'public_visible' => $publicVisible ? 1 : 0,
            'sensitive' => $sensitive ? 1 : 0,
            'validation_rules_json' => json_encode((object) ($validationRules ?? []), JSON_THROW_ON_ERROR),
            'updated_rules' => $validationRules === null ? null : json_encode((object) $validationRules, JSON_THROW_ON_ERROR),
            'completeness_policy' => $completenessPolicy,
        ]);
        if ($ownsTransaction) {
            $database->commit();
        }
    } catch (Throwable $exception) {
        if ($ownsTransaction && $database->inTransaction()) {
            $database->rollBack();
        }
        throw $exception;
    }
}

function splitAssertScheduledFieldDefinition(
    PDO $database,
    string $siteId,
    string $roleKey,
    string $fieldKey,
    string $valueType,
    string $completenessPolicy,
    array $rules
): void {
    $required = $completenessPolicy === 'required' && splitSiteConfig()['require_complete_fields_before_publish'];
    if (!$required && $rules === []) {
        return;
    }
    $query = $database->prepare(
        'SELECT f.value_status, f.value_json FROM content_publications p '
        . 'JOIN content_versions v ON v.site_id = p.site_id AND v.version_id = p.version_id '
        . 'AND v.content_id = p.content_id '
        . 'JOIN content_items i ON i.site_id = p.site_id AND i.content_id = p.content_id AND i.deleted_at IS NULL '
        . 'LEFT JOIN content_field_values f ON f.site_id = v.site_id AND f.version_id = v.version_id '
        . 'AND f.field_key = :field '
        . "WHERE p.site_id = :site AND v.role_key = :role AND v.lifecycle = 'published' "
        . 'AND p.published_at IS NULL AND p.scheduled_at > :now '
        . 'AND (p.expires_at IS NULL OR p.expires_at > p.scheduled_at)'
    );
    $query->execute(['field' => $fieldKey, 'site' => $siteId, 'role' => $roleKey, 'now' => gmdate('Y-m-d\TH:i:s\Z')]);
    while (($field = $query->fetch(PDO::FETCH_ASSOC)) !== false) {
        if ($field['value_status'] === null || $field['value_status'] === 'missing') {
            $invalid = $required;
        } elseif ($field['value_status'] !== 'provided' || !is_string($field['value_json'])) {
            throw new SplitRuntimeException('Ein gespeicherter Feldwert ist ungültig.');
        } else {
            $invalid = false;
            if ($rules !== []) {
                $value = json_decode($field['value_json'], true, 32, JSON_THROW_ON_ERROR);
                if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
                    throw new SplitRuntimeException('Ein gespeicherter Feldwert ist ungültig.');
                }
                try {
                    if ($valueType === 'date') {
                        splitAssertFieldDate($value, $rules);
                    } else {
                        splitAssertFieldTextLength($value, $rules);
                    }
                } catch (InvalidArgumentException $exception) {
                    $invalid = true;
                }
            }
        }
        if ($invalid) {
            throw new InvalidArgumentException('Die Felddefinition ist mit einer geplanten Veröffentlichung nicht '
                . 'vereinbar. Bitte den Termin zurücknehmen oder die Feldregeln anpassen.');
        }
    }
}

function splitValidateFieldRules(string $valueType, array $rules): void
{
    $allowed = match ($valueType) {
        'text', 'textarea' => ['min_length', 'max_length'],
        'date' => ['min_date', 'max_date'],
        default => [],
    };
    if (array_diff(array_keys($rules), $allowed) !== []) {
        throw new InvalidArgumentException('Die Feldvalidierung enthält unbekannte oder nicht unterstützte Regeln.');
    }
    foreach ($rules as $value) {
        if ($valueType === 'date') {
            if (!is_string($value) || !splitValidFieldDate($value)) {
                throw new InvalidArgumentException('Die Datumsgrenze muss ein gültiges Datum sein.');
            }
        } elseif (!is_int($value) || $value < 0 || $value > 20000) {
            throw new InvalidArgumentException('Die Textlänge muss zwischen 0 und 20000 Zeichen liegen.');
        }
    }
    if (isset($rules['min_length'], $rules['max_length']) && $rules['min_length'] > $rules['max_length']) {
        throw new InvalidArgumentException('Die minimale Textlänge darf die maximale nicht überschreiten.');
    }
    if (isset($rules['min_date'], $rules['max_date']) && $rules['min_date'] > $rules['max_date']) {
        throw new InvalidArgumentException('Das früheste Datum darf das späteste nicht überschreiten.');
    }
}

function splitValidFieldDate(string $value): bool
{
    return preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/D', $value, $parts) === 1
        && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
}

function splitAssertFieldDate(string $value, array $rules): void
{
    if (!splitValidFieldDate($value)) {
        throw new InvalidArgumentException('Ein Datumsfeld enthält kein gültiges Datum.');
    }
    if ((isset($rules['min_date']) && $value < $rules['min_date'])
        || (isset($rules['max_date']) && $value > $rules['max_date'])) {
        throw new InvalidArgumentException('Ein Datumsfeld liegt außerhalb des erlaubten Zeitraums.');
    }
}

function splitFieldRules(string $valueType, string $json): array
{
    $rules = json_decode($json, false, 16, JSON_THROW_ON_ERROR);
    if (!$rules instanceof stdClass) {
        throw new SplitRuntimeException('Die gespeicherten Feldvalidierungen sind ungültig.');
    }
    $rules = get_object_vars($rules);
    try {
        splitValidateFieldRules($valueType, $rules);
    } catch (InvalidArgumentException $exception) {
        throw new SplitRuntimeException('Die gespeicherten Feldvalidierungen sind ungültig.', 0, $exception);
    }
    return $rules;
}

function splitAssertFieldTextLength(string $value, array $rules): void
{
    $length = mb_strlen($value, 'UTF-8');
    if ((isset($rules['min_length']) && $length < $rules['min_length'])
        || (isset($rules['max_length']) && $length > $rules['max_length'])) {
        throw new InvalidArgumentException('Ein Textfeld erfüllt die vorgegebene Zeichenlänge nicht.');
    }
}

function splitNormalizeContentFieldValue(string $valueType, mixed $value, array $rules = []): mixed
{
    if ($valueType === 'boolean') {
        if (in_array($value, [true, 1, '1', 'on'], true)) {
            return true;
        }
        if (in_array($value, [false, 0, '0', ''], true)) {
            return false;
        }
        throw new InvalidArgumentException('Ein Ja/Nein-Feld enthält einen ungültigen Wert.');
    }
    if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || strlen($value) > 20000) {
        throw new InvalidArgumentException('Ein Feldwert ist ungültig oder zu lang.');
    }
    $value = trim($value);
    if ($value === '') {
        return null;
    }
    if (in_array($valueType, ['text', 'textarea'], true)) {
        splitAssertFieldTextLength($value, $rules);
    }
    if ($valueType === 'number') {
        if (preg_match('/\A-?(?:0|[1-9][0-9]{0,14})(?:\.[0-9]{1,6})?\z/D', $value) !== 1) {
            throw new InvalidArgumentException('Ein Zahlenfeld enthält keinen gültigen Zahlenwert.');
        }
        return str_contains($value, '.') ? (float) $value : (int) $value;
    }
    if ($valueType === 'date') {
        splitAssertFieldDate($value, $rules);
        return $value;
    }
    if ($valueType === 'url') {
        $scheme = strtolower((string) parse_url($value, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true) || filter_var($value, FILTER_VALIDATE_URL) === false) {
            throw new InvalidArgumentException('Ein URL-Feld enthält keine gültige HTTP- oder HTTPS-Adresse.');
        }
        return $value;
    }
    if ($valueType === 'json') {
        try {
            return json_decode($value, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException('Ein JSON-Feld enthält kein gültiges JSON.');
        }
    }
    return $value;
}

function splitStoreContentFieldValues(
    PDO $database,
    string $siteId,
    string $contentId,
    string $versionId,
    string $roleKey,
    array $values,
    ?string $sourceVersionId = null
): void {
    $definitions = splitContentFieldDefinitions($database, $siteId, $roleKey);
    $knownFields = array_column($definitions, 'field_key');
    foreach (array_keys($values) as $fieldKey) {
        if (!is_string($fieldKey) || !in_array($fieldKey, $knownFields, true)) {
            throw new InvalidArgumentException('Ein unbekanntes strukturiertes Feld wurde übermittelt.');
        }
    }
    $insert = $database->prepare(
        'INSERT INTO content_field_values (site_id, version_id, field_key, value_json, value_status, source_content_id) '
        . 'VALUES (:site_id, :version_id, :field_key, :value_json, :value_status, NULL)'
    );
    $now = gmdate('Y-m-d\TH:i:s\Z');
    foreach ($definitions as $definition) {
        $fieldKey = $definition['field_key'];
        if ($definition['sensitive'] && !array_key_exists($fieldKey, $values) && $sourceVersionId !== null) {
            splitCopyOneContentFieldValue($database, $siteId, $sourceVersionId, $versionId, $fieldKey);
            continue;
        }
        $rules = splitFieldRules($definition['value_type'], $definition['validation_rules_json']);
        try {
            $value = splitNormalizeContentFieldValue(
                $definition['value_type'],
                $values[$fieldKey] ?? ($definition['value_type'] === 'boolean' ? false : ''),
                $rules
            );
        } catch (InvalidArgumentException $exception) {
            $fieldLabel = $definition['sensitive'] ? 'Vertrauliches Feld (Admin)' : $definition['label'];
            throw new InvalidArgumentException('Feld ' . $fieldLabel . ': ' . $exception->getMessage(), 0, $exception);
        }
        $missing = $value === null;
        $insert->execute([
            'site_id' => $siteId,
            'version_id' => $versionId,
            'field_key' => $fieldKey,
            'value_json' => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'value_status' => $missing ? 'missing' : 'provided',
        ]);
        if ($missing && $definition['completeness_policy'] !== 'optional') {
            $pending = $database->prepare(
                'SELECT 1 FROM editorial_tasks WHERE site_id = :site_id AND content_id = :content_id '
                . 'AND field_key = :field_key AND status IN (\'pending\', \'in_progress\') LIMIT 1'
            );
            $pending->execute(['site_id' => $siteId, 'content_id' => $contentId, 'field_key' => $fieldKey]);
            if ($pending->fetchColumn() === false) {
                $task = $database->prepare(
                    'INSERT INTO editorial_tasks '
                    . '(site_id, task_id, content_id, field_key, task_type, status, created_at) '
                    . 'VALUES (:site_id, :task_id, :content_id, :field_key, :task_type, :status, :created_at)'
                );
                $task->execute([
                    'site_id' => $siteId,
                    'task_id' => bin2hex(random_bytes(16)),
                    'content_id' => $contentId,
                    'field_key' => $fieldKey,
                    'task_type' => 'complete_field',
                    'status' => 'pending',
                    'created_at' => $now,
                ]);
            }
        } elseif (!$missing) {
            $complete = $database->prepare(
                'UPDATE editorial_tasks SET status = :status, completed_at = :completed_at '
                . 'WHERE site_id = :site_id AND content_id = :content_id AND field_key = :field_key '
                . 'AND status IN (\'pending\', \'in_progress\')'
            );
            $complete->execute([
                'status' => 'done',
                'completed_at' => $now,
                'site_id' => $siteId,
                'content_id' => $contentId,
                'field_key' => $fieldKey,
            ]);
        }
    }
    if ($sourceVersionId !== null) {
        $unmapped = $database->prepare(
            'INSERT INTO content_field_values (site_id, version_id, field_key, value_json, value_status, source_content_id) '
            . 'SELECT f.site_id, :target, f.field_key, f.value_json, f.value_status, f.source_content_id '
            . 'FROM content_field_values f WHERE f.site_id = :site AND f.version_id = :source '
            . 'AND NOT EXISTS (SELECT 1 FROM content_field_definitions d WHERE d.site_id = f.site_id '
            . 'AND d.role_key = :role AND d.field_key = f.field_key)'
        );
        $unmapped->execute(['target' => $versionId, 'site' => $siteId, 'source' => $sourceVersionId, 'role' => $roleKey]);
    }
}

function splitCopyOneContentFieldValue(
    PDO $database,
    string $siteId,
    string $sourceVersionId,
    string $targetVersionId,
    string $fieldKey
): void {
    $copy = $database->prepare(
        'INSERT INTO content_field_values (site_id, version_id, field_key, value_json, value_status, source_content_id) '
        . 'SELECT site_id, :target_version_id, field_key, value_json, value_status, source_content_id '
        . 'FROM content_field_values WHERE site_id = :site_id AND version_id = :source_version_id '
        . 'AND field_key = :field_key'
    );
    $copy->execute([
        'target_version_id' => $targetVersionId,
        'site_id' => $siteId,
        'source_version_id' => $sourceVersionId,
        'field_key' => $fieldKey,
    ]);
}

function splitCopyContentFieldValues(PDO $database, string $siteId, string $sourceVersionId, string $targetVersionId): void
{
    $copy = $database->prepare(
        'INSERT INTO content_field_values (site_id, version_id, field_key, value_json, value_status, source_content_id) '
        . 'SELECT site_id, :target_version_id, field_key, value_json, value_status, source_content_id '
        . 'FROM content_field_values WHERE site_id = :site_id AND version_id = :source_version_id'
    );
    $copy->execute([
        'target_version_id' => $targetVersionId,
        'site_id' => $siteId,
        'source_version_id' => $sourceVersionId,
    ]);
}

function splitAvailableMedia(PDO $database, string $siteId): array
{
    $query = $database->prepare(
        'SELECT a.media_id, a.title, a.alt_text, a.mime_type, COUNT(f.file_id) AS file_count, '
        . 'EXISTS (SELECT 1 FROM media_files image WHERE image.site_id = a.site_id AND image.media_id = a.media_id '
        . "AND image.variant_key = 'original' AND image.mime_type IN ('image/jpeg', 'image/png', 'image/gif', 'image/webp') "
        . 'AND image.byte_size BETWEEN 1 AND ' . SPLIT_PUBLIC_MEDIA_LIMIT . ') AS can_cover '
        . 'FROM media_assets a JOIN media_files f ON f.site_id = a.site_id AND f.media_id = a.media_id '
        . 'WHERE a.site_id = :site_id AND a.deleted = 0 AND a.status = :status '
        . 'GROUP BY a.site_id, a.media_id ORDER BY a.title COLLATE NOCASE, a.media_id LIMIT 500'
    );
    $query->execute(['site_id' => $siteId, 'status' => 'active']);
    return $query->fetchAll();
}

function splitContentMediaUsages(PDO $database, string $siteId, string $versionId): array
{
    $query = $database->prepare(
        'SELECT u.media_id, u.block_id, u.usage_role, u.sort_order, a.title, a.alt_text, a.mime_type '
        . 'FROM content_media_usages u JOIN media_assets a '
        . 'ON a.site_id = u.site_id AND a.media_id = u.media_id '
        . 'WHERE u.site_id = :site_id AND u.version_id = :version_id '
        . 'ORDER BY u.sort_order, u.usage_id'
    );
    $query->execute(['site_id' => $siteId, 'version_id' => $versionId]);
    return $query->fetchAll();
}

function splitPublicMediaUsageQuery(PDO $database, bool $attachments = false): PDOStatement
{
    static $attachmentBlockColumn = null;
    $attachmentBlockColumn ??= new WeakMap();
    if ($attachments && !isset($attachmentBlockColumn[$database])) {
        $attachmentBlockColumn[$database] = $database->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite'
            || in_array('block_id', array_column($database->query('PRAGMA table_info(content_media_usages)')
                ->fetchAll(PDO::FETCH_ASSOC), 'name'), true);
    }
    $attachmentColumns = $attachments
        ? ', f.mime_type, ' . ($attachmentBlockColumn[$database] ? 'u.block_id' : 'NULL AS block_id') : '';
    $mimeTypes = $attachments ? "'audio/mpeg', 'video/mp4', 'application/pdf'"
        : "'image/jpeg', 'image/png', 'image/gif', 'image/webp'";
    return $database->prepare(
        'SELECT u.media_id, u.usage_role, f.file_id, f.storage_key, a.title, a.alt_text, a.creator, a.license'
        . $attachmentColumns . ' FROM content_media_usages u '
        . 'JOIN media_assets a ON a.site_id = u.site_id AND a.media_id = u.media_id '
        . 'JOIN media_files f ON f.site_id = a.site_id AND f.file_id = ('
        . 'SELECT f2.file_id FROM media_files f2 WHERE f2.site_id = a.site_id '
        . 'AND f2.media_id = a.media_id AND f2.variant_key = :variant_key '
        . 'AND f2.mime_type IN (' . $mimeTypes . ') '
        . 'AND f2.byte_size BETWEEN 1 AND CASE WHEN f2.mime_type IN (\'audio/mpeg\', \'video/mp4\') THEN :av_max_size ELSE :max_size END ORDER BY f2.file_id LIMIT 1) '
        . 'WHERE u.site_id = :site_id AND u.version_id = :version_id '
        . 'AND a.status = :asset_status AND a.deleted = 0 AND a.rights_status = :rights_status '
        . 'ORDER BY ' . ($attachments ? '' : "CASE WHEN u.usage_role = 'cover' THEN 0 ELSE 1 END, ") . 'u.sort_order, u.usage_id'
    );
}

function splitPublishedMediaUsages(PDO $database, string $siteId, string $versionId, bool $attachments = false): array
{
    return splitReadPublicMediaUsages(splitPublicMediaUsageQuery($database, $attachments), $siteId, $versionId);
}

/** Execute only the internal public media query on live data, never cache its result. */
function splitReadPublicMediaUsages(PDOStatement $query, string $siteId, string $versionId): array
{
    $query->execute([
        'site_id' => $siteId,
        'version_id' => $versionId,
        'variant_key' => 'original',
        'max_size' => SPLIT_PUBLIC_MEDIA_LIMIT,
        'av_max_size' => SPLIT_PUBLIC_AV_LIMIT,
        'asset_status' => 'active',
        'rights_status' => 'approved',
    ]);
    return array_values(array_filter(
        $query->fetchAll(),
        static fn(array $media): bool => splitMediaReviewAllowsPublic($siteId, $media['media_id'], $media)
    ));
}

function splitSetMediaRightsStatus(
    PDO $database,
    string $siteId,
    string $mediaId,
    string $status,
    ?string $expectedStatus = null
): void
{
    if (preg_match('/\A[a-f0-9]{32}\z/D', $mediaId) !== 1
        || !in_array($status, ['unverified', 'approved', 'restricted'], true)
        || ($expectedStatus !== null && !in_array($expectedStatus, ['unverified', 'approved', 'restricted'], true))) {
        throw new InvalidArgumentException('Medienkennung oder Rechteprüfstatus ist ungültig.');
    }
    $sql =
        'UPDATE media_assets SET rights_status = :status '
        . 'WHERE site_id = :site_id AND media_id = :media_id AND deleted = 0';
    $parameters = ['status' => $status, 'site_id' => $siteId, 'media_id' => $mediaId];
    if ($expectedStatus !== null) {
        $sql .= ' AND rights_status = :expected_status';
        $parameters['expected_status'] = $expectedStatus;
    }
    $update = $database->prepare($sql);
    $update->execute($parameters);
    if ($update->rowCount() !== 1) {
        throw new InvalidArgumentException('Das Medium wurde geändert, nicht gefunden oder ist gelöscht.');
    }
}

/** Historic media ID-only links may resolve only a single canonical original file.
 * Explicit file-ID requests continue to use their existing authorization rules. */
function splitPublicMediaOriginalAliasFileId(PDO $database, string $siteId, string $mediaId): ?string
{
    if (preg_match('/\A[a-f0-9]{32}\z/D', $mediaId) !== 1) return null;
    $query = $database->prepare("SELECT file_id FROM media_files WHERE site_id=:site AND media_id=:media AND variant_key='original' LIMIT 2");
    $query->execute(['site'=>$siteId,'media'=>$mediaId]);
    $ids = $query->fetchAll(PDO::FETCH_COLUMN);
    return count($ids) === 1 && is_string($ids[0]) && preg_match('/\A[a-f0-9]{64}\z/D', $ids[0]) === 1 ? $ids[0] : null;
}

function splitPublicMediaRecord(PDO $database, string $siteId, string $mediaId, string $fileId, bool $listedOnly = false): ?array
{
    if (preg_match('/\A[a-f0-9]{32}\z/D', $mediaId) !== 1
        || preg_match('/\A[a-f0-9]{64}\z/D', $fileId) !== 1) {
        throw new InvalidArgumentException('Medienkennung oder Datei ist ungültig.');
    }
    $now = gmdate('Y-m-d\TH:i:s\Z');
    $query = $database->prepare(
        'SELECT f.storage_key, f.mime_type, f.byte_size, f.checksum, a.title, a.alt_text, a.creator, a.license '
        . 'FROM media_files f JOIN media_assets a ON a.site_id = f.site_id AND a.media_id = f.media_id '
        . 'WHERE f.site_id = :site_id AND f.media_id = :media_id AND f.file_id = :file_id '
        . 'AND a.status = :asset_status AND a.deleted = 0 AND a.rights_status = :rights_status '
        . 'AND f.mime_type IN (\'image/jpeg\', \'image/png\', \'image/gif\', \'image/webp\', '
        . '\'audio/mpeg\', \'video/mp4\', \'application/pdf\') '
        . 'AND f.byte_size BETWEEN 1 AND CASE WHEN f.mime_type IN (\'audio/mpeg\', \'video/mp4\') THEN :av_max_size ELSE :max_size END '
        . 'AND EXISTS ('
        . 'SELECT 1 FROM content_media_usages u '
        . 'JOIN content_publications p ON p.site_id = u.site_id AND p.content_id = u.content_id '
        . 'AND p.version_id = u.version_id '
        . 'JOIN content_versions v ON v.site_id = p.site_id AND v.content_id = p.content_id '
        . 'AND v.version_id = p.version_id '
        . 'JOIN content_items i ON i.site_id = p.site_id AND i.content_id = p.content_id '
        . 'AND i.deleted_at IS NULL '
        . 'WHERE u.site_id = f.site_id AND u.media_id = f.media_id AND v.lifecycle = :lifecycle '
        . ($listedOnly ? "AND COALESCE(json_type(v.metadata_json, '$.public_unlisted'), '') <> 'true' " : '')
        . 'AND COALESCE(p.published_at, p.scheduled_at) <= :published_before '
        . 'AND (p.expires_at IS NULL OR p.expires_at > :not_expired) '
        . 'AND p.version_id = ('
        . 'SELECT p2.version_id FROM content_publications p2 '
        . 'JOIN content_versions v2 ON v2.site_id = p2.site_id AND v2.content_id = p2.content_id '
        . 'AND v2.version_id = p2.version_id '
        . 'WHERE p2.site_id = p.site_id AND p2.content_id = p.content_id AND v2.lifecycle = :latest_lifecycle '
        . 'AND COALESCE(p2.published_at, p2.scheduled_at) <= :latest_before '
        . 'AND (p2.expires_at IS NULL OR p2.expires_at > :latest_expiry) '
        . 'ORDER BY COALESCE(p2.published_at, p2.scheduled_at) DESC, v2.version_no DESC LIMIT 1'
        . ') LIMIT 1)'
    );
    $query->execute([
        'site_id' => $siteId,
        'media_id' => $mediaId,
        'file_id' => $fileId,
        'asset_status' => 'active',
        'rights_status' => 'approved',
        'max_size' => SPLIT_PUBLIC_MEDIA_LIMIT,
        'av_max_size' => SPLIT_PUBLIC_AV_LIMIT,
        'lifecycle' => 'published',
        'published_before' => $now,
        'not_expired' => $now,
        'latest_lifecycle' => 'published',
        'latest_before' => $now,
        'latest_expiry' => $now,
    ]);
    $record = $query->fetch();
    return is_array($record) && splitMediaReviewAllowsPublic($siteId, $mediaId, $record) ? $record : null;
}

function splitSaveContentMediaUsages(
    PDO $database,
    string $siteId,
    string $contentId,
    string $versionId,
    array $mediaIds
): void {
    if (!array_is_list($mediaIds) || count($mediaIds) > 100) {
        throw new InvalidArgumentException('Die Medienauswahl ist ungültig oder zu groß.');
    }
    $uniqueIds = [];
    foreach ($mediaIds as $mediaId) {
        if (!is_string($mediaId) || preg_match('/\A[a-f0-9]{32}\z/D', $mediaId) !== 1
            || isset($uniqueIds[$mediaId])) {
            throw new InvalidArgumentException('Die Medienauswahl enthält eine ungültige oder doppelte Kennung.');
        }
        $uniqueIds[$mediaId] = true;
    }
    if ($uniqueIds === []) {
        return;
    }
    $placeholders = implode(', ', array_fill(0, count($uniqueIds), '?'));
    $available = $database->prepare(
        'SELECT a.media_id FROM media_assets a WHERE a.site_id = ? AND a.status = ? AND a.deleted = 0 '
        . 'AND a.media_id IN (' . $placeholders . ') AND EXISTS ('
        . 'SELECT 1 FROM media_files f WHERE f.site_id = a.site_id AND f.media_id = a.media_id)'
    );
    $available->execute([$siteId, 'active', ...array_keys($uniqueIds)]);
    if (count($available->fetchAll(PDO::FETCH_COLUMN)) !== count($uniqueIds)) {
        throw new InvalidArgumentException('Ein ausgewähltes Medium ist nicht verfügbar.');
    }
    $insert = $database->prepare(
        'INSERT INTO content_media_usages '
        . '(site_id, usage_id, media_id, content_id, version_id, block_id, usage_role, sort_order, created_at) '
        . 'VALUES (:site_id, :usage_id, :media_id, :content_id, :version_id, NULL, :usage_role, :sort_order, :created_at)'
    );
    $createdAt = gmdate('Y-m-d\TH:i:s\Z');
    foreach (array_keys($uniqueIds) as $sortOrder => $mediaId) {
        $insert->execute([
            'site_id' => $siteId,
            'usage_id' => bin2hex(random_bytes(16)),
            'media_id' => $mediaId,
            'content_id' => $contentId,
            'version_id' => $versionId,
            'usage_role' => 'inline',
            'sort_order' => $sortOrder,
            'created_at' => $createdAt,
        ]);
    }
}

function splitCopyContentMediaUsages(
    PDO $database,
    string $siteId,
    string $contentId,
    string $sourceVersionId,
    string $targetVersionId
): void {
    $query = $database->prepare(
        'SELECT media_id FROM content_media_usages WHERE site_id = :site_id '
        . 'AND content_id = :content_id AND version_id = :version_id ORDER BY sort_order, usage_id'
    );
    $query->execute(['site_id' => $siteId, 'content_id' => $contentId, 'version_id' => $sourceVersionId]);
    $usages = $query->fetchAll(PDO::FETCH_COLUMN);
    splitSaveContentMediaUsages($database, $siteId, $contentId, $targetVersionId, $usages);
    splitPreserveContentCovers($database, $siteId, $contentId, $sourceVersionId, $targetVersionId);
}

function splitPreserveContentCovers(
    PDO $database,
    string $siteId,
    string $contentId,
    string $sourceVersionId,
    string $targetVersionId
): void {
    $cover = $database->prepare(
        "UPDATE content_media_usages SET usage_role = 'cover' WHERE site_id = :site "
        . 'AND content_id = :content AND version_id = :target AND EXISTS ('
        . 'SELECT 1 FROM content_media_usages source WHERE source.site_id = content_media_usages.site_id '
        . 'AND source.content_id = content_media_usages.content_id AND source.media_id = content_media_usages.media_id '
        . "AND source.version_id = :source AND source.usage_role = 'cover')"
    );
    $cover->execute(['site' => $siteId, 'content' => $contentId,
        'target' => $targetVersionId, 'source' => $sourceVersionId]);
}

function splitSetContentCover(PDO $database, string $siteId, string $contentId, string $versionId, string $mediaId): void
{
    if ($mediaId !== '') {
        if (preg_match('/\A[a-f0-9]{32}\z/D', $mediaId) !== 1) {
            throw new InvalidArgumentException('Die Titelbildauswahl ist ungültig.');
        }
        $check = $database->prepare(
            'SELECT 1 FROM content_media_usages u JOIN media_files f ON f.site_id = u.site_id AND f.media_id = u.media_id '
            . 'WHERE u.site_id = :site AND u.content_id = :content AND u.version_id = :version AND u.media_id = :media '
            . "AND f.variant_key = 'original' AND f.mime_type IN ('image/jpeg', 'image/png', 'image/gif', 'image/webp') "
            . 'AND f.byte_size BETWEEN 1 AND :max_size LIMIT 1'
        );
        $check->execute(['site' => $siteId, 'content' => $contentId, 'version' => $versionId,
            'media' => $mediaId, 'max_size' => SPLIT_PUBLIC_MEDIA_LIMIT]);
        if ($check->fetchColumn() === false) {
            throw new InvalidArgumentException('Das Titelbild muss ein ausgewähltes Medium mit geeigneter Bilddatei sein.');
        }
    }
    $clear = $database->prepare(
        "UPDATE content_media_usages SET usage_role = 'inline' "
        . "WHERE site_id = :site AND content_id = :content AND version_id = :version AND usage_role = 'cover'"
    );
    $clear->execute(['site' => $siteId, 'content' => $contentId, 'version' => $versionId]);
    if ($mediaId !== '') {
        $set = $database->prepare(
            "UPDATE content_media_usages SET usage_role = 'cover' "
            . 'WHERE site_id = :site AND content_id = :content AND version_id = :version AND media_id = :media'
        );
        $set->execute(['site' => $siteId, 'content' => $contentId, 'version' => $versionId, 'media' => $mediaId]);
    }
}

function splitContentRelations(PDO $database, string $siteId, string $contentId, ?int $limit = null, int $offset = 0): array
{
    if (($limit !== null && ($limit < 1 || $limit > 51)) || $offset < 0 || ($limit === null && $offset !== 0)) {
        throw new InvalidArgumentException('Ungültige Seitennavigation.');
    }
    $query = $database->prepare(
        'SELECT r.relation_id, r.to_content_id, r.relation_type, r.sort_order, r.label, '
        . 'v.title AS target_title, v.slug AS target_slug, v.role_key AS target_role '
        . 'FROM content_relations r JOIN content_items i '
        . 'ON i.site_id = r.site_id AND i.content_id = r.to_content_id '
        . 'LEFT JOIN content_versions v ON v.site_id = i.site_id AND v.content_id = i.content_id '
        . 'AND v.version_no = (SELECT MAX(v2.version_no) FROM content_versions v2 '
        . 'WHERE v2.site_id = v.site_id AND v2.content_id = v.content_id) '
        . 'WHERE r.site_id = :site_id AND r.from_content_id = :content_id AND i.deleted_at IS NULL '
        . 'ORDER BY r.sort_order, r.created_at, r.relation_id'
        . ($limit === null ? '' : ' LIMIT ' . $limit . ' OFFSET ' . $offset)
    );
    $query->execute(['site_id' => $siteId, 'content_id' => $contentId]);
    return $query->fetchAll();
}

function splitTranslationRelations(PDO $database, string $siteId, string $contentId): array
{
    $query = $database->prepare(
        "SELECT r.relation_id, CASE WHEN r.from_content_id = :current THEN r.to_content_id ELSE r.from_content_id END AS other_id, "
        . 'v.title, v.language, i.deleted_at FROM content_relations r '
        . 'JOIN content_items i ON i.site_id = r.site_id AND i.content_id = '
        . '(CASE WHEN r.from_content_id = :current_again THEN r.to_content_id ELSE r.from_content_id END) '
        . 'LEFT JOIN content_versions v ON v.site_id = i.site_id AND v.content_id = i.content_id '
        . 'AND v.version_no = (SELECT MAX(v2.version_no) FROM content_versions v2 '
        . 'WHERE v2.site_id = i.site_id AND v2.content_id = i.content_id) '
        . "WHERE r.site_id = :site AND r.relation_type = 'translation-public' "
        . 'AND (r.from_content_id = :source OR r.to_content_id = :target) ORDER BY v.title, r.relation_id'
    );
    $query->execute(['current' => $contentId, 'current_again' => $contentId, 'site' => $siteId,
        'source' => $contentId, 'target' => $contentId]);
    return $query->fetchAll();
}

function splitRemoveTranslationRelation(PDO $database, string $siteId, string $contentId, string $relationId, string $actor): void
{
    if ($siteId !== splitSiteConfig()['site_id'] || preg_match('/\A[a-f0-9]{32}\z/D', $contentId) !== 1
        || preg_match('/\A[a-f0-9]{32}\z/D', $relationId) !== 1) {
        throw new InvalidArgumentException('Inhalts- oder Beziehungskennung ist ungültig.');
    }
    $cms = splitCmsDatabase();
    splitAssertContentActor($cms, $siteId, $actor);
    $database->exec('BEGIN IMMEDIATE');
    try {
        $query = $database->prepare(
            "SELECT from_content_id, to_content_id FROM content_relations WHERE site_id = :site "
            . "AND relation_id = :relation AND relation_type = 'translation-public' "
            . 'AND (from_content_id = :source OR to_content_id = :target)'
        );
        $query->execute(['site' => $siteId, 'relation' => $relationId, 'source' => $contentId, 'target' => $contentId]);
        $relation = $query->fetch();
        $query->closeCursor();
        if (!is_array($relation)) {
            throw new InvalidArgumentException('Die Übersetzungsbeziehung ist nicht mehr verfügbar.');
        }
        splitRecordAudit($cms, $siteId, $actor, 'content.translation_unlink_requested', 'content_relation',
            $relationId, $relation, gmdate('Y-m-d\TH:i:s\Z'));
        $delete = $database->prepare('DELETE FROM content_relations WHERE site_id = :site AND relation_id = :relation');
        $delete->execute(['site' => $siteId, 'relation' => $relationId]);
        if ($delete->rowCount() !== 1) {
            throw new InvalidArgumentException('Die Übersetzungsbeziehung wurde zwischenzeitlich geändert.');
        }
        $database->exec('COMMIT');
    } catch (Throwable $error) {
        $database->exec('ROLLBACK');
        throw $error;
    }
    splitRecordAudit($cms, $siteId, $actor, 'content.translation_unlinked', 'content_relation',
        $relationId, $relation, gmdate('Y-m-d\TH:i:s\Z'));
}

function splitContentRelationTargets(PDO $database, string $siteId, string $excludeContentId): array
{
    $query = $database->prepare(
        'SELECT v.content_id, v.title, v.role_key, v.slug FROM content_versions v '
        . 'JOIN content_items i ON i.site_id = v.site_id AND i.content_id = v.content_id '
        . 'WHERE v.site_id = :site_id AND v.content_id <> :exclude_content_id AND i.deleted_at IS NULL '
        . 'AND v.version_no = (SELECT MAX(v2.version_no) FROM content_versions v2 '
        . 'WHERE v2.site_id = v.site_id AND v2.content_id = v.content_id) '
        . 'ORDER BY v.title COLLATE NOCASE LIMIT 500'
    );
    $query->execute(['site_id' => $siteId, 'exclude_content_id' => $excludeContentId]);
    return $query->fetchAll();
}

function splitTranslationRelationTargets(PDO $database, string $siteId, string $contentId): array
{
    $query = $database->prepare(
        'SELECT v.role_key, v.language, v.lifecycle FROM content_versions v '
        . 'JOIN content_items i ON i.site_id = v.site_id AND i.content_id = v.content_id '
        . 'WHERE v.site_id = :site AND v.content_id = :content AND i.deleted_at IS NULL '
        . 'AND v.version_no = (SELECT MAX(v2.version_no) FROM content_versions v2 '
        . 'WHERE v2.site_id = v.site_id AND v2.content_id = v.content_id)'
    );
    $query->execute(['site' => $siteId, 'content' => $contentId]);
    $source = $query->fetch();
    $query->closeCursor();
    if (!is_array($source) || !in_array($source['lifecycle'], ['draft', 'published'], true)
        || preg_match('/\A[a-z]{2}(?:-[A-Z]{2})?\z/D', $source['language']) !== 1) {
        return [];
    }

    $conflicts = [];
    foreach ([[':source_a', 'v.content_id', 'v.language'],
        ['v.content_id', ':source_b', ':source_language']] as [$current, $target, $language]) {
        $conflicts[] = 'NOT EXISTS (SELECT 1 FROM content_relations r '
            . 'JOIN content_items other ON other.site_id = r.site_id AND other.content_id = '
            . "(CASE WHEN r.from_content_id = $current THEN r.to_content_id ELSE r.from_content_id END) "
            . 'LEFT JOIN content_versions ov ON ov.site_id = other.site_id AND ov.content_id = other.content_id '
            . 'AND ov.version_no = (SELECT MAX(ov2.version_no) FROM content_versions ov2 '
            . 'WHERE ov2.site_id = other.site_id AND ov2.content_id = other.content_id) '
            . "WHERE r.site_id = v.site_id AND r.relation_type = 'translation-public' "
            . "AND (r.from_content_id = $current OR r.to_content_id = $current) "
            . "AND (other.content_id = $target OR (other.deleted_at IS NULL AND ov.language = $language)))";
    }
    $query = $database->prepare(
        'SELECT v.content_id, v.title, v.role_key, v.slug, v.language FROM content_versions v '
        . 'JOIN content_items i ON i.site_id = v.site_id AND i.content_id = v.content_id '
        . 'WHERE v.site_id = :site AND v.content_id <> :source AND i.deleted_at IS NULL '
        . 'AND v.version_no = (SELECT MAX(v2.version_no) FROM content_versions v2 '
        . 'WHERE v2.site_id = v.site_id AND v2.content_id = v.content_id) '
        . "AND v.role_key = :role AND v.lifecycle IN ('draft', 'published') AND v.language <> :language "
        . "AND (v.language GLOB '[a-z][a-z]' OR v.language GLOB '[a-z][a-z]-[A-Z][A-Z]') AND "
        . implode(' AND ', $conflicts) . ' ORDER BY v.title COLLATE NOCASE, v.content_id LIMIT 500'
    );
    $query->execute([
        'site' => $siteId, 'source' => $contentId, 'source_a' => $contentId, 'source_b' => $contentId,
        'role' => $source['role_key'], 'language' => $source['language'], 'source_language' => $source['language'],
    ]);
    return $query->fetchAll();
}

function splitAddTranslationRelation(PDO $database, string $siteId, string $fromContentId, string $toContentId): string
{
    $database->exec('BEGIN IMMEDIATE');
    try {
        $query = $database->prepare(
            'SELECT v.content_id, v.role_key, v.language, v.lifecycle FROM content_versions v '
            . 'JOIN content_items i ON i.site_id = v.site_id AND i.content_id = v.content_id AND i.deleted_at IS NULL '
            . 'WHERE v.site_id = :site AND v.content_id IN (:source, :target) '
            . 'AND v.version_no = (SELECT MAX(v2.version_no) FROM content_versions v2 '
            . 'WHERE v2.site_id = v.site_id AND v2.content_id = v.content_id)'
        );
        $query->execute(['site' => $siteId, 'source' => $fromContentId, 'target' => $toContentId]);
        $items = [];
        foreach ($query->fetchAll() as $item) {
            $items[$item['content_id']] = $item;
        }
        if (count($items) !== 2 || !isset($items[$fromContentId], $items[$toContentId])) {
            throw new InvalidArgumentException('Quell- oder Zielinhalt wurde nicht gefunden.');
        }
        $source = $items[$fromContentId];
        $target = $items[$toContentId];
        if ($source['role_key'] !== $target['role_key'] || $source['language'] === $target['language']
            || !in_array($source['lifecycle'], ['draft', 'published'], true)
            || !in_array($target['lifecycle'], ['draft', 'published'], true)
            || preg_match('/\A[a-z]{2}(?:-[A-Z]{2})?\z/D', $source['language']) !== 1
            || preg_match('/\A[a-z]{2}(?:-[A-Z]{2})?\z/D', $target['language']) !== 1) {
            throw new InvalidArgumentException('Übersetzungen benötigen aktive Inhalte desselben Typs mit unterschiedlichen gültigen Sprachen.');
        }
        foreach ([[$fromContentId, $toContentId, $target['language']],
            [$toContentId, $fromContentId, $source['language']]] as [$id, $otherId, $otherLanguage]) {
            foreach (splitTranslationRelations($database, $siteId, $id) as $relation) {
                if ($relation['other_id'] === $otherId) {
                    throw new InvalidArgumentException('Diese Übersetzungsbeziehung ist bereits vorhanden.');
                }
                if ($relation['deleted_at'] === null && $relation['language'] === $otherLanguage) {
                    throw new InvalidArgumentException('Für diese Sprache besteht bereits eine Übersetzungsbeziehung.');
                }
            }
        }
        $relationId = bin2hex(random_bytes(16));
        $insert = $database->prepare(
            'INSERT INTO content_relations (site_id, relation_id, from_content_id, to_content_id, '
            . 'relation_type, sort_order, label, created_at) '
            . "VALUES (:site, :relation, :source, :target, 'translation-public', 0, NULL, :created)"
        );
        $insert->execute(['site' => $siteId, 'relation' => $relationId, 'source' => $fromContentId,
            'target' => $toContentId, 'created' => gmdate('Y-m-d\TH:i:s\Z')]);
        $database->exec('COMMIT');
        return $relationId;
    } catch (Throwable $error) {
        $database->exec('ROLLBACK');
        throw $error;
    }
}

function splitAddContentRelation(
    PDO $database,
    string $siteId,
    string $fromContentId,
    string $toContentId,
    string $relationType,
    int $sortOrder,
    string $label
): string {
    if (preg_match('/\A[a-f0-9]{32}\z/D', $fromContentId) !== 1
        || preg_match('/\A[a-f0-9]{32}\z/D', $toContentId) !== 1
        || $fromContentId === $toContentId
        || (!in_array($relationType, ['belongsTo', 'relatedTo'], true)
            && preg_match('/\A[a-z][a-z0-9_-]{0,63}\z/D', $relationType) !== 1)
        || $sortOrder < -100000 || $sortOrder > 100000
        || strlen($label) > 240 || !mb_check_encoding($label, 'UTF-8')) {
        throw new InvalidArgumentException('Die Inhaltsbeziehung ist ungültig.');
    }
    if ($relationType === 'translation-public') {
        if ($sortOrder !== 0 || trim($label) !== '') {
            throw new InvalidArgumentException('Übersetzungsbeziehungen unterstützen keine Reihenfolge oder Bezeichnung.');
        }
        return splitAddTranslationRelation($database, $siteId, $fromContentId, $toContentId);
    }
    $exists = $database->prepare(
        'SELECT COUNT(*) FROM content_items WHERE site_id = :site_id '
        . 'AND content_id IN (:from_id, :to_id) AND deleted_at IS NULL'
    );
    $exists->execute(['site_id' => $siteId, 'from_id' => $fromContentId, 'to_id' => $toContentId]);
    if ((int) $exists->fetchColumn() !== 2) {
        throw new InvalidArgumentException('Quell- oder Zielinhalt wurde nicht gefunden.');
    }
    $duplicate = $database->prepare(
        'SELECT 1 FROM content_relations WHERE site_id = :site_id AND from_content_id = :from_id '
        . 'AND to_content_id = :to_id AND relation_type = :relation_type LIMIT 1'
    );
    $duplicate->execute([
        'site_id' => $siteId,
        'from_id' => $fromContentId,
        'to_id' => $toContentId,
        'relation_type' => $relationType,
    ]);
    if ($duplicate->fetchColumn() !== false) {
        throw new InvalidArgumentException('Diese Beziehung ist bereits vorhanden.');
    }
    $relationId = bin2hex(random_bytes(16));
    $insert = $database->prepare(
        'INSERT INTO content_relations '
        . '(site_id, relation_id, from_content_id, to_content_id, relation_type, sort_order, label, created_at) '
        . 'VALUES (:site_id, :relation_id, :from_id, :to_id, :relation_type, :sort_order, :label, :created_at)'
    );
    $insert->execute([
        'site_id' => $siteId,
        'relation_id' => $relationId,
        'from_id' => $fromContentId,
        'to_id' => $toContentId,
        'relation_type' => $relationType,
        'sort_order' => $sortOrder,
        'label' => trim($label) === '' ? null : trim($label),
        'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
    ]);
    return $relationId;
}

function splitEvidenceLinks(PDO $database, string $siteId, string $contentId, ?int $limit = null, int $offset = 0): array
{
    if (($limit !== null && ($limit < 1 || $limit > 51)) || $offset < 0 || ($limit === null && $offset !== 0)) {
        throw new InvalidArgumentException('Ungültige Seitennavigation.');
    }
    $query = $database->prepare(
        'SELECT e.evidence_id, e.block_id, e.source_content_id, e.relation_type, e.locator, e.review_status, '
        . 'e.reviewed_by, e.reviewed_at, v.title AS source_title, v.slug AS source_slug '
        . 'FROM evidence_links e JOIN content_items i '
        . 'ON i.site_id = e.site_id AND i.content_id = e.source_content_id '
        . 'LEFT JOIN content_versions v ON v.site_id = i.site_id AND v.content_id = i.content_id '
        . 'AND v.version_no = (SELECT MAX(v2.version_no) FROM content_versions v2 '
        . 'WHERE v2.site_id = v.site_id AND v2.content_id = v.content_id) '
        . 'WHERE e.site_id = :site_id AND e.content_id = :content_id AND i.deleted_at IS NULL '
        . 'ORDER BY e.block_id, e.evidence_id'
        . ($limit === null ? '' : ' LIMIT ' . $limit . ' OFFSET ' . $offset)
    );
    $query->execute(['site_id' => $siteId, 'content_id' => $contentId]);
    return $query->fetchAll();
}

function splitAddEvidenceLink(
    PDO $database,
    string $siteId,
    string $contentId,
    string $sourceContentId,
    ?string $blockId,
    string $relationType,
    string $locator
): string {
    if (preg_match('/\A[a-f0-9]{32}\z/D', $contentId) !== 1
        || preg_match('/\A[a-f0-9]{32}\z/D', $sourceContentId) !== 1
        || $contentId === $sourceContentId
        || ($blockId !== null && preg_match('/\A[a-zA-Z0-9._:-]{1,128}\z/D', $blockId) !== 1)
        || preg_match('/\A[a-z][a-z0-9_-]{0,63}\z/D', $relationType) !== 1
        || strlen($locator) > 500 || !mb_check_encoding($locator, 'UTF-8')) {
        throw new InvalidArgumentException('Der Quellenbezug ist ungültig.');
    }
    $exists = $database->prepare(
        'SELECT COUNT(*) FROM content_items WHERE site_id = :site_id '
        . 'AND content_id IN (:content_id, :source_content_id) AND deleted_at IS NULL'
    );
    $exists->execute(['site_id' => $siteId, 'content_id' => $contentId, 'source_content_id' => $sourceContentId]);
    if ((int) $exists->fetchColumn() !== 2) {
        throw new InvalidArgumentException('Inhalt oder Quelle wurde nicht gefunden.');
    }
    $duplicate = $database->prepare(
        'SELECT 1 FROM evidence_links WHERE site_id = :site_id AND content_id = :content_id '
        . 'AND source_content_id = :source_content_id AND relation_type = :relation_type '
        . 'AND block_id IS :block_id AND locator IS :locator LIMIT 1'
    );
    $duplicate->execute([
        'site_id' => $siteId,
        'content_id' => $contentId,
        'source_content_id' => $sourceContentId,
        'relation_type' => $relationType,
        'block_id' => $blockId,
        'locator' => trim($locator) === '' ? null : trim($locator),
    ]);
    if ($duplicate->fetchColumn() !== false) {
        throw new InvalidArgumentException('Dieser Quellenbezug ist bereits vorhanden.');
    }
    $evidenceId = bin2hex(random_bytes(16));
    $insert = $database->prepare(
        'INSERT INTO evidence_links '
        . '(evidence_id, site_id, content_id, block_id, source_content_id, relation_type, locator, review_status) '
        . 'VALUES (:evidence_id, :site_id, :content_id, :block_id, :source_content_id, :relation_type, :locator, :review_status)'
    );
    $insert->execute([
        'evidence_id' => $evidenceId,
        'site_id' => $siteId,
        'content_id' => $contentId,
        'block_id' => $blockId,
        'source_content_id' => $sourceContentId,
        'relation_type' => $relationType,
        'locator' => trim($locator) === '' ? null : trim($locator),
        'review_status' => 'unreviewed',
    ]);
    return $evidenceId;
}

function splitReviewEvidenceLink(PDO $database, string $siteId, string $evidenceId, string $status, string $reviewerId): void
{
    if (preg_match('/\A[a-f0-9]{32}\z/D', $evidenceId) !== 1
        || !in_array($status, ['verified', 'rejected'], true)) {
        throw new InvalidArgumentException('Prüfstatus oder Quellenbezug ist ungültig.');
    }
    $review = $database->prepare(
        'UPDATE evidence_links SET review_status = :review_status, reviewed_by = :reviewed_by, '
        . 'reviewed_at = :reviewed_at WHERE site_id = :site_id AND evidence_id = :evidence_id'
    );
    $review->execute([
        'review_status' => $status,
        'reviewed_by' => $reviewerId,
        'reviewed_at' => gmdate('Y-m-d\TH:i:s\Z'),
        'site_id' => $siteId,
        'evidence_id' => $evidenceId,
    ]);
    if ($review->rowCount() !== 1) {
        throw new InvalidArgumentException('Der Quellenbezug wurde nicht gefunden.');
    }
}

function splitCreateDraft(
    string $title,
    string $slug,
    string $summary,
    string $body,
    string $userId,
    string $roleKey = 'page',
    array $fieldValues = [],
    array $mediaIds = [],
    ?string $eventDate = null,
    ?array $topicIds = null,
    string $bodyFormat = 'plain',
    ?string $coverMediaId = null,
    ?array $childArticleInput = null
): string
{
    $title = trim($title);
    $slug = strtolower(trim($slug));
    $summary = trim($summary);
    if ($title === '' || strlen($title) > 180 || !mb_check_encoding($title, 'UTF-8')
        || preg_match('/\A[a-z][a-z0-9_-]{0,63}\z/D', $roleKey) !== 1
        || preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $slug) !== 1 || strlen($slug) > 100
        || strlen($summary) > 500 || !mb_check_encoding($summary, 'UTF-8')
        || strlen($body) > 200000 || !mb_check_encoding($body, 'UTF-8')
        || !in_array($bodyFormat, ['plain', 'structured'], true)) {
        throw new InvalidArgumentException('Titel, Adresse, Kurztext oder Inhalt ist ungültig oder zu lang.');
    }
    $database = splitContentDatabase();
    $siteId = splitSiteConfig()['site_id'];
    $cms = splitCmsDatabase();
    splitAssertContentActor($cms, $siteId, $userId);
    $exists = $database->prepare('SELECT 1 FROM content_versions WHERE site_id = :site_id AND slug = :slug LIMIT 1');
    $exists->execute(['site_id' => $siteId, 'slug' => $slug]);
    if ($exists->fetchColumn() !== false) {
        throw new InvalidArgumentException('Diese Adresse ist bereits vergeben.');
    }
    $contentId = bin2hex(random_bytes(16));
    $versionId = bin2hex(random_bytes(16));
    $metadata = splitContentMetadata($database, $siteId, $contentId, '{}', $eventDate, $topicIds);
    require_once __DIR__ . '/split-content-templates.php';
    $metadata = splitApplyNewContentTemplate($metadata, $roleKey);
    $childRule = $childArticleInput === null ? null : splitChildArticleInput($childArticleInput);
    if ($childRule !== null) $metadata = splitChildArticleMetadata($metadata, $childRule);
    $now = gmdate('Y-m-d\TH:i:s\Z');
    $auditDetails = ['version_id' => $versionId, 'version_no' => 1];
    splitRecordAudit($cms, $siteId, $userId, 'content.create_requested', 'content', $contentId, $auditDetails, $now);
    $database->beginTransaction();
    try {
        $language = splitSiteConfig()['language'];
        if ($childRule !== null) {
            $parent=splitChildArticleAssertLink($database,$siteId,$contentId,$roleKey,'',$childRule,true);
            $language=$parent['language'];
        }
        $insertItem = $database->prepare(
            'INSERT INTO content_items (site_id, content_id, created_at, created_by) '
            . 'VALUES (:site_id, :content_id, :created_at, :created_by)'
        );
        $insertItem->execute([
            'site_id' => $siteId,
            'content_id' => $contentId,
            'created_at' => $now,
            'created_by' => $userId,
        ]);
        $insertVersion = $database->prepare(
            'INSERT INTO content_versions '
            . '(site_id, version_id, content_id, version_no, role_key, template_key, title, slug, summary, language, '
            . 'body_format, body_json, metadata_json, lifecycle, schema_version, created_by, created_at) '
            . 'VALUES (:site_id, :version_id, :content_id, 1, :role_key, :template_key, :title, :slug, :summary, '
            . ':language, :body_format, :body_json, :metadata_json, :lifecycle, 1, :created_by, :created_at)'
        );
        $insertVersion->execute([
            'site_id' => $siteId,
            'version_id' => $versionId,
            'content_id' => $contentId,
            'role_key' => $roleKey,
            'template_key' => 'default',
            'title' => $title,
            'slug' => $slug,
            'summary' => $summary === '' ? null : $summary,
            'language' => $language,
            'body_format' => $bodyFormat,
            'body_json' => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'metadata_json' => $metadata,
            'lifecycle' => 'draft',
            'created_by' => $userId,
            'created_at' => $now,
        ]);
        splitStoreContentFieldValues($database, $siteId, $contentId, $versionId, $roleKey, $fieldValues);
        splitSaveContentMediaUsages($database, $siteId, $contentId, $versionId, $mediaIds);
        if ($coverMediaId !== null) {
            splitSetContentCover($database, $siteId, $contentId, $versionId, $coverMediaId);
        }
        $database->commit();
    } catch (Throwable $exception) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        throw $exception;
    }
    splitRecordAudit($cms, $siteId, $userId, 'content.created', 'content', $contentId, $auditDetails, gmdate('Y-m-d\TH:i:s\Z'));
    return $contentId;
}

function splitUpdateDraft(
    string $contentId,
    int $expectedVersionNo,
    string $title,
    string $slug,
    string $summary,
    string $body,
    string $userId,
    ?array $fieldValues = null,
    ?array $mediaIds = null,
    bool $resolveLegacyMerge = false,
    ?string $eventDate = null,
    ?array $topicIds = null,
    ?string $bodyFormat = null,
    ?string $coverMediaId = null
): int {
    if (preg_match('/\A[a-f0-9]{32}\z/D', $contentId) !== 1 || $expectedVersionNo < 1) {
        throw new InvalidArgumentException('Der Inhaltsbezeichner oder die erwartete Fassung ist ungültig.');
    }
    $title = trim($title);
    $slug = strtolower(trim($slug));
    $summary = trim($summary);
    if ($title === '' || strlen($title) > 180 || !mb_check_encoding($title, 'UTF-8')
        || preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $slug) !== 1 || strlen($slug) > 100
        || strlen($summary) > 500 || !mb_check_encoding($summary, 'UTF-8')
        || strlen($body) > 200000 || !mb_check_encoding($body, 'UTF-8')
        || ($bodyFormat !== null && !in_array($bodyFormat, ['plain', 'structured'], true))) {
        throw new InvalidArgumentException('Titel, Adresse, Kurztext oder Inhalt ist ungültig oder zu lang.');
    }

    $database = splitContentDatabase();
    $siteId = splitSiteConfig()['site_id'];
    $cms = splitCmsDatabase();
    splitAssertContentActor($cms, $siteId, $userId);
    $query = $database->prepare(
        'SELECT v.version_id, v.version_no, v.role_key, v.template_key, v.language, v.body_format, v.body_json, '
        . 'v.metadata_json, v.slug, v.schema_version, '
        . 'v.lifecycle, i.deleted_at FROM content_versions v '
        . 'JOIN content_items i ON i.site_id = v.site_id AND i.content_id = v.content_id '
        . 'WHERE v.site_id = :site_id AND v.content_id = :content_id '
        . 'ORDER BY v.version_no DESC LIMIT 1'
    );
    $query->execute(['site_id' => $siteId, 'content_id' => $contentId]);
    $latest = $query->fetch();
    if (!is_array($latest) || $latest['deleted_at'] !== null
        || !in_array($latest['lifecycle'], ['draft', 'published'], true)) {
        throw new InvalidArgumentException('Der Inhalt wurde nicht gefunden oder kann nicht bearbeitet werden.');
    }
    if ((int) $latest['version_no'] !== $expectedVersionNo) {
        throw new InvalidArgumentException('Der Inhalt wurde zwischenzeitlich geändert. Bitte neu laden.');
    }
    $metadata = splitContentMetadata($database, $siteId, $contentId, $latest['metadata_json'], $eventDate, $topicIds);
    splitEditableBody($latest['body_json']);
    require_once __DIR__ . '/split-compatibility-presentation.php';
    splitCompatibilityAssertContent($contentId, $body);

    $slugQuery = $database->prepare(
        'SELECT 1 FROM content_versions WHERE site_id = :site_id AND slug = :slug '
        . 'AND content_id <> :content_id LIMIT 1'
    );
    $slugQuery->execute(['site_id' => $siteId, 'slug' => $slug, 'content_id' => $contentId]);
    if ($slug !== $latest['slug'] && $slugQuery->fetchColumn() !== false) {
        throw new InvalidArgumentException('Diese Adresse ist bereits vergeben.');
    }

    $versionNo = $expectedVersionNo + 1;
    $versionId = bin2hex(random_bytes(16));
    $now = gmdate('Y-m-d\TH:i:s\Z');
    $auditDetails = ['version_id' => $versionId, 'version_no' => $versionNo, 'base_version_id' => $latest['version_id']];
    if ($resolveLegacyMerge) {
        $auditDetails['legacy_merge_resolved'] = true;
    }
    splitRecordAudit($cms, $siteId, $userId, 'content.update_requested', 'content', $contentId, $auditDetails, $now);
    $database->beginTransaction();
    try {
        $insertVersion = $database->prepare(
            'INSERT INTO content_versions '
            . '(site_id, version_id, content_id, version_no, role_key, template_key, title, slug, summary, language, '
            . 'body_format, body_json, metadata_json, lifecycle, schema_version, created_by, created_at) '
            . 'VALUES (:site_id, :version_id, :content_id, :version_no, :role_key, :template_key, :title, :slug, '
            . ':summary, :language, :body_format, :body_json, :metadata_json, :lifecycle, :schema_version, '
            . ':created_by, :created_at)'
        );
        $insertVersion->execute([
            'site_id' => $siteId,
            'version_id' => $versionId,
            'content_id' => $contentId,
            'version_no' => $versionNo,
            'role_key' => $latest['role_key'],
            'template_key' => $latest['template_key'],
            'title' => $title,
            'slug' => $slug,
            'summary' => $summary === '' ? null : $summary,
            'language' => $latest['language'],
            'body_format' => $bodyFormat ?? $latest['body_format'],
            'body_json' => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'metadata_json' => $metadata,
            'lifecycle' => 'draft',
            'schema_version' => (int) $latest['schema_version'],
            'created_by' => $userId,
            'created_at' => $now,
        ]);
        $newVersionId = $versionId;
        if ($fieldValues === null) {
            splitCopyContentFieldValues($database, $siteId, $latest['version_id'], $newVersionId);
        } else {
            splitStoreContentFieldValues(
                $database,
                $siteId,
                $contentId,
                $newVersionId,
                $latest['role_key'],
                $fieldValues,
                $latest['version_id']
            );
        }
        if ($mediaIds === null) {
            splitCopyContentMediaUsages($database, $siteId, $contentId, $latest['version_id'], $newVersionId);
        } else {
            splitSaveContentMediaUsages($database, $siteId, $contentId, $newVersionId, $mediaIds);
            if ($coverMediaId === null) {
                splitPreserveContentCovers($database, $siteId, $contentId, $latest['version_id'], $newVersionId);
            }
        }
        if ($coverMediaId !== null) {
            splitSetContentCover($database, $siteId, $contentId, $newVersionId, $coverMediaId);
        }
        if ($resolveLegacyMerge) {
            $resolve = $database->prepare(
                "UPDATE content_working_drafts SET resolution_status = 'merge-resolved' "
                . "WHERE site_id = :site AND content_id = :content AND resolution_status = 'merge-review'"
            );
            $resolve->execute(['site' => $siteId, 'content' => $contentId]);
            if ($resolve->rowCount() !== 1) {
                throw new InvalidArgumentException('Der Altentwurf muss nicht mehr abgeglichen werden. Bitte neu laden.');
            }
        }
        $database->commit();
    } catch (Throwable $exception) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        throw $exception;
    }
    splitRecordAudit($cms, $siteId, $userId, 'content.updated', 'content', $contentId, $auditDetails, gmdate('Y-m-d\TH:i:s\Z'));
    return $versionNo;
}

function splitRestoreVersionAsDraft(
    string $contentId,
    string $sourceVersionId,
    int $expectedLatestVersionNo,
    string $userId
): int {
    if (preg_match('/\A[a-f0-9]{32}\z/D', $contentId) !== 1
        || preg_match('/\A[a-f0-9]{32}\z/D', $sourceVersionId) !== 1
        || $expectedLatestVersionNo < 1) {
        throw new InvalidArgumentException('Inhalts- oder Fassungskennung ist ungültig.');
    }

    $database = splitContentDatabase();
    $siteId = splitSiteConfig()['site_id'];
    $cms = splitCmsDatabase();
    splitAssertContentActor($cms, $siteId, $userId);
    $latestQuery = $database->prepare(
        'SELECT v.version_no, v.lifecycle, v.slug, i.deleted_at FROM content_versions v '
        . 'JOIN content_items i ON i.site_id = v.site_id AND i.content_id = v.content_id '
        . 'WHERE v.site_id = :site_id AND v.content_id = :content_id '
        . 'ORDER BY v.version_no DESC LIMIT 1'
    );
    $latestQuery->execute(['site_id' => $siteId, 'content_id' => $contentId]);
    $latest = $latestQuery->fetch();
    if (!is_array($latest) || $latest['deleted_at'] !== null
        || !in_array($latest['lifecycle'], ['draft', 'published', 'archived'], true)) {
        throw new InvalidArgumentException('Der Inhalt wurde nicht gefunden oder kann nicht wiederhergestellt werden.');
    }
    if ((int) $latest['version_no'] !== $expectedLatestVersionNo) {
        throw new InvalidArgumentException('Der Inhalt wurde zwischenzeitlich geändert. Bitte neu laden.');
    }

    $sourceQuery = $database->prepare(
        'SELECT version_no, role_key, template_key, title, slug, summary, language, body_format, body_json, '
        . 'metadata_json, schema_version FROM content_versions '
        . 'WHERE site_id = :site_id AND content_id = :content_id AND version_id = :version_id'
    );
    $sourceQuery->execute([
        'site_id' => $siteId,
        'content_id' => $contentId,
        'version_id' => $sourceVersionId,
    ]);
    $source = $sourceQuery->fetch();
    if (!is_array($source)) {
        throw new InvalidArgumentException('Die wiederherzustellende Fassung wurde nicht gefunden.');
    }
    $slugQuery = $database->prepare(
        'SELECT 1 FROM content_versions WHERE site_id = :site_id AND slug = :slug '
        . 'AND content_id <> :content_id LIMIT 1'
    );
    $slugQuery->execute(['site_id' => $siteId, 'slug' => $source['slug'], 'content_id' => $contentId]);
    if ($source['slug'] !== $latest['slug'] && $slugQuery->fetchColumn() !== false) {
        throw new InvalidArgumentException('Die frühere Adresse ist inzwischen einem anderen Inhalt zugeordnet.');
    }

    $versionNo = $expectedLatestVersionNo + 1;
    $versionId = bin2hex(random_bytes(16));
    $auditDetails = ['version_id' => $versionId, 'version_no' => $versionNo, 'source_version_id' => $sourceVersionId];
    splitRecordAudit($cms, $siteId, $userId, 'content.restore_requested', 'content', $contentId, $auditDetails, gmdate('Y-m-d\TH:i:s\Z'));
    $database->beginTransaction();
    try {
        $restoredRule=splitChildArticlePublicRule($source['metadata_json']);
        splitChildArticleAssertLink($database,$siteId,$contentId,$source['role_key'],$source['language'],$restoredRule,false);
        $insertVersion = $database->prepare(
            'INSERT INTO content_versions '
            . '(site_id, version_id, content_id, version_no, role_key, template_key, title, slug, summary, language, '
            . 'body_format, body_json, metadata_json, lifecycle, schema_version, created_by, created_at) '
            . 'VALUES (:site_id, :version_id, :content_id, :version_no, :role_key, :template_key, :title, :slug, '
            . ':summary, :language, :body_format, :body_json, :metadata_json, :lifecycle, :schema_version, '
            . ':created_by, :created_at)'
        );
        $insertVersion->execute([
            'site_id' => $siteId,
            'version_id' => $versionId,
            'content_id' => $contentId,
            'version_no' => $versionNo,
            'role_key' => $source['role_key'],
            'template_key' => $source['template_key'],
            'title' => $source['title'],
            'slug' => $source['slug'],
            'summary' => $source['summary'],
            'language' => $source['language'],
            'body_format' => $source['body_format'],
            'body_json' => $source['body_json'],
            'metadata_json' => $source['metadata_json'],
            'lifecycle' => 'draft',
            'schema_version' => (int) $source['schema_version'],
            'created_by' => $userId,
            'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
        ]);
        splitCopyContentFieldValues($database, $siteId, $sourceVersionId, $versionId);
        if ($latest['lifecycle'] === 'archived') {
            splitCopyContentMediaUsagesExactly($database, $siteId, $contentId, $sourceVersionId, $versionId);
        } else {
            splitCopyContentMediaUsages($database, $siteId, $contentId, $sourceVersionId, $versionId);
        }
        $database->commit();
    } catch (Throwable $exception) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        throw $exception;
    }
    splitRecordAudit($cms, $siteId, $userId, 'content.restored_as_draft', 'content', $contentId, $auditDetails, gmdate('Y-m-d\TH:i:s\Z'));
    return $versionNo;
}

function splitAssertPublishedFieldRules(PDO $database, string $siteId, string $roleKey, string $versionId): void
{
    $query = $database->prepare(
        'SELECT d.label, d.sensitive, d.value_type, d.validation_rules_json, f.value_status, f.value_json '
        . 'FROM content_field_definitions d LEFT JOIN content_field_values f '
        . 'ON f.site_id = d.site_id AND f.field_key = d.field_key AND f.version_id = :version '
        . 'WHERE d.site_id = :site AND d.role_key = :role ORDER BY d.field_key'
    );
    $query->execute(['version' => $versionId, 'site' => $siteId, 'role' => $roleKey]);
    foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $field) {
        $rules = splitFieldRules($field['value_type'], $field['validation_rules_json']);
        if ($rules === [] || $field['value_status'] === null || $field['value_status'] === 'missing') {
            continue;
        }
        if ($field['value_status'] !== 'provided' || !is_string($field['value_json'])) {
            throw new SplitRuntimeException('Ein gespeicherter Feldwert ist ungültig.');
        }
        $value = json_decode($field['value_json'], true, 32, JSON_THROW_ON_ERROR);
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            throw new SplitRuntimeException('Ein gespeicherter Feldwert ist ungültig.');
        }
        try {
            if ($field['value_type'] === 'date') {
                splitAssertFieldDate($value, $rules);
            } else {
                splitAssertFieldTextLength($value, $rules);
            }
        } catch (InvalidArgumentException $exception) {
            $label = $field['sensitive'] ? 'Vertrauliches Feld (Admin)' : $field['label'];
            throw new InvalidArgumentException('Feld ' . $label . ': ' . $exception->getMessage(), 0, $exception);
        }
    }
}

function splitPublishDraft(string $contentId, string $userId, int $expectedVersionNo, ?string $scheduledAt = null): void
{
    if (preg_match('/\A[a-f0-9]{32}\z/D', $contentId) !== 1 || $expectedVersionNo < 1) {
        throw new InvalidArgumentException('Der Inhaltsbezeichner oder die Fassung ist ungültig.');
    }
    $database = splitContentDatabase();
    $siteId = splitSiteConfig()['site_id'];
    $cms = splitCmsDatabase();
    splitAssertContentActor($cms, $siteId, $userId);
    if ($scheduledAt !== null) {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $scheduledAt, new DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d\TH:i:s\Z') !== $scheduledAt
            || (int) $date->format('Y') > 9998
            || $date->getTimestamp() <= time() + 60) {
            throw new InvalidArgumentException('Der Veröffentlichungstermin muss mehr als eine Minute in der Zukunft liegen.');
        }
    }
    $reviewRequired = splitSiteConfig()['require_review_before_publish'];
    if ($reviewRequired) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'split-editorial-workflow.php';
        splitWorkflowAttachForPublication($database);
    }
    $database->beginTransaction();
    try {
        $query = $database->prepare(
            'SELECT v.version_id, v.version_no, v.role_key, v.template_key, v.title, v.slug, v.summary, '
            . 'v.language, v.body_format, v.body_json, v.metadata_json, v.schema_version, v.lifecycle, v.created_by '
            . 'FROM content_versions v JOIN content_items i ON i.site_id = v.site_id '
            . 'AND i.content_id = v.content_id WHERE v.site_id = :site_id AND v.content_id = :content_id '
            . 'AND i.deleted_at IS NULL ORDER BY v.version_no DESC LIMIT 1'
        );
        $query->execute(['site_id' => $siteId, 'content_id' => $contentId]);
        $latest = $query->fetch();
        $query->closeCursor();
        if (!is_array($latest) || $latest['lifecycle'] !== 'draft') {
            throw new InvalidArgumentException('Der Entwurf wurde nicht gefunden.');
        }
        if ((int) $latest['version_no'] !== $expectedVersionNo) {
            throw new InvalidArgumentException('Der Entwurf wurde zwischenzeitlich geändert. Bitte neu laden.');
        }
        if ($reviewRequired) {
            $review = $database->prepare('SELECT version_id, status, requested_by, decided_by FROM editorial_workflow.review_requests '
                . 'WHERE site_id = :site AND content_id = :content ORDER BY request_order DESC LIMIT 1');
            $review->execute(['site' => $siteId, 'content' => $contentId]);
            $decision = $review->fetch();
            $review->closeCursor();
            if (!is_array($decision) || $decision['version_id'] !== $latest['version_id']
                || $decision['status'] !== 'approved') {
                throw new InvalidArgumentException('Vor der Veröffentlichung muss die aktuelle Fassung freigegeben werden.');
            }
            if (splitSiteConfig()['require_separate_reviewer']
                && (!is_string($latest['created_by']) || $latest['created_by'] === ''
                    || !is_string($decision['decided_by']) || $decision['decided_by'] === ''
                    || $decision['decided_by'] === $decision['requested_by']
                    || $decision['decided_by'] === $latest['created_by'])) {
                throw new InvalidArgumentException('Die Freigabe muss durch eine andere Person als Erstellung und Prüfanfrage erfolgen.');
            }
        }
        if (!is_string($latest['slug']) || strlen($latest['slug']) > 100
            || preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $latest['slug']) !== 1) {
            throw new InvalidArgumentException('Vor der Veröffentlichung muss eine gültige Adresse festgelegt werden.');
        }
        $childRule=splitChildArticlePublicRule($latest['metadata_json']);
        splitChildArticleAssertLink($database,$siteId,$contentId,$latest['role_key'],$latest['language'],$childRule,false);
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'split-release-check.php';
        splitAssertReleaseText($latest);
        require_once __DIR__ . '/split-compatibility-presentation.php';
        splitCompatibilityAssertContent($contentId, splitEditableBody($latest['body_json']));
        splitAssertPublishedFieldRules($database, $siteId, $latest['role_key'], $latest['version_id']);
        if (splitSiteConfig()['require_complete_fields_before_publish']) {
            $required = splitMissingRequiredFieldQuery($database);
            $required->execute(['version' => $latest['version_id'], 'site' => $siteId, 'role' => $latest['role_key']]);
            $missing = splitMissingRequiredFieldLabels($required->fetchAll(PDO::FETCH_ASSOC));
            $required->closeCursor();
            if ($missing !== []) {
                throw new InvalidArgumentException('Vor der Veröffentlichung oder Planung fehlen Pflichtfelder: '
                    . implode(', ', $missing) . '.');
            }
        }
        $versionId = bin2hex(random_bytes(16));
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $auditDetails = [
            'version_id' => $versionId, 'version_no' => (int) $latest['version_no'] + 1,
            'draft_version_id' => $latest['version_id'],
        ];
        if ($scheduledAt !== null) {
            $auditDetails['scheduled_at'] = $scheduledAt;
        }
        splitRecordAudit($cms, $siteId, $userId, $scheduledAt === null ? 'content.publish_requested' : 'content.schedule_requested',
            'content', $contentId, $auditDetails, $now);
        $pending = $database->prepare(
            'SELECT 1 FROM content_publications p JOIN content_versions v '
            . 'ON v.site_id = p.site_id AND v.version_id = p.version_id AND v.content_id = p.content_id '
            . 'JOIN content_items i ON i.site_id = p.site_id AND i.content_id = p.content_id '
            . 'WHERE p.site_id = :site AND i.deleted_at IS NULL AND v.lifecycle = :published '
            . 'AND p.published_at IS NULL AND p.scheduled_at > :now '
            . 'AND (p.expires_at IS NULL OR p.expires_at > p.scheduled_at) '
            . 'AND (p.content_id = :content OR v.slug = :slug) LIMIT 1'
        );
        $pending->execute(['site' => $siteId, 'published' => 'published', 'now' => $now,
            'content' => $contentId, 'slug' => $latest['slug']]);
        if ($pending->fetchColumn() !== false) {
            throw new InvalidArgumentException('Für diesen Inhalt oder diese Adresse ist bereits eine Veröffentlichung geplant.');
        }
        $slugQuery = $database->prepare(
            'SELECT 1 FROM content_publications p '
            . 'JOIN content_versions v ON v.site_id = p.site_id AND v.version_id = p.version_id '
            . 'AND v.content_id = p.content_id '
            . 'JOIN content_items i ON i.site_id = p.site_id AND i.content_id = p.content_id '
            . 'AND i.deleted_at IS NULL '
            . 'WHERE p.site_id = :site AND p.content_id <> :content AND v.slug = :slug '
            . "AND v.lifecycle = 'published' AND COALESCE(p.published_at, p.scheduled_at) <= :now "
            . 'AND (p.expires_at IS NULL OR p.expires_at > :expiry) '
            . 'AND p.version_id = (SELECT p2.version_id FROM content_publications p2 '
            . 'JOIN content_versions v2 ON v2.site_id = p2.site_id AND v2.version_id = p2.version_id '
            . 'AND v2.content_id = p2.content_id WHERE p2.site_id = p.site_id AND p2.content_id = p.content_id '
            . "AND v2.lifecycle = 'published' AND COALESCE(p2.published_at, p2.scheduled_at) <= :inner_now "
            . 'AND (p2.expires_at IS NULL OR p2.expires_at > :inner_expiry) '
            . 'ORDER BY COALESCE(p2.published_at, p2.scheduled_at) DESC, v2.version_no DESC LIMIT 1) LIMIT 1'
        );
        $slugQuery->execute([
            'site' => $siteId, 'content' => $contentId, 'slug' => $latest['slug'],
            'now' => $now, 'expiry' => $now, 'inner_now' => $now, 'inner_expiry' => $now,
        ]);
        if ($slugQuery->fetchColumn() !== false) {
            throw new InvalidArgumentException('Diese Adresse wird bereits von einem anderen veröffentlichten Inhalt verwendet.');
        }
        $insertVersion = $database->prepare(
            'INSERT INTO content_versions '
            . '(site_id, version_id, content_id, version_no, role_key, template_key, title, slug, summary, language, '
            . 'body_format, body_json, metadata_json, lifecycle, schema_version, created_by, created_at) '
            . 'VALUES (:site_id, :version_id, :content_id, :version_no, :role_key, :template_key, :title, :slug, '
            . ':summary, :language, :body_format, :body_json, :metadata_json, :lifecycle, :schema_version, '
            . ':created_by, :created_at)'
        );
        $insertVersion->execute([
            'site_id' => $siteId,
            'version_id' => $versionId,
            'content_id' => $contentId,
            'version_no' => (int) $latest['version_no'] + 1,
            'role_key' => $latest['role_key'],
            'template_key' => $latest['template_key'],
            'title' => $latest['title'],
            'slug' => $latest['slug'],
            'summary' => $latest['summary'],
            'language' => $latest['language'],
            'body_format' => $latest['body_format'],
            'body_json' => $latest['body_json'],
            'metadata_json' => $latest['metadata_json'],
            'lifecycle' => 'published',
            'schema_version' => (int) $latest['schema_version'],
            'created_by' => $userId,
            'created_at' => $now,
        ]);
        $publication = $database->prepare(
            'INSERT INTO content_publications (site_id, content_id, version_id, published_at, scheduled_at, route) '
            . 'VALUES (:site_id, :content_id, :version_id, :published_at, :scheduled_at, :route)'
        );
        $publication->execute([
            'site_id' => $siteId,
            'content_id' => $contentId,
            'version_id' => $versionId,
            'published_at' => $scheduledAt === null ? $now : null,
            'scheduled_at' => $scheduledAt,
            'route' => '/' . $latest['slug'],
        ]);
        splitCopyContentFieldValues($database, $siteId, $latest['version_id'], $versionId);
        splitCopyContentMediaUsagesExactly($database, $siteId, $contentId, $latest['version_id'], $versionId);
        $database->commit();
    } catch (Throwable $exception) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        throw $exception;
    }
    splitRecordAudit($cms, $siteId, $userId, $scheduledAt === null ? 'content.published' : 'content.scheduled',
        'content', $contentId, $auditDetails, gmdate('Y-m-d\TH:i:s\Z'));
}

function splitCancelScheduledPublication(string $contentId, string $versionId, string $scheduledAt, string $userId): void
{
    if (preg_match('/\A[a-f0-9]{32}\z/D', $contentId) !== 1
        || preg_match('/\A[a-f0-9]{32}\z/D', $versionId) !== 1
        || preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z\z/D', $scheduledAt) !== 1) {
        throw new InvalidArgumentException('Inhalts- oder Fassungskennung ist ungültig.');
    }
    $siteId = splitSiteConfig()['site_id'];
    $cms = splitCmsDatabase();
    splitAssertContentActor($cms, $siteId, $userId);
    $admin = $cms->prepare(
        "SELECT 1 FROM cms_user_roles WHERE site_id = :site AND user_id = :actor AND role_key = 'admin'"
    );
    $admin->execute(['site' => $siteId, 'actor' => $userId]);
    $isAdmin = $admin->fetchColumn() !== false;
    $database = splitContentDatabase();
    $database->beginTransaction();
    try {
        $query = $database->prepare(
            'SELECT v.created_by FROM content_publications p JOIN content_versions v '
            . 'ON v.site_id = p.site_id AND v.content_id = p.content_id AND v.version_id = p.version_id '
            . 'JOIN content_items i ON i.site_id = p.site_id AND i.content_id = p.content_id '
            . 'WHERE p.site_id = :site AND p.content_id = :content AND p.version_id = :version '
            . 'AND p.published_at IS NULL AND p.scheduled_at = :scheduled AND p.scheduled_at > :cutoff '
            . "AND v.lifecycle = 'published' AND i.deleted_at IS NULL"
        );
        $parameters = ['site' => $siteId, 'content' => $contentId, 'version' => $versionId,
            'scheduled' => $scheduledAt, 'cutoff' => gmdate('Y-m-d\TH:i:s\Z', time() + 60)];
        $query->execute($parameters);
        $entry = $query->fetch();
        $query->closeCursor();
        if (!is_array($entry) || (!$isAdmin && $entry['created_by'] !== $userId)) {
            throw new InvalidArgumentException('Der Termin ist nicht verfügbar, hat sich geändert oder beginnt in höchstens einer Minute.');
        }
        $details = ['version_id' => $versionId, 'scheduled_at' => $scheduledAt];
        splitRecordAudit($cms, $siteId, $userId, 'content.cancel_schedule_requested', 'content', $contentId,
            $details, gmdate('Y-m-d\TH:i:s\Z'));
        $delete = $database->prepare(
            'DELETE FROM content_publications WHERE site_id = :site AND content_id = :content '
            . 'AND version_id = :version AND published_at IS NULL AND scheduled_at = :scheduled AND scheduled_at > :cutoff'
        );
        $delete->execute($parameters);
        if ($delete->rowCount() !== 1) {
            throw new InvalidArgumentException('Der Termin wurde zwischenzeitlich geändert.');
        }
        $update = $database->prepare(
            "UPDATE content_versions SET lifecycle = 'draft' WHERE site_id = :site AND content_id = :content "
            . "AND version_id = :version AND lifecycle = 'published'"
        );
        $update->execute(['site' => $siteId, 'content' => $contentId, 'version' => $versionId]);
        if ($update->rowCount() !== 1) {
            throw new SplitRuntimeException('Die geplante Fassung konnte nicht zurückgenommen werden.');
        }
        $database->commit();
    } catch (Throwable $exception) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        throw $exception;
    }
    splitRecordAudit($cms, $siteId, $userId, 'content.schedule_cancelled', 'content', $contentId,
        $details, gmdate('Y-m-d\TH:i:s\Z'));
}

function splitHttpError(Throwable $error): never
{
    error_log('Split CMS request failed: ' . get_class($error) . ': ' . $error->getMessage());
    http_response_code(503);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('Die Website ist vorübergehend nicht verfügbar.');
}
