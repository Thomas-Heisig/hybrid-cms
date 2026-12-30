<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('Dieses Werkzeug darf nur über die Kommandozeile ausgeführt werden.');
}
if (count($argv) !== 5 || $argv[3] !== '--confirm-isolated-copy' || $argv[4] !== '--confirm-offline') {
    fwrite(STDERR, "Aufruf: php core/bin/check-restored-instance.php <laufende-Instanz> <isolierte-Testkopie> "
        . "--confirm-isolated-copy --confirm-offline\n");
    exit(2);
}
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'split-backup-paths.php';

function restoreCheckDatabasePath(string $root, string $liveRoot, string $name): string
{
    $relative = 'private' . DIRECTORY_SEPARATOR . 'state' . DIRECTORY_SEPARATOR . str_replace('/',DIRECTORY_SEPARATOR,$name);
    $path = $root . DIRECTORY_SEPARATOR . $relative;
    backupCheckedPath($path);
    if (!is_file($path) || !is_readable($path)) {
        throw new RuntimeException('Eine erforderliche Datenbank ist nicht lesbar: ' . $name);
    }
    foreach (['', '-wal', '-shm', '-journal'] as $suffix) {
        $candidate = $path . $suffix;
        if (!file_exists($candidate) && !is_link($candidate)) {
            continue;
        }
        backupCheckedPath($candidate);
        if (!is_file($candidate)) {
            throw new RuntimeException('Eine SQLite-Datei hat einen ungültigen Typ: ' . $name . $suffix);
        }
        $other = $liveRoot . DIRECTORY_SEPARATOR . $relative . $suffix;
        if (is_file($other)) {
            $copyStat = stat($candidate);
            $liveStat = stat($other);
            if ($copyStat === false || $liveStat === false
                || ($copyStat['ino'] !== 0 && $copyStat['ino'] === $liveStat['ino']
                    && $copyStat['dev'] === $liveStat['dev'])) {
                throw new RuntimeException('Die Testkopie teilt eine SQLite-Datei mit der laufenden Instanz: ' . $name);
            }
        }
    }
    return $path;
}

function restoreCheckDatabase(string $path, string $name, array $versions): PDO
{
    $encoded = str_replace('%2F', '/', rawurlencode(str_replace('\\', '/', $path)));
    $database = new PDO('sqlite:file:' . $encoded . '?mode=ro', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $database->exec('PRAGMA query_only = ON');
    $database->exec('PRAGMA busy_timeout = 5000');
    if (!in_array((int) $database->query('PRAGMA user_version')->fetchColumn(), $versions, true)) {
        throw new RuntimeException('Nicht unterstützte Datenbankversion: ' . $name);
    }
    if ($database->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN) !== ['ok']) {
        throw new RuntimeException('Die Datenbankintegrität ist fehlerhaft: ' . $name);
    }
    if ($database->query('PRAGMA foreign_key_check')->fetch() !== false) {
        throw new RuntimeException('Die Datenbank enthält ungültige Fremdschlüssel: ' . $name);
    }
    return $database;
}

