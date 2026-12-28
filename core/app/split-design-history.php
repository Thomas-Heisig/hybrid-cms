<?php
declare(strict_types=1);

/** History is only a private preimage of a checked configuration write, never a renderer input. */
function splitDesignHistoryResources(): array
{
    return [
        'theme-selection' => ['file' => 'theme-selection.json', 'label' => 'Aktives Theme', 'limit' => 4096],
        'theme-settings' => ['file' => 'theme-settings.json', 'label' => 'Theme-Einstellungen', 'limit' => 65536],
        'website-elements' => ['file' => 'website-elements.json', 'label' => 'Navigation, Fußzeile und Website-Bausteine', 'limit' => 32768],
    ];
}
function splitDesignHistoryDirectory(bool $create = false): ?string
{
    $state = splitRuntimeRoot() . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'state';
    $canonical = realpath($state);
    $same = $canonical !== false && (PHP_OS_FAMILY === 'Windows' ? strcasecmp($canonical, $state) === 0 : $canonical === $state);
    if (!$same || is_link($state) || is_link(dirname($state)) || !is_dir($state)) {
        throw new SplitRuntimeException('Das private Laufzeitverzeichnis fehlt.');
    }
    $directory = $canonical . DIRECTORY_SEPARATOR . 'design-history';
    if (is_link($directory)) {
        throw new SplitRuntimeException('Die Gestaltungshistorie darf keine Verknüpfung sein.');
    }
    if (!is_dir($directory)) {
        if (!$create && !file_exists($directory)) { return null; }
        if (!mkdir($directory, 0700) && !is_dir($directory)) {
            throw new SplitRuntimeException('Die private Gestaltungshistorie konnte nicht angelegt werden.');
        }
    }
    $resolved = realpath($directory);
    if ($resolved === false || is_link($directory) || $resolved !== $directory || !is_readable($directory)) {
        throw new SplitRuntimeException('Die Gestaltungshistorie ist nicht sicher zugänglich.');
    }
    return $directory;
}
function splitDesignHistoryBytes(string $resource): ?string
{
    $definition = splitDesignHistoryResources()[$resource] ?? null;
    if ($definition === null) { throw new InvalidArgumentException('Ungültiger Gestaltungsbereich.'); }
    $path = splitSiteConfigFile($definition['file']);
    if (is_link($path)) { throw new SplitRuntimeException('Gestaltungskonfiguration darf keine Verknüpfung sein.'); }
    if (!file_exists($path)) { return null; }
    $bytes = is_file($path) && is_readable($path) ? file_get_contents($path, false, null, 0, $definition['limit'] + 1) : false;
    if ($bytes === false || strlen($bytes) > $definition['limit']) {
        throw new SplitRuntimeException('Die Gestaltungskonfiguration ist nicht lesbar oder zu groß.');
    }
    return $bytes;
}
function splitDesignHistoryDigest(?string $bytes): string
{
    return hash('sha256', $bytes === null ? "missing\0" : "file\0" . $bytes);
}
function splitDesignHistoryRevision(string $resource): string
{
    return splitDesignHistoryDigest(splitDesignHistoryBytes($resource));
}
/** Called only while the existing resource-specific write lock is held, before the rename. */
function splitDesignHistoryArchive(string $path, string $resource): void
{
    $definition = splitDesignHistoryResources()[$resource] ?? null;
    if ($definition === null) { return; }
    if ($path !== splitSiteConfigFile($definition['file'])) {
        throw new LogicException('Die Historie akzeptiert ausschließlich bekannte Website-Gestaltungskonfigurationen.');
    }
    $bytes = splitDesignHistoryBytes($resource);
    $id = $resource . '-' . (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Ymd-His-u') . '-' . bin2hex(random_bytes(12));
    $snapshot = ['schema_version' => 1, 'site_id' => splitSiteConfig()['site_id'], 'id' => $id,
        'resource' => $resource, 'captured_at' => gmdate('Y-m-d\TH:i:s\Z'),
        'revision' => splitDesignHistoryDigest($bytes), 'before_json' => $bytes];
    $json = json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $directory = splitDesignHistoryDirectory(true);
    $target = $directory . DIRECTORY_SEPARATOR . $id . '.json';
    $temporary = $target . '.' . bin2hex(random_bytes(8)) . '.tmp';
    $mask = umask(0077);
    $handle = null;
    try {
        $handle = fopen($temporary, 'x+b');
        if ($handle === false || fwrite($handle, $json) !== strlen($json) || !fflush($handle)) {
            throw new SplitRuntimeException('Die Vorfassung konnte nicht vollständig gesichert werden. Die Änderung bleibt aus.');
        }
        fclose($handle); $handle = null;
        if (file_exists($target) || is_link($target) || !rename($temporary, $target)) {
            throw new SplitRuntimeException('Die Vorfassung konnte nicht aktiviert werden. Die Änderung bleibt aus.');
        }
    } finally {
        if (is_resource($handle)) { fclose($handle); }
        if (is_file($temporary) && !is_link($temporary)) { unlink($temporary); }
        umask($mask);
    }
}
function splitDesignHistoryRead(string $id): array
{
    if (preg_match('/\A(theme-selection|theme-settings|website-elements)-[0-9]{8}-[0-9]{6}-[0-9]{6}-[a-f0-9]{24}\z/D', $id, $match) !== 1) {
        throw new InvalidArgumentException('Unbekannte Gestaltungsvorfassung.');
    }
    $resource = $match[1];
    $directory = splitDesignHistoryDirectory();
    $path = $directory === null ? null : $directory . DIRECTORY_SEPARATOR . $id . '.json';
    if ($path === null || is_link($path) || !is_file($path) || !is_readable($path)) {
        throw new InvalidArgumentException('Diese Gestaltungsvorfassung ist nicht verfügbar.');
    }
    $max = splitDesignHistoryResources()[$resource]['limit'];
    $raw = file_get_contents($path, false, null, 0, $max * 6 + 2049);
    if ($raw === false || strlen($raw) > $max * 6 + 2048) { throw new SplitRuntimeException('Ungültige Vorfassung.'); }
    $entry = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
    if (!is_array($entry) || count($entry) !== 7 || ($entry['schema_version'] ?? null) !== 1
        || ($entry['site_id'] ?? null) !== splitSiteConfig()['site_id'] || ($entry['resource'] ?? null) !== $resource
        || ($entry['id'] ?? null) !== $id || !is_string($entry['captured_at'] ?? null)
        || !splitThemeValidTimestamp($entry['captured_at']) || !array_key_exists('before_json', $entry)
        || ($entry['before_json'] !== null && (!is_string($entry['before_json']) || strlen($entry['before_json']) > $max))
        || !is_string($entry['revision'] ?? null) || !hash_equals(splitDesignHistoryDigest($entry['before_json']), $entry['revision'])) {
        throw new SplitRuntimeException('Die Gestaltungsvorfassung ist ungültig oder stammt aus einer anderen Website.');
    }
    return $entry;
}
function splitDesignHistoryList(string $resource, int $page = 1): array
{
    if (!isset(splitDesignHistoryResources()[$resource]) || $page < 1 || $page > 10000) {
        throw new InvalidArgumentException('Ungültiger Gestaltungsbereich oder Seite.');
    }
    $directory = splitDesignHistoryDirectory(); $ids = [];
    if ($directory !== null) {
        $pattern = '/\A' . preg_quote($resource, '/') . '-[0-9]{8}-[0-9]{6}-[0-9]{6}-[a-f0-9]{24}\.json\z/D';
        foreach (new FilesystemIterator($directory, FilesystemIterator::SKIP_DOTS) as $entry) {
            if ($entry->isFile() && !$entry->isLink() && preg_match($pattern, $entry->getFilename())) {
                $ids[] = substr($entry->getFilename(), 0, -5);
            }
        }
    }
    rsort($ids, SORT_STRING);
    $items = [];
    foreach (array_slice($ids, ($page - 1) * 25, 25) as $id) {
        try {
            $snapshot = splitDesignHistoryRead($id);
            $items[] = ['id' => $id, 'captured_at' => $snapshot['captured_at'], 'revision' => $snapshot['revision'],
                'default' => $snapshot['before_json'] === null, 'valid' => true];
        } catch (Throwable $error) { $items[] = ['id' => $id, 'valid' => false]; }
    }
    return ['items' => $items, 'total' => count($ids), 'pages' => max(1, (int) ceil(count($ids) / 25))];
}
function splitDesignHistoryPayload(array $entry): ?array
{
    if ($entry['before_json'] === null) { return null; }
    $data = json_decode($entry['before_json'], true, 16, JSON_THROW_ON_ERROR);
    if (!is_array($data) || ($data['site_id'] ?? null) !== splitSiteConfig()['site_id']) {
        throw new InvalidArgumentException('Die Vorfassung enthält keine gültige Website-Konfiguration.');
    }
    return $data;
}
function splitDesignHistoryRestore(string $id, string $expected, string $actor): void
{
    $site = splitSiteConfig()['site_id']; $cms = splitCmsDatabase();
    splitAssertAdminActor($cms, $site, $actor);
    $entry = splitDesignHistoryRead($id); $resource = $entry['resource'];
    if (preg_match('/\A[a-f0-9]{64}\z/D', $expected) !== 1 || !hash_equals(splitDesignHistoryRevision($resource), $expected)) {
        throw new InvalidArgumentException('Die Gestaltung hat sich geändert. Bitte neu laden und erneut prüfen.');
    }
    $data = splitDesignHistoryPayload($entry);
    $now = gmdate('Y-m-d\TH:i:s\Z');
    $details = ['snapshot' => $id, 'resource' => $resource, 'revision' => $entry['revision']];
    if ($resource === 'theme-selection') {
        // Never replay pending approval, scheduler or actor metadata; submit a fresh change via the normal workflow.
        $target = $data === null ? null : ($data['theme_id'] ?? null);
        if ($data !== null && (!array_key_exists('theme_id', $data) || !in_array($data['schema_version'] ?? null, [1,2,3], true)
            || ($target !== null && (!is_string($target) || !isset(splitThemeCatalog()[$target]))))) {
            throw new InvalidArgumentException('Das frühere Theme ist nicht mehr verfügbar.');
        }
        if ($data !== null && is_array($data['pending_change'] ?? null) && ($data['pending_change']['status'] ?? null) === 'approved' && is_string($data['pending_change']['scheduled_at'] ?? null) && $data['pending_change']['scheduled_at'] <= $entry['captured_at']) {
            $target = $data['pending_change']['target'] ?? null;
            if ($target !== null && (!is_string($target) || !isset(splitThemeCatalog()[$target]))) { throw new InvalidArgumentException('Das frühere Theme ist nicht mehr verfügbar.'); }
        }
        $current = splitThemeSelectionState();
        if (!hash_equals(splitDesignHistoryRevision($resource), $expected)) { throw new InvalidArgumentException('Die Gestaltung hat sich geändert. Bitte neu laden.'); }
        if ($current['pending_change'] !== null) { throw new InvalidArgumentException('Offenen Theme-Wechsel zuerst abschließen oder zurückziehen.'); }
        if ($current['theme_id'] !== $target) {
            splitRecordAudit($cms, $site, $actor, 'design.restore_requested', 'site', $site, $details, $now);
            splitThemeRequestChange($target, $current['theme_id'], null, $actor);
            splitRecordAudit($cms, $site, $actor, 'design.restore_theme_requested', 'site', $site, $details, $now);
        }
        return;
    }
    if ($resource === 'website-elements') {
        require_once __DIR__ . '/split-website-elements.php';
        $elements = $data === null ? splitWebsiteElementsDefaults() : splitWebsiteElementsValidate($data);
        $current = splitWebsiteElements();
        if (!hash_equals(splitDesignHistoryRevision($resource), $expected)) { throw new InvalidArgumentException('Die Gestaltung hat sich geändert. Bitte neu laden.'); }
        splitRecordAudit($cms, $site, $actor, 'design.restore_requested', 'site', $site, $details, $now);
        splitSaveWebsiteElements($elements, splitWebsiteElementsRevision($current), $actor);
        splitRecordAudit($cms, $site, $actor, 'design.restored', 'site', $site, $details, $now);
        return;
    }
    // Entire settings group is validated against today's Core and restored by one atomic write.
    $all = $data === null ? [] : ($data['themes'] ?? null);
    if (!is_array($all) || ($data !== null && ($data['schema_version'] ?? null) !== 1)) {
        throw new InvalidArgumentException('Die frühere Theme-Konfiguration ist ungültig.');
    }
    $catalog = splitThemeCatalog();
    foreach ($all as $key => $settings) {
        if (!is_string($key) || !isset($catalog[$key]) || !is_array($settings)
            || !splitThemeSettingsValid($settings, $catalog[$key]['config_schema'])) {
            throw new InvalidArgumentException('Die Vorfassung passt nicht mehr zum installierten Theme-Paket.');
        }
    }
    splitAtomicSiteConfigUpdate(splitSiteConfigFile('theme-settings.json'), 'theme-settings', static function () use ($all, $site, $cms, $actor, $details, $expected, $now): ?string {
        if (!hash_equals(splitDesignHistoryRevision('theme-settings'), $expected)) {
            throw new InvalidArgumentException('Die Gestaltung hat sich geändert. Bitte neu laden.');
        }
        if (splitThemeSettings() === $all) { return null; }
        splitRecordAudit($cms, $site, $actor, 'design.restore_requested', 'site', $site, $details, $now);
        return json_encode(['schema_version' => 1, 'site_id' => $site, 'themes' => $all], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    }, static function () use ($cms, $site, $actor, $details, $now): void {
        splitRecordAudit($cms, $site, $actor, 'design.restored', 'site', $site, $details, $now);
    });
}
