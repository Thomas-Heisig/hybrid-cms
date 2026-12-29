<?php
declare(strict_types=1);

function splitCompareContentVersions(
    PDO $database,
    string $siteId,
    string $contentId,
    string $beforeId,
    string $afterId,
    bool $includeSensitive = false
): array {
    foreach ([$contentId, $beforeId, $afterId] as $id) {
        if (preg_match('/\A[a-f0-9]{32}\z/D', $id) !== 1) {
            throw new InvalidArgumentException('Ungültige Inhalts- oder Fassungskennung.');
        }
    }
    $query = $database->prepare(
        'SELECT v.version_no, v.title, v.slug, v.summary, v.role_key, v.language, v.body_format, v.body_json, v.metadata_json '
        . 'FROM content_versions v JOIN content_items i ON i.site_id = v.site_id AND i.content_id = v.content_id '
        . 'WHERE v.site_id = :site_id AND v.content_id = :content_id AND v.version_id = :version_id '
        . 'AND i.deleted_at IS NULL'
    );
    $versions = [];
    foreach ([$beforeId, $afterId] as $versionId) {
        $query->execute(['site_id' => $siteId, 'content_id' => $contentId, 'version_id' => $versionId]);
        $version = $query->fetch();
        if (!is_array($version)) {
            throw new InvalidArgumentException('Die Fassung gehört nicht zu diesem Inhalt oder wurde nicht gefunden.');
        }
        $versions[] = $version;
    }
    $labels = [
        'title' => 'Titel', 'slug' => 'Adresse', 'summary' => 'Kurztext',
        'role_key' => 'Inhaltstyp', 'language' => 'Sprache', 'body_format' => 'Textformat', 'body_json' => 'Text',
    ];
    $changes = [];
    foreach ($labels as $field => $label) {
        $before = $versions[0][$field] ?? '';
        $after = $versions[1][$field] ?? '';
        if ($field === 'body_json') {
            $before = splitPlainBody($before, 200000);
            $after = splitPlainBody($after, 200000);
        }
        if ($before !== $after) {
            $changes[] = ['label' => $label, 'before' => $before, 'after' => $after];
        }
    }
    $layoutBefore = splitContentLayoutPublic($versions[0]['metadata_json']);
    $layoutAfter = splitContentLayoutPublic($versions[1]['metadata_json']);
    if ($layoutBefore !== $layoutAfter) {
        $changes[] = ['label' => 'Seitendarstellung',
            'before' => json_encode($layoutBefore, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR),
            'after' => json_encode($layoutAfter, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)];
    }
    require_once __DIR__ . '/split-child-content.php';
    $parentBefore=splitChildArticlePublicRule($versions[0]['metadata_json']);
    $parentAfter=splitChildArticlePublicRule($versions[1]['metadata_json']);
    if($parentBefore!==$parentAfter)$changes[]=['label'=>'Haupt-/Kindartikel','before'=>json_encode($parentBefore,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR),'after'=>json_encode($parentAfter,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)];
    $fieldQuery = $database->prepare(
        'SELECT f.field_key, f.value_json, f.value_status, f.source_content_id, d.label, d.sensitive '
        . 'FROM content_field_values f LEFT JOIN content_field_definitions d '
        . 'ON d.site_id = f.site_id AND d.role_key = :role AND d.field_key = f.field_key '
        . 'WHERE f.site_id = :site AND f.version_id = :version ORDER BY f.field_key'
    );
    $fields = [];
    foreach ([$beforeId, $afterId] as $index => $versionId) {
        $fieldQuery->execute(['role' => $versions[$index]['role_key'], 'site' => $siteId, 'version' => $versionId]);
        $fields[$index] = [];
        foreach ($fieldQuery->fetchAll() as $row) {
            $fields[$index][$row['field_key']] = $row;
        }
    }
    $fieldKeys = array_unique(array_merge(array_keys($fields[0]), array_keys($fields[1])));
    sort($fieldKeys);
    foreach ($fieldKeys as $fieldKey) {
        $before = $fields[0][$fieldKey] ?? null;
        $after = $fields[1][$fieldKey] ?? null;
        if (!$includeSensitive
            && (($before !== null && ($before['sensitive'] === null || (int) $before['sensitive'] !== 0))
                || ($after !== null && ($after['sensitive'] === null || (int) $after['sensitive'] !== 0)))) {
            continue;
        }
        $describe = static function (?array $field): string {
            if ($field === null) {
                return '(nicht vorhanden)';
            }
            return 'Status: ' . $field['value_status'] . "\nWert: " . $field['value_json']
                . ($field['source_content_id'] === null ? '' : "\nQuelle: " . $field['source_content_id']);
        };
        $beforeText = $describe($before);
        $afterText = $describe($after);
        if ($beforeText !== $afterText) {
            $label = $after['label'] ?? $before['label'] ?? $fieldKey;
            $changes[] = ['label' => 'Feld: ' . $label . ' (' . $fieldKey . ')',
                'before' => $beforeText, 'after' => $afterText];
        }
    }
    $mediaQuery = $database->prepare(
        'SELECT media_id, usage_role, block_id, sort_order FROM content_media_usages '
        . 'WHERE site_id = :site AND content_id = :content AND version_id = :version '
        . 'ORDER BY sort_order, media_id, usage_role, block_id'
    );
    $media = [];
    foreach ([$beforeId, $afterId] as $versionId) {
        $mediaQuery->execute(['site' => $siteId, 'content' => $contentId, 'version' => $versionId]);
        $media[] = json_encode($mediaQuery->fetchAll(), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
    }
    if ($media[0] !== $media[1]) {
        $changes[] = ['label' => 'Medienverknüpfungen', 'before' => $media[0], 'after' => $media[1]];
    }
    return [
        'before_version' => (int) $versions[0]['version_no'],
        'after_version' => (int) $versions[1]['version_no'],
        'changes' => $changes,
    ];
}