try {
    $live = realpath($argv[1]);
    $restored = realpath($argv[2]);
    if ($live === false || $restored === false || is_link($argv[1]) || is_link($argv[2])
        || !is_dir($live) || !is_dir($restored) || backupContainsPath($live, $restored)
        || backupContainsPath($restored, $live)) {
        throw new InvalidArgumentException('Instanz und Testkopie müssen getrennte Verzeichnisse sein.');
    }
    backupCheckLayout($live);
    backupCheckLayout($restored);
    require_once dirname(__DIR__).'/app/split-backup-program-manifest.php';
    splitBackupProgramDirectory($restored);
    $sitePath = $restored . DIRECTORY_SEPARATOR . 'content-data' . DIRECTORY_SEPARATOR . 'site-config'
        . DIRECTORY_SEPARATOR . 'site.json';
    backupCheckedPath(dirname($sitePath));
    backupCheckedPath($sitePath);
    $manifestPath = $restored . DIRECTORY_SEPARATOR . 'release-manifest.json';
    $manifestBytes = file_get_contents($manifestPath, false, null, 0, 8193);
    if ($manifestBytes === false || strlen($manifestBytes) > 8192) {
        throw new RuntimeException('Das Release-Manifest ist nicht lesbar oder zu groß.');
    }
    $manifest = json_decode($manifestBytes, true, 16, JSON_THROW_ON_ERROR);
    if (!is_array($manifest) || ($manifest['schemaVersion'] ?? null) !== 5) {
        throw new RuntimeException('Das Release-Manifest hat eine nicht unterstützte Inhalts-Schemaversion.');
    }
    putenv('CMS_INSTANCE_ROOT=' . $restored);
    require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'split-runtime.php';
    require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'split-website-elements.php';
    require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'split-plugins.php';
    require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'split-calculators.php';
    $site = splitSiteConfig();
    $databases = [
        'cms.sqlite' => [1],
        'content.sqlite' => [5],
        'editorial-workflow.sqlite' => [1, 2, 3, 4],
        'media-organization.sqlite' => [1, 2],
        'content-trash.sqlite' => [1],
        'editor-autosave.sqlite' => [1],
        'editorial-research.sqlite' => [1],
        'login-throttle.sqlite' => [1],
        'contact.sqlite' => [1],
        'workshop-inbox.sqlite' => [1],
        'page-metrics.sqlite' => [1],
        'mail-inbox.sqlite' => [1, 2, 3],
        'mail-outbox.sqlite' => [0],
    ];
    require_once dirname(__DIR__).'/app/split-mail-accounts.php';
    foreach(splitMailAccountList($restored,$site['site_id']) as $account=>$item){
        if($account===SPLIT_MAIL_PRIMARY_ACCOUNT)continue;
        $databases['mail-accounts/'.$account.'/mail-inbox.sqlite']=[1,2,3];
        $databases['mail-accounts/'.$account.'/mail-outbox.sqlite']=[0];
    }
    $checked = [];
    $optionalMissing = [];
    $contentDatabase = null;
    foreach ($databases as $name => $versions) {
        $path = $restored . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'state'
            . DIRECTORY_SEPARATOR . str_replace('/',DIRECTORY_SEPARATOR,$name);
        if (!file_exists($path) && !is_link($path) && !in_array($name, ['cms.sqlite', 'content.sqlite'], true)) {
            $optionalMissing[] = $name;
            continue;
        }
        $path = restoreCheckDatabasePath($restored, $live, $name);
        $database = restoreCheckDatabase($path, $name, $versions);
        if ($name === 'cms.sqlite') {
            $query = $database->prepare('SELECT site_key, site_name, core_schema_version, data_schema_version '
                . 'FROM cms_instance WHERE site_id = :site');
            $query->execute(['site' => $site['site_id']]);
            $instance = $query->fetch();
            if (!is_array($instance) || $instance['site_key'] !== $site['site_key']
                || $instance['site_name'] !== $site['site_name']
                || (int) $instance['core_schema_version'] !== 1 || (int) $instance['data_schema_version'] !== 5) {
                throw new RuntimeException('Website-Konfiguration und CMS-Instanz stimmen nicht überein.');
            }
        } elseif ($name === 'content.sqlite') {
            $database->query('SELECT v.content_id FROM content_versions v JOIN content_publications p '
                . 'ON p.site_id = v.site_id AND p.version_id = v.version_id LIMIT 0');
            $contentDatabase = $database;
        } elseif ($name === 'media-organization.sqlite' && (int) $database->query('PRAGMA user_version')->fetchColumn() === 2) {
            $markers = $database->query('SELECT site_id, media_id, archived_at, archived_by FROM media_archive');
            $media = $contentDatabase->prepare(
                'SELECT status, deleted FROM media_assets WHERE site_id = :site AND media_id = :media'
            );
            while (($marker = $markers->fetch()) !== false) {
                $media->execute(['site' => $marker['site_id'], 'media' => $marker['media_id']]);
                $asset = $media->fetch();
                $media->closeCursor();
                if (!is_array($asset) || !(($asset['status'] === 'active' && (int) $asset['deleted'] === 0)
                    || ($asset['status'] === 'trashed' && (int) $asset['deleted'] === 1))) {
                    throw new RuntimeException('Medienarchiv und Mediendaten stimmen nicht überein.');
                }
            }
            $markers = $media = null;
        } elseif ($name === 'content-trash.sqlite') {
            $markers = $database->query('SELECT site_id, content_id, version_id, deleted_at FROM content_trash');
            $content = $contentDatabase->prepare(
                'SELECT i.deleted_at, v.version_id, v.lifecycle FROM content_items i JOIN content_versions v '
                . 'ON v.site_id = i.site_id AND v.content_id = i.content_id '
                . 'WHERE i.site_id = :site AND i.content_id = :content ORDER BY v.version_no DESC LIMIT 1'
            );
            while (($marker = $markers->fetch()) !== false) {
                $content->execute(['site' => $marker['site_id'], 'content' => $marker['content_id']]);
                $item = $content->fetch();
                $content->closeCursor();
                if (!is_array($item) || $item['deleted_at'] === null || $item['deleted_at'] !== $marker['deleted_at']
                    || $item['version_id'] !== $marker['version_id'] || $item['lifecycle'] !== 'archived') {
                    throw new RuntimeException('Inhaltspapierkorb und Inhaltsdaten stimmen nicht überein.');
                }
            }
            $markers = $content = null;
        } elseif ($name === 'page-metrics.sqlite') {
            $database->query('SELECT site_id, day, content_id, hits FROM page_hits LIMIT 0');
        } elseif (basename($name) === 'mail-inbox.sqlite' && (int) $database->query('PRAGMA user_version')->fetchColumn() === 3) {
            $database->query('SELECT site_id, mailbox_key, validity, uid, status, folder, restore_folder FROM mail_messages LIMIT 0');
            if ($database->query("SELECT 1 FROM mail_messages WHERE folder IS NULL OR folder NOT IN ('inbox','archive','trash') OR restore_folder IS NULL OR restore_folder NOT IN ('inbox','archive') LIMIT 1")->fetch() !== false) {
                throw new RuntimeException('Die wiederhergestellte Mailordnerstruktur ist ungültig.');
            }
        } elseif ($name === 'editorial-research.sqlite') {
            $database->query('SELECT site_id, content_id, revision, notes, links, questions, author_id, updated_at FROM research_versions LIMIT 0');
        } elseif ($name === 'editor-autosave.sqlite') {
            $database->query('SELECT site_id, user_id, role_key, content_id, version_no, snapshot_json, revision, updated_at '
                . 'FROM editor_autosaves LIMIT 0');
        }
        if(str_starts_with($name,'mail-accounts/')){
            $tables=basename($name)==='mail-inbox.sqlite'?['mail_messages','mail_cursor']:['mail_attempts'];
            if(basename($name)==='mail-outbox.sqlite')foreach(['mail_outbound_messages','mail_outbound_references'] as $optional){
                $exists=$database->prepare("SELECT 1 FROM sqlite_master WHERE type='table' AND name=?");$exists->execute([$optional]);
                if($exists->fetchColumn()!==false)$tables[]=$optional;
            }
            foreach($tables as $table){$scope=$database->prepare('SELECT 1 FROM '.$table.' WHERE site_id<>? LIMIT 1');$scope->execute([$site['site_id']]);if($scope->fetchColumn()!==false)throw new RuntimeException('Fremde Website im wiederhergestellten E-Mail-Konto.');}
        }
        $checked[] = ['name' => $name, 'schema_version' => (int) $database->query('PRAGMA user_version')->fetchColumn()];
        $query = null;
        $database = null;
    }
    $elements = splitWebsiteElements();
    $websiteReferences = [
        'content' => ['present' => 0, 'deleted' => 0, 'missing' => 0],
        'card_media' => ['present' => 0, 'missing' => 0],
    ];
    $contentQuery = $contentDatabase->prepare(
        'SELECT deleted_at FROM content_items WHERE site_id = :site AND content_id = :id'
    );
    $mediaQuery = $contentDatabase->prepare(
        'SELECT 1 FROM media_assets WHERE site_id = :site AND media_id = :id'
    );
    foreach (['navigation', 'footer_links', 'home_cards', 'archive_cards'] as $field) {
        foreach ($elements[$field] as $entry) {
            if (str_starts_with($entry['target'], 'content:')) {
                $contentQuery->execute(['site' => $site['site_id'], 'id' => substr($entry['target'], 8)]);
                $item = $contentQuery->fetch();
                $contentQuery->closeCursor();
                $status = $item === false ? 'missing' : ($item['deleted_at'] === null ? 'present' : 'deleted');
                $websiteReferences['content'][$status]++;
            }
            if (isset($entry['media_id']) && $entry['media_id'] !== '') {
                $mediaQuery->execute(['site' => $site['site_id'], 'id' => $entry['media_id']]);
                $status = $mediaQuery->fetchColumn() === false ? 'missing' : 'present';
                $mediaQuery->closeCursor();
                $websiteReferences['card_media'][$status]++;
            }
        }
    }
    $plugins = ['enabled' => 0, 'disabled' => 0, 'manifests_checked' => false];
    $pluginState = splitPluginState();
    foreach ($pluginState as $plugin) {
        $plugins[$plugin['enabled'] ? 'enabled' : 'disabled']++;
    }
    // A site-local external approval is part of the backup, not part of a
    // freestanding Core release. Verify its declared receipts and installed pins.
    $portablePath = splitSiteConfigFile('portable-plugins.json');
    $externalPins = array_filter($pluginState, static fn(array $plugin): bool => str_starts_with($plugin['id'], 'ext-'));
    if (file_exists($portablePath) || is_link($portablePath) || $externalPins !== []) {
        require_once dirname(__DIR__) . '/app/split-portable-plugins.php';
        $portableRecords = splitPortablePluginRegistry();
        $portablePins = [];
        foreach ($portableRecords as $record) {
            $portablePins[$record['manifest']['id']][$record['manifest_sha256']] = true;
        }
        foreach ($externalPins as $plugin) {
            if (!isset($portablePins[$plugin['id']][$plugin['manifest_sha256']])) {
                throw new SplitRuntimeException('Eine installierte externe Plugin-Fassung fehlt in der wiederhergestellten Paketfreigabe.');
            }
        }
        $plugins['portable_approved'] = count($portableRecords);
        $plugins['portable_pins_checked'] = count($externalPins);
    }
    $calculatorState = splitCalculatorState();
    $calculators = ['enabled' => $calculatorState['enabled'], 'draft' => 0, 'published' => 0, 'withdrawn' => 0];
    foreach ($calculatorState['definitions'] as $definition) {
        $calculators[$definition['status']]++;
    }
    $auditedTools=splitAuditedCalculatorCatalog();
    $auditedSettings=$auditedTools===[]?['hidden'=>[]]:splitAuditedCalculatorSettings($auditedTools);
    $calculators['audited_registered']=count($auditedTools);
    $calculators['audited_public']=count(splitPublicAuditedCalculatorTools($auditedTools,$auditedSettings));
    $calculators['audited_hidden']=count(array_intersect(array_keys($auditedTools),$auditedSettings['hidden']));
    $warnings = [];
    if ($websiteReferences['content']['missing'] > 0 || $websiteReferences['content']['deleted'] > 0) {
        $warnings[] = 'website_content_unresolved';
    }
    if ($websiteReferences['card_media']['missing'] > 0) {
        $warnings[] = 'website_card_media_missing';
    }
    if ($plugins['enabled'] > 0) {
        $warnings[] = 'active_plugin_manifests_not_checked';
    }
    $contentQuery = $mediaQuery = $contentDatabase = null;
    echo json_encode(['status' => $warnings === [] ? 'checks_passed' : 'checks_passed_with_warnings',
        'databases' => $checked, 'optional_missing' => $optionalMissing, 'website_references' => $websiteReferences,
        'plugins' => $plugins, 'calculators' => $calculators, 'warnings' => $warnings],
        JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'Prüfung der Wiederherstellung fehlgeschlagen: ' . $error->getMessage() . "\n");
    exit(1);
}
