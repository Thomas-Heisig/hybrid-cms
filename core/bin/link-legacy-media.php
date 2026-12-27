<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('Dieses Werkzeug darf nur über die Kommandozeile ausgeführt werden.');
}

$root = isset($argv[1]) ? realpath($argv[1]) : false;
$backup = isset($argv[2]) ? realpath($argv[2]) : false;
$mode = $argv[3] ?? null;
if (count($argv) !== 4 || $root === false || !is_dir($root) || is_link($argv[1])
    || $backup === false || !is_file($backup) || is_link($argv[2])
    || !str_starts_with(strtolower($backup), strtolower(rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR))
    || !in_array($mode, ['--dry-run', '--apply'], true)) {
    fwrite(STDERR, "Aufruf: php core/bin/link-legacy-media.php <Instanz-Root> <backup.json> --dry-run|--apply\n");
    exit(2);
}

$previousRoot = getenv('CMS_INSTANCE_ROOT');
putenv('CMS_INSTANCE_ROOT=' . $root);
require_once __DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-runtime.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-format.php';

try {
    $site = splitSiteInstance();
    $bytes = file_get_contents($backup, false, null, 0, 67108865);
    if ($bytes === false || strlen($bytes) > 67108864) {
        throw new RuntimeException('Die Legacy-Sicherung ist nicht lesbar oder überschreitet 64 MiB.');
    }
    $hash = hash('sha256', $bytes);
    $data = json_decode($bytes, true, 512, JSON_THROW_ON_ERROR);
    $versions = $data['data']['structured_versions'] ?? null;
    $classicVersions = $data['data']['versions'] ?? null;
    $currentContent = $data['data']['structured_content'] ?? null;
    $legacyMediaRows = $data['data']['media_state']['items'] ?? null;
    if (!is_array($versions) || !array_is_list($versions)
        || !is_array($classicVersions) || !array_is_list($classicVersions)
        || !is_array($currentContent) || !array_is_list($currentContent)
        || !is_array($legacyMediaRows) || !array_is_list($legacyMediaRows)) {
        throw new RuntimeException('Die strukturierten Legacy-Fassungen fehlen.');
    }
    $legacyMedia = [];
    foreach ($legacyMediaRows as $item) {
        if (!is_array($item) || (!is_int($item['id'] ?? null) && !is_string($item['id'] ?? null))
            || preg_match('/\A[1-9][0-9]*\z/D', (string) $item['id']) !== 1
            || isset($legacyMedia[(string) $item['id']])) {
            throw new RuntimeException('Die Legacy-Medienliste enthält eine ungültige oder doppelte ID.');
        }
        $legacyMedia[(string) $item['id']] = $item;
    }
    $latest = [];
    foreach ($versions as $version) {
        if (!is_array($version) || !isset($version['content_id'], $version['id'])
            || !is_int($version['version_number'] ?? null) || $version['version_number'] < 1) {
            throw new RuntimeException('Eine strukturierte Legacy-Fassung ist ungültig.');
        }
        $contentId = (string) $version['content_id'];
        if (!isset($latest[$contentId]) || $version['version_number'] > $latest[$contentId]['version_number']) {
            $latest[$contentId] = $version;
        }
    }
    $catalogPath = splitMediaPath($root, 'content-data/content/cms/media-catalog.json');
    $catalogHash = hash_file('sha256', $catalogPath);
    if ($catalogHash === false) {
        throw new RuntimeException('Der Medienkatalog ist nicht lesbar.');
    }
    $catalog = splitMediaCatalog($root, $site['site_key'], $site['media_catalog_format']);
    if (!hash_equals($catalogHash, hash_file('sha256', $catalogPath) ?: '')) {
        throw new RuntimeException('Der Medienkatalog wurde während der Prüfung verändert.');
    }
    $assets = [];
    $archives = [];
    foreach ($catalog as $asset) {
        $assets[$asset['legacy_media_id']] = $asset;
        $archivePath = $asset['legacy_record']['legacyArchiveFile'] ?? null;
        if (is_string($archivePath)
            && preg_match('~\Aassets/images/[a-zA-Z0-9][a-zA-Z0-9._-]{0,199}\z~D', $archivePath) === 1) {
            $archives[$archivePath][] = $asset;
        }
    }
    $resolveAsset = static function (string $reference) use ($assets, $archives, $legacyMedia): ?array {
        $asset = null;
        if (preg_match('/\Amedia:([1-9][0-9]{0,8})\z/D', $reference, $match) === 1) {
            $asset = $assets[$match[1]] ?? null;
        } elseif (count($archives[$reference] ?? []) === 1) {
            $asset = $archives[$reference][0];
        }
        if (!is_array($asset) || $asset['deleted']) {
            return null;
        }
        $id = $asset['legacy_media_id'];
        $legacy = $legacyMedia[$id] ?? null;
        if (!is_array($legacy) || (string) ($asset['legacy_record']['id'] ?? '') !== $id
            || (!str_starts_with($reference, 'media:') && ($legacy['legacyArchiveFile'] ?? null) !== $reference)) {
            return null;
        }
        return $asset;
    };
    $db = splitContentDatabase();
    $cms = splitCmsDatabase();
    $run = $db->prepare(
        "SELECT COUNT(*) FROM legacy_import_runs WHERE site_id = :site AND source_system = :source "
        . 'AND source_sha256 = :hash'
    );
    $run->execute(['site' => $site['site_id'], 'source' => splitLegacyNamespace(), 'hash' => $hash]);
    if ((int) $run->fetchColumn() !== 1) {
        throw new RuntimeException('Die Sicherung stimmt nicht mit dem importierten Inhaltsbestand überein.');
    }
    $run->closeCursor();
    if ($mode === '--apply') {
        splitRecordAudit($cms, $site['site_id'], null, 'legacy.media_link.intent', 'legacy_import', $hash,
            ['origin' => 'cli'], gmdate('Y-m-d\TH:i:s\Z'));
    }
    $source = $db->prepare(
        "SELECT r.payload_json, r.target_content_id, r.target_version_id, v.title, v.slug, v.summary, "
        . "v.body_format, v.body_json, EXISTS (SELECT 1 FROM content_publications p "
        . "WHERE p.site_id = v.site_id AND p.version_id = v.version_id AND p.content_id = v.content_id) AS published "
        . "FROM legacy_import_records r JOIN content_versions v "
        . "ON v.site_id = r.site_id AND v.version_id = r.target_version_id AND v.content_id = r.target_content_id "
        . "WHERE r.site_id = :site AND r.source_system = :source "
        . "AND r.record_type = 'structured_version' AND r.source_id = :id "
        . "AND v.legacy_namespace = 'structured' AND v.legacy_source_id = :id"
    );
    $media = $db->prepare(
        "SELECT s.media_id FROM media_asset_sources s JOIN media_assets a "
        . "ON a.site_id = s.site_id AND a.media_id = s.media_id "
        . "WHERE s.site_id = :site AND s.source_system = :source "
        . "AND s.legacy_id = :id AND a.deleted = 0 AND a.media_type = 'image'"
    );
    $usage = $db->prepare(
        'SELECT COUNT(*) FROM content_media_usages WHERE site_id = :site AND version_id = :version AND media_id = :media'
    );
    $insert = $db->prepare(
        'INSERT INTO content_media_usages '
        . '(site_id, usage_id, media_id, content_id, version_id, block_id, usage_role, sort_order, created_at) '
        . "VALUES (:site, :usage, :media, :content, :version, NULL, 'inline', 0, :created)"
    );
    $counts = [
        'references' => 0, 'linked' => 0, 'already_linked' => 0, 'unresolved' => 0,
        'published_skipped' => 0, 'sources_mapped' => 0, 'inline_references' => 0,
        'inline_linked' => 0, 'inline_already_linked' => 0, 'inline_unresolved' => 0,
        'inline_published_skipped' => 0,
    ];
    $resolved = [];
    $planned = [];
    if ($mode === '--apply') {
        $db->beginTransaction();
    }
    try {
        foreach ($versions as $version) {
            $snapshot = is_array($version) ? ($version['snapshot'] ?? null) : null;
            $image = is_array($snapshot) ? ($snapshot['image'] ?? '') : null;
            if ($image === '' || $image === null) {
                continue;
            }
            $counts['references']++;
            $asset = is_string($image) ? $resolveAsset($image) : null;
            if ($asset === null) {
                $counts['unresolved']++;
                continue;
            }
            $id = $version['id'] ?? null;
            if ((!is_int($id) && !is_string($id)) || preg_match('/\A[1-9][0-9]*\z/D', (string) $id) !== 1) {
                throw new RuntimeException('Eine Legacy-Fassung besitzt keine gültige ID.');
            }
            $source->execute(['site' => $site['site_id'], 'source' => splitLegacyNamespace() . ':structured', 'id' => (string) $id]);
            $row = $source->fetch(PDO::FETCH_ASSOC);
            $source->closeCursor();
            if (!is_array($row) || json_decode($row['payload_json'], true, 512, JSON_THROW_ON_ERROR) !== $version
                || $row['title'] !== ($snapshot['title'] ?? null) || $row['slug'] !== ($snapshot['slug'] ?? null)
                || ($row['summary'] ?? '') !== ($snapshot['summary'] ?? '')
                || $row['body_format'] !== ($snapshot['body_format'] ?? 'plain')
                || json_decode($row['body_json'], true, 512, JSON_THROW_ON_ERROR) !== ($snapshot['body'] ?? null)) {
                throw new RuntimeException('Eine importierte Fassung stimmt nicht mit ihrem Quellnachweis überein.');
            }
            $legacyMediaId = $asset['legacy_media_id'];
            $media->execute(['site' => $site['site_id'], 'source' => splitLegacyNamespace(), 'id' => $legacyMediaId]);
            $mediaId = $media->fetchColumn();
            $media->closeCursor();
            if (!is_string($mediaId) || $mediaId !== $asset['asset_key']) {
                $counts['unresolved']++;
                continue;
            }
            $usage->execute(['site' => $site['site_id'], 'version' => $row['target_version_id'], 'media' => $mediaId]);
            $exists = (int) $usage->fetchColumn() > 0;
            $usage->closeCursor();
            if (!$exists && (int) $row['published'] === 1) {
                $counts['published_skipped']++;
                continue;
            }
            $resolved[(string) $id] = [
                'content' => $row['target_content_id'], 'version' => $row['target_version_id'], 'image' => $image,
            ];
            if ($exists) {
                $counts['already_linked']++;
                continue;
            }
            if ($mode === '--apply') {
                $insert->execute([
                    'site' => $site['site_id'],
                    'usage' => hash('sha256', "legacy-structured-image\0" . $site['site_id'] . "\0"
                        . $row['target_version_id'] . "\0" . $mediaId),
                    'media' => $mediaId,
                    'content' => $row['target_content_id'],
                    'version' => $row['target_version_id'],
                    'created' => gmdate('Y-m-d\TH:i:s\Z'),
                ]);
            }
            $planned[$row['target_version_id']][$mediaId] = true;
            $counts['linked']++;
        }
        $inlineSource = $db->prepare(
            'SELECT r.payload_json, r.target_content_id, r.target_version_id, v.title, v.slug, v.summary, '
            . 'v.body_format, v.body_json, EXISTS (SELECT 1 FROM content_publications p '
            . 'WHERE p.site_id = v.site_id AND p.version_id = v.version_id AND p.content_id = v.content_id) AS published '
            . 'FROM legacy_import_records r JOIN content_versions v '
            . 'ON v.site_id = r.site_id AND v.version_id = r.target_version_id AND v.content_id = r.target_content_id '
            . 'WHERE r.site_id = :site AND r.source_system = :source AND r.record_type = :type '
            . 'AND r.source_id = :id AND v.legacy_namespace = :namespace AND v.legacy_source_id = :id'
        );
        foreach (['classic' => $classicVersions, 'structured' => $versions] as $namespace => $versionList) {
            foreach ($versionList as $version) {
                $snapshot = is_array($version) ? ($version['snapshot'] ?? null) : null;
                if (!is_array($snapshot) || ($snapshot['body_format'] ?? 'plain') !== 'structured') {
                    continue;
                }
                $body = $snapshot['body'] ?? null;
                $id = $version['id'] ?? null;
                if (!is_string($body) || (!is_int($id) && !is_string($id))
                    || preg_match('/\A[1-9][0-9]*\z/D', (string) $id) !== 1) {
                    throw new RuntimeException('Eine strukturierte Legacy-Textfassung ist ungültig.');
                }
                $references = [];
                foreach (documentBlocks($body, false) as $block) {
                    if ($block['kind'] === 'media-image') {
                        $references['media:' . $block['media_id']] = true;
                    } elseif ($block['kind'] === 'image'
                        && preg_match('~\Aassets/images/[a-zA-Z0-9][a-zA-Z0-9._-]{0,199}\z~D', $block['src']) === 1) {
                        $references[$block['src']] = true;
                    }
                }
                if ($references === []) {
                    continue;
                }
                $inlineSource->execute([
                    'site' => $site['site_id'], 'source' => splitLegacyNamespace() . ':' . $namespace,
                    'type' => $namespace . '_version', 'id' => (string) $id, 'namespace' => $namespace,
                ]);
                $row = $inlineSource->fetch(PDO::FETCH_ASSOC);
                $inlineSource->closeCursor();
                $summary = $snapshot[$namespace === 'classic' ? 'excerpt' : 'summary'] ?? null;
                $summary = $summary === null || $summary === '' ? null : trim($summary);
                if (!is_array($row) || json_decode($row['payload_json'], true, 512, JSON_THROW_ON_ERROR) !== $version
                    || $row['title'] !== trim($snapshot['title']) || $row['slug'] !== trim($snapshot['slug'])
                    || $row['summary'] !== $summary
                    || $row['body_format'] !== 'structured'
                    || json_decode($row['body_json'], true, 512, JSON_THROW_ON_ERROR) !== $body) {
                    throw new RuntimeException('Eine importierte Textfassung stimmt nicht mit ihrem Quellnachweis überein.');
                }
                foreach (array_keys($references) as $referenceValue) {
                    $counts['inline_references']++;
                    $asset = $resolveAsset($referenceValue);
                    if ($asset === null) {
                        $counts['inline_unresolved']++;
                        continue;
                    }
                    $media->execute(['site' => $site['site_id'], 'source' => splitLegacyNamespace(), 'id' => $asset['legacy_media_id']]);
                    $mediaId = $media->fetchColumn();
                    $media->closeCursor();
                    if (!is_string($mediaId) || $mediaId !== $asset['asset_key']) {
                        $counts['inline_unresolved']++;
                        continue;
                    }
                    $usage->execute(['site' => $site['site_id'], 'version' => $row['target_version_id'], 'media' => $mediaId]);
                    $exists = (int) $usage->fetchColumn() > 0
                        || isset($planned[$row['target_version_id']][$mediaId]);
                    $usage->closeCursor();
                    if ($exists) {
                        $counts['inline_already_linked']++;
                        continue;
                    }
                    if ((int) $row['published'] === 1) {
                        $counts['inline_published_skipped']++;
                        continue;
                    }
                    if ($mode === '--apply') {
                        $insert->execute([
                            'site' => $site['site_id'],
                            'usage' => hash('sha256', "legacy-inline-image\0" . $site['site_id'] . "\0"
                                . $row['target_version_id'] . "\0" . $mediaId),
                            'media' => $mediaId, 'content' => $row['target_content_id'],
                            'version' => $row['target_version_id'], 'created' => gmdate('Y-m-d\TH:i:s\Z'),
                        ]);
                    }
                    $planned[$row['target_version_id']][$mediaId] = true;
                    $counts['inline_linked']++;
                }
            }
        }
        $reference = $db->prepare(
            "SELECT payload_json, target_content_id, target_version_id, import_status FROM legacy_import_records "
            . "WHERE site_id = :site AND source_system = :source "
            . "AND record_type = 'media_reference' AND source_id = :id"
        );
        $mapReference = $db->prepare(
            "UPDATE legacy_import_records SET target_version_id = :version, import_status = 'mapped' "
            . "WHERE site_id = :site AND source_system = :source "
            . "AND record_type = 'media_reference' AND source_id = :id AND import_status = 'unresolved'"
        );
        foreach ($currentContent as $item) {
            if (!is_array($item) || !isset($item['id']) || !is_string($item['image'] ?? null) || $item['image'] === '') {
                continue;
            }
            $id = (string) $item['id'];
            $latestVersion = $latest[$id] ?? null;
            $mapping = is_array($latestVersion) ? ($resolved[(string) $latestVersion['id']] ?? null) : null;
            if (!is_array($mapping) || $mapping['image'] !== $item['image']) {
                continue;
            }
            $reference->execute(['site' => $site['site_id'], 'source' => splitLegacyNamespace() . ':structured', 'id' => $id]);
            $record = $reference->fetch(PDO::FETCH_ASSOC);
            $reference->closeCursor();
            if (!is_array($record)
                || json_decode($record['payload_json'], true, 16, JSON_THROW_ON_ERROR) !== ['image' => $item['image']]
                || $record['target_content_id'] !== $mapping['content']) {
                throw new RuntimeException('Ein aktueller Medienquellnachweis stimmt nicht mit der Sicherung überein.');
            }
            if ($record['import_status'] === 'mapped' && $record['target_version_id'] === $mapping['version']) {
                continue;
            }
            if ($record['import_status'] !== 'unresolved' || $record['target_version_id'] !== null) {
                throw new RuntimeException('Ein aktueller Medienquellnachweis wurde zwischenzeitlich verändert.');
            }
            if ($mode === '--apply') {
                $mapReference->execute(['version' => $mapping['version'], 'site' => $site['site_id'],
                    'source' => splitLegacyNamespace() . ':structured', 'id' => $id]);
                if ($mapReference->rowCount() !== 1) {
                    throw new RuntimeException('Ein aktueller Medienquellnachweis konnte nicht zugeordnet werden.');
                }
            }
            $counts['sources_mapped']++;
        }
        if (!hash_equals($hash, hash_file('sha256', $backup) ?: '')
            || !hash_equals($catalogHash, hash_file('sha256', $catalogPath) ?: '')) {
            throw new RuntimeException('Die Legacy-Sicherung oder der Medienkatalog wurde während der Prüfung verändert.');
        }
        if ($mode === '--apply') {
            $db->commit();
        }
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
    $auditCompleted = null;
    if ($mode === '--apply') {
        try {
            splitRecordAudit($cms, $site['site_id'], null, 'legacy.media_link.completed', 'legacy_import', $hash,
                ['origin' => 'cli'] + $counts, gmdate('Y-m-d\TH:i:s\Z'));
            $auditCompleted = true;
        } catch (PDOException $error) {
            $auditCompleted = false;
            error_log('Legacy media links saved but audit event failed: ' . $error->getMessage());
            fwrite(STDERR, "Die Zuordnungen wurden gespeichert, aber der Auditabschluss fehlt. Server-Log prüfen.\n");
        }
    }
    fwrite(STDOUT, json_encode(['mode' => $mode === '--apply' ? 'applied' : 'dry-run',
        'audit_completed' => $auditCompleted] + $counts,
        JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
} catch (Throwable $error) {
    fwrite(STDERR, 'Legacy-Medienzuordnung abgebrochen: ' . $error->getMessage() . "\n");
    exit(1);
} finally {
    putenv($previousRoot === false ? 'CMS_INSTANCE_ROOT' : 'CMS_INSTANCE_ROOT=' . $previousRoot);
}
