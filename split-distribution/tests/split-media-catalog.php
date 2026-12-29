<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/core/app/split-media-catalog.php';
require_once dirname(__DIR__) . '/core/app/split-media-thumbnails.php';
require_once dirname(__DIR__) . '/core/app/split-runtime.php';

function mediaExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

mediaExpect(splitPublicThumbWantsWebp('image/avif,image/webp,image/png,*/*;q=0.8')
    && splitPublicThumbWantsWebp('IMAGE/WEBP; q=0.5'), 'WebP negotiation failed.');
foreach ([null, ['image/webp'], '*/*', 'image/jpeg,image/*', 'image/webp;q=0',
    'image/webp;q=bad', 'image/webp;q=1.1', 'image/webp;q=0.9;q=0', 'image/webp,image/webp;q=0'] as $unsupported) {
    mediaExpect(!splitPublicThumbWantsWebp($unsupported), 'Unsupported or excluded WebP accepted.');
}
$oldQuality = getenv('CMS_PUBLIC_THUMB_WEBP_QUALITY');
try {
    putenv('CMS_PUBLIC_THUMB_WEBP_QUALITY=70');
    mediaExpect(splitPublicThumbWebpQuality() === 70, 'Configured thumbnail quality ignored.');
    putenv('CMS_PUBLIC_THUMB_WEBP_QUALITY=100');
    mediaExpect(splitPublicThumbWebpQuality() === 82, 'Invalid thumbnail quality accepted.');
} finally {
    putenv($oldQuality === false ? 'CMS_PUBLIC_THUMB_WEBP_QUALITY' : 'CMS_PUBLIC_THUMB_WEBP_QUALITY=' . $oldQuality);
}

if (function_exists('imagewebp') && (gd_info()['WebP Support'] ?? false)) {
    $rgba = imagecreatetruecolor(2, 2);
    imagealphablending($rgba, false);
    imagesavealpha($rgba, true);
    imagefill($rgba, 0, 0, imagecolorallocatealpha($rgba, 20, 40, 60, 127));
    $compact = splitEncodePublicThumbWebp($rgba);
    imagedestroy($rgba);
    $decoded = is_string($compact) ? imagecreatefromstring($compact) : false;
    mediaExpect($decoded instanceof GdImage && (($decoded === false ? 0 : imagecolorat($decoded, 0, 0)) >> 24 & 0x7f) === 127,
        'WebP thumbnail lost the transparent source pixels.');
    imagedestroy($decoded);
}

$photoReview = ['rights_status' => 'approved', 'catalog_snapshot' => ['legacy_record' => [
    'photoDisplay' => 'night', 'photoLocation' => ['public' => true, 'address' => 'Öffentlicher Ort',
        'precision' => 'Ungefähr', 'latitude' => 53.0, 'longitude' => 8.0,
        'source' => 'https://example.org/map', 'license' => 'Beispiel'],
]]];
mediaExpect(splitPublicPhotoDisplay($photoReview) === 'cms-photo-night', 'Fotodarstellung nicht übernommen.');
mediaExpect(splitPublicPhotoLocation($photoReview)['latitude'] === 53.0, 'Öffentlicher Aufnahmeort fehlt.');
$photoReview['catalog_snapshot']['legacy_record']['photoLocation']['public'] = false;
mediaExpect(splitPublicPhotoLocation($photoReview) === null, 'Privater Aufnahmeort wurde ausgegeben.');
$photoReview['catalog_snapshot']['legacy_record']['photoLocation']['public'] = true;
$photoReview['catalog_snapshot']['legacy_record']['photoLocation']['latitude'] = 999;
mediaExpect(splitPublicPhotoLocation($photoReview) === null, 'Ungültige Koordinate wurde ausgegeben.');
$photoReview['rights_status'] = 'restricted';
mediaExpect(splitPublicPhotoDisplay($photoReview) === '' && splitPublicPhotoLocation($photoReview) === null,
    'Gesperrtes Medium gibt Metadaten aus.');

function mediaReject(callable $operation, string $message): void
{
    try {
        $operation();
    } catch (Throwable) {
        return;
    }
    throw new RuntimeException($message);
}

function mediaRemove(string $path): void
{
    if (is_link($path) || !is_dir($path)) {
        unlink($path);
        return;
    }
    foreach (new FilesystemIterator($path) as $entry) {
        mediaRemove($entry->getPathname());
    }
    rmdir($path);
}

function mediaRequest(
    int $port,
    string $query = '',
    string $session = '',
    string $method = 'GET',
    string $body = ''
): array
{
    $headers = [];
    if ($session !== '') {
        $headers[] = 'Cookie: PHPSESSID=' . $session;
    }
    if ($method === 'POST') {
        $headers[] = 'Content-Type: application/x-www-form-urlencoded';
    }
    $context = stream_context_create(['http' => [
        'method' => $method, 'ignore_errors' => true, 'follow_location' => 0,
        'header' => implode("\r\n", $headers), 'content' => $body,
        'timeout' => 5,
    ]]);
    $body = file_get_contents('http://127.0.0.1:' . $port . '/admin-media.php' . $query, false, $context);
    return [$body, $http_response_header ?? []];
}

function mediaUpload(int $port, string $session, string $name, string $bytes, string $csrf, bool $progress = false): array
{
    $boundary = 'test' . bin2hex(random_bytes(12));
    $body = "--$boundary\r\nContent-Disposition: form-data; name=\"csrf\"\r\n\r\n$csrf\r\n"
        . "--$boundary\r\nContent-Disposition: form-data; name=\"action\"\r\n\r\nupload\r\n"
        . "--$boundary\r\nContent-Disposition: form-data; name=\"image\"; filename=\"$name\"\r\n"
        . "Content-Type: application/octet-stream\r\n\r\n$bytes\r\n--$boundary--\r\n";
    $context = stream_context_create(['http' => [
        'method' => 'POST', 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 10,
        'header' => "Cookie: PHPSESSID=$session\r\nContent-Type: multipart/form-data; boundary=$boundary\r\n"
            . ($progress ? "X-CMS-Upload-Progress: 1\r\n" : ''),
        'content' => $body,
    ]]);
    $response = file_get_contents('http://127.0.0.1:' . $port . '/admin-media.php', false, $context);
    return [$response, $http_response_header ?? []];
}

function mediaCommand(array $arguments): array
{
    $process = proc_open($arguments, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Das Medienwerkzeug konnte nicht gestartet werden.');
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($process), $stdout, $stderr];
}

$root = __DIR__ . DIRECTORY_SEPARATOR . 'split-media-fixture-' . bin2hex(random_bytes(6));
$key = str_repeat('a', 32);
$mediaDir = $root . '/content-data/content/cms/native/media/' . $key;
mkdir($mediaDir, 0700, true);
mkdir($root . '/content-data/site-config', 0700, true);
mkdir($root . '/private/state', 0700, true);
mkdir($root . '/sessions', 0700, true);
$server = null;
try {
    $image = imagecreatetruecolor(1, 1);
    $pixel = imagecolorallocate($image, 40, 80, 120);
    imagesetpixel($image, 0, 0, $pixel);
    ob_start();
    imagepng($image);
    $png = ob_get_clean();
    imagedestroy($image);
    mediaExpect(is_string($png), 'Testbild konnte nicht erstellt werden.');
    $largeImage = imagecreatetruecolor(640, 480);
    ob_start();
    imagepng($largeImage);
    $largePng = ob_get_clean();
    imagedestroy($largeImage);
    mediaExpect(is_string($largePng), 'Großes Testbild konnte nicht erstellt werden.');
    $thumbnail = splitMediaThumbnail($largePng);
    $thumbnailSize = getimagesizefromstring($thumbnail);
    mediaExpect(is_array($thumbnailSize) && $thumbnailSize[0] === 320 && $thumbnailSize[1] === 240,
        'Die kleine Vorschau wurde nicht auf die erwarteten Abmessungen begrenzt.');
    $oversizedHeader = substr_replace($png, pack('N2', 12001, 1), 16, 8);
    mediaReject(static fn () => splitMediaThumbnail($oversizedHeader), 'Zu große Bildkante wurde akzeptiert.');
    file_put_contents($mediaDir . '/original.png', $png);
    $textBytes = "Katalogtest\n";
    file_put_contents($mediaDir . '/notizen.txt', $textBytes);
    $asset = [
        'asset_key' => $key, 'legacy_media_id' => '42', 'deleted' => false,
        'legacy_record' => [
            'title' => '<script>alert(1)</script>', 'altText' => 'Suche',
            'legacyArchiveId' => 8712, 'legacyArchiveFile' => 'altes-archivbild.jpg',
        ],
        'files' => [[
            'path' => 'media/' . $key . '/original.png', 'mime_type' => 'image/png',
            'byte_size' => strlen($png), 'sha256' => hash('sha256', $png),
        ], [
            'path' => 'media/' . $key . '/notizen.txt', 'mime_type' => 'text/plain',
            'byte_size' => strlen($textBytes), 'sha256' => hash('sha256', $textBytes),
        ]],
    ];
    $catalog = ['format' => 'test-media-catalog', 'schema_version' => 1,
        'site_key' => 'test-site', 'assets' => [$asset]];
    $catalogPath = $root . '/content-data/content/cms/media-catalog.json';
    $writeCatalog = static function (array $data) use ($catalogPath): void {
        file_put_contents($catalogPath, json_encode($data, JSON_THROW_ON_ERROR));
    };
    $writeCatalog($catalog);
    $assets = splitMediaCatalog($root, 'test-site', 'test-media-catalog');
    mediaExpect(splitMediaPreview($root, $assets, $key, '0')['bytes'] === $png, 'Vorschau fehlt.');
    mediaReject(fn() => splitMediaCatalog($root, 'wrong-site', 'test-media-catalog'), 'Falsche Site akzeptiert.');
    mediaReject(fn() => splitMediaPreview($root, $assets, '../' . $key, '0'), 'Ungültige Kennung akzeptiert.');
    mediaReject(fn() => splitMediaPreview($root, $assets, $key, '00'), 'Ungültiger Index akzeptiert.');
    $bad = $catalog;
    $bad['schema_version'] = 2;
    $writeCatalog($bad);
    mediaReject(fn() => splitMediaCatalog($root, 'test-site', 'test-media-catalog'), 'Falsche Schemaversion akzeptiert.');
    $bad = $catalog;
    $bad['assets'][0]['legacy_media_id'] = '../42';
    $writeCatalog($bad);
    mediaReject(fn() => splitMediaCatalog($root, 'test-site', 'test-media-catalog'), 'Ungültige Medien-ID akzeptiert.');
    $bad = $catalog;
    $bad['assets'][0]['files'][0]['path'] = 'media/' . $key . '/../other.png';
    $writeCatalog($bad);
    mediaReject(fn() => splitMediaCatalog($root, 'test-site', 'test-media-catalog'), 'Traversal akzeptiert.');
    $bad = $catalog;
    $bad['assets'][] = $asset;
    $writeCatalog($bad);
    mediaReject(fn() => splitMediaCatalog($root, 'test-site', 'test-media-catalog'), 'Doppelte Kennung akzeptiert.');
    file_put_contents($catalogPath, str_repeat(' ', SPLIT_MEDIA_CATALOG_LIMIT + 1));
    mediaReject(fn() => splitMediaCatalog($root, 'test-site', 'test-media-catalog'), 'Zu großer Katalog akzeptiert.');
    $writeCatalog($catalog);
    file_put_contents($mediaDir . '/original.png', $png . 'x');
    mediaReject(fn() => splitMediaPreview($root, $assets, $key, '0'), 'Veränderte Datei akzeptiert.');
    file_put_contents($mediaDir . '/original.png', str_repeat('x', strlen($png)));
    mediaReject(fn() => splitMediaPreview($root, $assets, $key, '0'), 'Veränderter Dateiinhalt akzeptiert.');
    file_put_contents($mediaDir . '/original.png', $png);
    $bad = $assets;
    $bad[0]['files'][0]['sha256'] = str_repeat('0', 64);
    mediaReject(fn() => splitMediaPreview($root, $bad, $key, '0'), 'Falsche Prüfsumme akzeptiert.');
    $bad = $assets;
    $bad[0]['files'][0]['mime_type'] = 'image/jpeg';
    mediaReject(fn() => splitMediaPreview($root, $bad, $key, '0'), 'Falscher MIME-Typ akzeptiert.');
    $bad[0]['files'][0]['mime_type'] = 'image/svg+xml';
    mediaReject(fn() => splitMediaPreview($root, $bad, $key, '0'), 'SVG akzeptiert.');
    $bad = $assets;
    $bad[0]['deleted'] = true;
    mediaReject(fn() => splitMediaPreview($root, $bad, $key, '0'), 'Gelöschtes Medium ausgeliefert.');
    if (function_exists('symlink')) {
        rename($mediaDir . '/original.png', $mediaDir . '/target.png');
        if (@symlink($mediaDir . '/target.png', $mediaDir . '/original.png')) {
            mediaReject(fn() => splitMediaPreview($root, $assets, $key, '0'), 'Symlink akzeptiert.');
            unlink($mediaDir . '/original.png');
        }
        rename($mediaDir . '/target.png', $mediaDir . '/original.png');
    }

    file_put_contents($root . '/content-data/site-config/site.json', json_encode([
        'schema_version' => 1, 'site_id' => 'test-site', 'site_key' => 'test-site',
        'media_catalog_format' => 'test-media-catalog',
        'site_name' => 'Test', 'language' => 'de',
    ], JSON_THROW_ON_ERROR));
    putenv('CMS_INSTANCE_ROOT=' . $root);
    $db = new PDO('sqlite:' . $root . '/private/state/cms.sqlite');
    $db->exec('PRAGMA user_version=1');
    $db->exec('CREATE TABLE cms_instance (site_id TEXT, site_key TEXT, site_name TEXT, core_schema_version INTEGER, data_schema_version INTEGER)');
    $db->exec("INSERT INTO cms_instance VALUES ('test-site','test-site','Test',1,5)");
    $db->exec('CREATE TABLE cms_users (site_id TEXT, user_id TEXT, login_name TEXT, display_name TEXT, password_hash TEXT, status TEXT)');
    $db->exec("INSERT INTO cms_users VALUES ('test-site','editor','editor','Editor','hash','active'), ('test-site','admin','admin','Admin','hash','active'), ('test-site','disabled','disabled','Disabled','hash','disabled'), ('test-site','other','other','Other','hash','active')");
    $db->exec('CREATE TABLE cms_user_roles (site_id TEXT, user_id TEXT, role_key TEXT)');
    $db->exec("INSERT INTO cms_user_roles VALUES ('test-site','editor','editor'), ('test-site','admin','admin'), ('test-site','disabled','admin'), ('test-site','other','viewer')");
    $db->exec('CREATE TABLE cms_audit_events (event_id TEXT, site_id TEXT, actor_id TEXT, action TEXT, object_type TEXT, object_id TEXT, created_at TEXT, details_json TEXT)');
    $db = null;
    $contentDb = new PDO('sqlite:' . $root . '/private/state/content.sqlite');
    $contentDb->exec('PRAGMA user_version=5');
    $contentDb->exec('CREATE TABLE media_assets (site_id TEXT, media_id TEXT, status TEXT, deleted INTEGER, deleted_at TEXT, rights_status TEXT, alt_text TEXT, title TEXT, creator TEXT, license TEXT, storage_key TEXT, media_type TEXT, mime_type TEXT, checksum TEXT, created_at TEXT, metadata_json TEXT, source_url TEXT)');
    $contentDb->exec('CREATE TABLE media_files (site_id TEXT, file_id TEXT, media_id TEXT, variant_key TEXT, storage_key TEXT, mime_type TEXT, byte_size INTEGER, checksum TEXT)');
    $contentDb->exec('CREATE TABLE media_asset_sources (site_id TEXT, media_id TEXT, source_system TEXT, legacy_id TEXT, source_path TEXT)');
    $contentDb->exec('CREATE TABLE media_asset_versions (site_id TEXT, media_version_id TEXT, media_id TEXT, version_no INTEGER, snapshot_json TEXT)');
    $contentDb->exec("CREATE TABLE content_media_usages (site_id TEXT, usage_id TEXT, media_id TEXT, content_id TEXT, version_id TEXT, sort_order INTEGER, usage_role TEXT DEFAULT 'inline')");
    $contentDb->exec('CREATE TABLE content_publications (site_id TEXT, content_id TEXT, version_id TEXT, published_at TEXT, scheduled_at TEXT, expires_at TEXT, route TEXT)');
    $contentDb->exec("CREATE TABLE content_versions (site_id TEXT, version_id TEXT, content_id TEXT, version_no INTEGER, lifecycle TEXT, title TEXT, slug TEXT, summary TEXT, language TEXT NOT NULL, body_format TEXT, body_json TEXT, role_key TEXT, metadata_json TEXT NOT NULL DEFAULT '{}')");
    $contentDb->exec('CREATE TABLE content_items (site_id TEXT, content_id TEXT, deleted_at TEXT)');
    $contentDb->exec('CREATE TABLE content_relations (site_id TEXT, from_content_id TEXT, to_content_id TEXT, relation_type TEXT, sort_order INTEGER, relation_id TEXT)');
    $contentDb->exec('CREATE TABLE content_redirects (site_id TEXT, redirect_id TEXT, old_path TEXT, new_path TEXT, legacy_namespace TEXT, legacy_source_id TEXT, target_content_id TEXT, resolution_status TEXT)');
    $contentDb->exec('CREATE TABLE content_field_values (site_id TEXT, version_id TEXT, field_key TEXT, value_json TEXT, value_status TEXT, source_content_id TEXT)');
    $contentDb->exec('CREATE TABLE content_field_definitions (site_id TEXT, role_key TEXT, field_key TEXT, value_type TEXT, label TEXT, public_visible INTEGER, sensitive INTEGER)');
    $contentDb->exec('CREATE TABLE evidence_links (site_id TEXT, content_id TEXT, source_content_id TEXT, review_status TEXT, block_id TEXT, relation_type TEXT, locator TEXT, evidence_id TEXT)');
    $publishedAt = gmdate('Y-m-d\TH:i:s\Z');
    $fileId = str_repeat('b', 64);
    $contentId = str_repeat('c', 32);
    $versionId = str_repeat('d', 32);
    $redirectId = str_repeat('f', 32);
    $duplicateId = str_repeat('9', 32);
    $contentDb->exec("INSERT INTO content_items VALUES ('test-site', '$contentId', NULL)");
    $contentDb->exec("INSERT INTO content_redirects VALUES ('test-site', '$redirectId', '/alte-adresse', '/frueheres-ziel', 'legacy', '42', NULL, 'unresolved')");
    $contentDb->exec("INSERT INTO content_redirects VALUES ('test-site', '$duplicateId', '/ALTE-adresse/', '/anderes-ziel', 'legacy', '43', NULL, 'unresolved')");
    $contentDb->prepare(
        'INSERT INTO media_assets (site_id, media_id, status, deleted, rights_status, alt_text, title, creator, license) '
        . 'VALUES (:site_id, :media_id, :status, 0, :rights_status, :alt_text, :title, :creator, :license)'
    )->execute([
        'site_id' => 'test-site', 'media_id' => $key, 'status' => 'active',
        'rights_status' => 'approved', 'alt_text' => 'Fixture', 'title' => 'Testbild',
        'creator' => 'Testurheber', 'license' => 'CC BY 4.0',
    ]);
    $contentDb->prepare(
        'INSERT INTO media_files VALUES (:site_id, :file_id, :media_id, :variant_key, :storage_key, :mime_type, :byte_size, :checksum)'
    )->execute([
        'site_id' => 'test-site', 'file_id' => $fileId, 'media_id' => $key,
        'variant_key' => 'original', 'storage_key' => 'media/' . $key . '/original.png', 'mime_type' => 'image/png',
        'byte_size' => strlen($png), 'checksum' => hash('sha256', $png),
    ]);
    $contentDb->prepare(
        'INSERT INTO content_versions (site_id, version_id, content_id, version_no, lifecycle, title, slug, summary, language, body_format, body_json, role_key) '
        . "VALUES (:site_id, :version_id, :content_id, 1, :lifecycle, :title, :slug, NULL, 'de', :body_format, :body_json, :role_key)"
    )->execute([
        'site_id' => 'test-site', 'version_id' => $versionId, 'content_id' => $contentId,
        'lifecycle' => 'published', 'title' => 'Testseite', 'slug' => 'testseite',
        'body_format' => 'plain', 'body_json' => '""', 'role_key' => 'page',
    ]);
    $contentDb->prepare(
        'INSERT INTO content_publications VALUES (:site_id, :content_id, :version_id, :published_at, NULL, NULL, :route)'
    )->execute([
        'site_id' => 'test-site', 'content_id' => $contentId, 'version_id' => $versionId,
        'published_at' => $publishedAt, 'route' => 'test',
    ]);
    $contentDb->prepare(
        'INSERT INTO content_media_usages (site_id, usage_id, media_id, content_id, version_id, sort_order) '
        . 'VALUES (:site_id, :usage_id, :media_id, :content_id, :version_id, 0)'
    )->execute([
        'site_id' => 'test-site', 'usage_id' => str_repeat('e', 32), 'media_id' => $key,
        'content_id' => $contentId, 'version_id' => $versionId,
    ]);
    $contentDb = null;
    session_save_path($root . '/sessions');
    ini_set('session.use_strict_mode', '0');
    foreach (['editor', 'admin', 'disabled', 'other'] as $name) {
        session_id('test' . $name);
        session_start();
        $_SESSION = ['split_admin_user_id' => $name, 'split_password_version' => hash('sha256', 'hash'),
            'split_last_activity' => time(), 'csrf' => 'test-csrf-token'];
        session_write_close();
    }
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    mediaExpect(is_resource($socket), 'Testport nicht verfügbar.');
    $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket);
    putenv('CMS_INSTANCE_ROOT=' . $root);
    $server = proc_open([PHP_BINARY, '-d', 'session.save_path=' . $root . '/sessions',
        '-d', 'error_log=' . $root . '/php-errors.log',
        '-S', '127.0.0.1:' . $port, '-t', dirname(__DIR__) . '/public'],
        [0 => ['pipe', 'r'], 1 => ['file', $root . '/server.log', 'a'], 2 => ['file', $root . '/server.log', 'a']], $pipes);
    mediaExpect(is_resource($server), 'Testserver konnte nicht gestartet werden.');
    fclose($pipes[0]);
    $ready = false;
    for ($i = 0; $i < 50; $i++) {
        $probe = @fsockopen('127.0.0.1', $port);
        if ($probe !== false) {
            fclose($probe);
            $ready = true;
            break;
        }
        usleep(100000);
    }
    mediaExpect($ready, 'Testserver nicht erreichbar.');
    foreach (['', 'testdisabled', 'testother'] as $session) {
        [, $headers] = mediaRequest($port, '?asset=' . $key . '&file=0', $session);
        mediaExpect(str_contains($headers[0], '303'), 'Nicht berechtigter Zugriff wurde nicht abgewiesen.');
        [, $headers] = mediaRequest($port, '?asset=' . $key . '&file=0&thumbnail=1', $session);
        mediaExpect(str_contains($headers[0], '303'), 'Kleine Vorschau war ohne Berechtigung erreichbar.');
    }
    [$body, $headers] = mediaRequest($port, '?q=Suche', 'testeditor');
    mediaExpect(str_contains($headers[0], '200') && str_contains($body, '&lt;script&gt;')
        && !str_contains($body, '<script>') && str_contains($body, 'Freigegeben')
        && str_contains($body, 'href="bilderbibliothek.php"'),
        'Liste, Rechteprüfung oder HTML-Escaping fehlerhaft.');
    mediaExpect(str_contains($body, 'cms-media-grid') && str_contains($body, '<summary>Details und Bearbeitung</summary>')
        && str_contains($body, 'thumbnail=1'), 'Kachelansicht oder zugängliche Details fehlen.');
    mediaExpect(str_contains($body, 'class="cms-media-dialog"')
        && str_contains($body, 'Details öffnen</button>') && str_contains($body, 'data-media-dialog-open')
        && str_contains($body, '<dd>PNG</dd>')
        && str_contains($body, '<dd>TXT</dd>')
        && str_contains($body, '<code>text/plain</code>')
        && str_contains($body, 'Verwendung in Inhalten')
        && str_contains($body, 'Testseite')
        && str_contains($body, 'Route: test')
        && str_contains($body, 'data-media-tabs')
        && str_contains($body, 'Wichtigste Metadaten')
        && str_contains($body, 'class="cms-media-card-usage"'),
        'Dialog, Dateiformate, technische Angaben oder Verwendungsorte fehlen.');
    [$adminBody, $adminHeaders] = mediaRequest($port, '', 'testadmin');
    mediaExpect(str_contains($adminHeaders[0], '200')
        && str_contains($adminBody, 'cms-media-quick-actions')
        && str_contains($adminBody, 'Entwurf</button>')
        && str_contains($adminBody, 'Archiv</button>')
        && str_contains($adminBody, 'data-confirm="Dieses Medium zurückziehen')
        && !str_contains((string) preg_replace('/<[^>]*>/', '', $adminBody), $key),
        'Kompakte Medienaktionen, Statusbestätigung oder Kartenverwendung fehlen.');
    foreach ([
        '?type=image&rights=approved&alt=present&view=list' => '1 Treffer',
        '?type=video' => '0 Treffer',
        '?alt=missing' => '0 Treffer',
        '?rights=restricted' => '0 Treffer',
    ] as $query => $expected) {
        [$filterBody, $filterHeaders] = mediaRequest($port, $query, 'testeditor');
        mediaExpect(str_contains($filterHeaders[0], '200') && str_contains($filterBody, $expected),
            'Medienfilter liefert ein falsches Ergebnis: ' . $query);
    }
    [$filterBody] = mediaRequest($port, '?q=Suche&type=image&rights=approved&view=list', 'testeditor');
    mediaExpect(str_contains($filterBody, 'Medientyp: Bilder entfernen')
        && str_contains($filterBody, 'q=Suche&amp;rights=approved&amp;view=list'),
        'Filterchips fehlen oder entfernen weitere Filter.');
    [, $headers] = mediaRequest($port, '?type[]=image', 'testeditor');
    mediaExpect(str_contains($headers[0], '400'), 'Ungültiger Medienfilter wurde akzeptiert.');
    [$body, $headers] = mediaRequest($port, '?asset=' . $key . '&file=0&thumbnail=1', 'testeditor');
    $thumbnailSize = getimagesizefromstring((string) $body);
    mediaExpect(str_contains($headers[0], '200') && is_array($thumbnailSize)
        && $thumbnailSize[0] === 1 && $thumbnailSize[1] === 1
        && str_contains(strtolower(implode("\n", $headers)), 'cache-control: no-store'),
        'Geschützte kleine Vorschau oder Sicherheitsheader fehlerhaft.');
    [$coverThumbnail, $headers] = mediaRequest($port, '?asset=' . $key . '&file=cover&thumbnail=1', 'testeditor');
    mediaExpect(str_contains($headers[0], '200') && $coverThumbnail === $body,
        'Cover selector should return the same verified thumbnail.');
    [, $headers] = mediaRequest($port, '?asset=' . $key . '&file=cover&thumbnail=1', '');
    mediaExpect(str_contains($headers[0], '303'), 'Cover thumbnail was available without login.');
    foreach (['?asset=' . $key . '&file=cover', '?asset=' . $key . '&file=cover&download=1'] as $invalidCoverRequest) {
        [, $headers] = mediaRequest($port, $invalidCoverRequest, 'testeditor');
        mediaExpect(str_contains($headers[0], '404'), 'Cover selector accepted outside thumbnail mode.');
    }
    foreach (['?asset[]=' . $key . '&file=0', '?asset=' . $key . '&file=00',
        '?asset=' . $key . '&file=0&thumbnail=1&download=1', '?asset=' . $key] as $invalidFileRequest) {
        [, $headers] = mediaRequest($port, $invalidFileRequest, 'testeditor');
        mediaExpect(str_contains($headers[0], '404'), 'Ungültige Einzeldatei-Anfrage wurde akzeptiert.');
    }
    // An unrelated bad upload is still reported by the complete catalog, but a known safe
    // single-file request must not enumerate or validate unrelated uploads.
    $uploadParent = $root . '/content-data/content/cms/uploads';
    $badKey = str_repeat('f', 32);
    $badUpload = $uploadParent . '/' . $badKey;
    mkdir($badUpload, 0700, true);
    file_put_contents($badUpload . '/asset.json', 'invalid-json');
    try {
        [, $headers] = mediaRequest($port, '', 'testeditor');
        mediaExpect(str_contains($headers[0], '503'), 'Kaputter Upload wurde in der Katalogprüfung übergangen.');
        [$singleBody, $headers] = mediaRequest($port, '?asset=' . $key . '&file=0', 'testeditor');
        mediaExpect(str_contains($headers[0], '200') && $singleBody === $png,
            'Einzelfile-Prüfung wurde durch einen unabhängigen Upload blockiert.');
        [, $headers] = mediaRequest($port, '?asset=' . $badKey . '&file=0', 'testeditor');
        mediaExpect(str_contains($headers[0], '503'), 'Beschädigter ausgewählter Upload wurde nicht blockiert.');
    } finally {
        mediaRemove($badUpload);
    }
    $collision = $uploadParent . '/' . $key;
    mkdir($collision, 0700, true);
    try {
        [, $headers] = mediaRequest($port, '?asset=' . $key . '&file=0', 'testeditor');
        mediaExpect(str_contains($headers[0], '503'), 'Kollision zwischen Legacy und Upload wurde nicht gesperrt.');
    } finally {
        mediaRemove($collision);
    }
    $deletedCatalog = $catalog;
    $deletedCatalog['assets'][0]['deleted'] = true;
    $writeCatalog($deletedCatalog);
    [, $headers] = mediaRequest($port, '?asset=' . $key . '&file=0&thumbnail=1', 'testeditor');
    mediaExpect(str_contains($headers[0], '404'), 'Kleine Vorschau für gelöschtes Medium wurde ausgeliefert.');
    $writeCatalog($catalog);
    $databasePath = $root . '/private/state/content.sqlite';
    mediaExpect(rename($databasePath, $databasePath . '.missing'), 'Testdatenbank konnte nicht ausgeblendet werden.');
    try {
        [$withoutDb, $headers] = mediaRequest($port, '?rights=unknown&page=2', 'testeditor');
        mediaExpect(str_contains($headers[0], '200')
            && str_contains($withoutDb, 'Die Mediendatenbank ist nicht verfügbar')
            && !str_contains($withoutDb, '0 Treffer')
            && !str_contains($withoutDb, 'Keine Medien für diese Filter'),
            'Nicht verfügbare Datenbankfilter wurden als reguläre Trefferliste ausgegeben.');
    } finally {
        rename($databasePath . '.missing', $databasePath);
    }
    foreach (['8712', 'altes-archivbild.jpg', 'original.png', hash('sha256', $png)] as $term) {
        [$searchBody, $searchHeaders] = mediaRequest($port, '?q=' . rawurlencode($term), 'testeditor');
        mediaExpect(str_contains($searchHeaders[0], '200') && str_contains($searchBody, '1 Treffer')
            && str_contains($searchBody, '<dt>Historische Archivkennung</dt><dd>8712</dd>')
            && str_contains($searchBody, '<dt>Historischer Archivdateiname</dt><dd>altes-archivbild.jpg</dd>')
            && str_contains($searchBody, '<dt>SHA-256</dt><dd><code>' . hash('sha256', $png) . '</code></dd>'),
            'Die Suche nach Archivzuordnung, Dateiname oder Prüfsumme ist unvollständig.');
    }
    [$body, $headers] = mediaRequest($port, '?asset=' . $key . '&file=0', 'testeditor');
    $headerText = strtolower(implode("\n", $headers));
    mediaExpect(str_contains($headers[0], '200') && $body === $png
        && str_contains($headerText, 'content-type: image/png')
        && str_contains($headerText, 'x-content-type-options: nosniff')
        && str_contains($headerText, "content-security-policy: default-src 'none'; sandbox")
        && str_contains($headerText, 'referrer-policy: no-referrer')
        && str_contains($headerText, 'cache-control: no-store'), 'Vorschau oder Sicherheitsheader fehlerhaft.');
    [$downloadBody, $downloadHeaders] = mediaRequest(
        $port,
        '?asset=' . $key . '&file=1&download=1',
        'testeditor'
    );
    $downloadHeaderText = strtolower(implode("\n", $downloadHeaders));
    mediaExpect(str_contains($downloadHeaders[0], '200') && $downloadBody === $textBytes
        && str_contains($downloadHeaderText, 'content-type: application/octet-stream')
        && str_contains($downloadHeaderText, 'content-disposition: attachment; filename="notizen.txt"')
        && str_contains($downloadHeaderText, "content-security-policy: default-src 'none'; sandbox")
        && str_contains($downloadHeaderText, 'referrer-policy: no-referrer')
        && str_contains($downloadHeaderText, 'x-content-type-options: nosniff'),
        'Der sichere Originaldownload eines nichtmedialen Katalogformats stimmt nicht.');
    [$body, $headers] = mediaRequest($port, '?asset=' . $key . '&file=0', 'testadmin');
    mediaExpect(str_contains($headers[0], '200') && $body === $png, 'Admin-Vorschau fehlgeschlagen.');
    $publicBody = file_get_contents('http://127.0.0.1:' . $port . '/media.php?id=' . $key . '&file=' . $fileId, false,
        stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 5]]));
    $publicHeaders = $http_response_header ?? [];
    mediaExpect(str_contains($publicHeaders[0] ?? '', '200')
        && str_contains(strtolower(implode("\n", $publicHeaders)), 'content-type: image/png')
        && is_string($publicBody) && strlen($publicBody) > 0,
        'Sichere öffentliche Medienausgabe fehlgeschlagen: ' . implode(' | ', $publicHeaders)
            . ' ' . (is_string($publicBody) ? substr($publicBody, 0, 300) : 'keine Antwort')
            . ' ' . (string) file_get_contents($root . '/server.log'));
    $thumbUrl = 'http://127.0.0.1:' . $port . '/media.php?id=' . $key . '&file=' . $fileId . '&thumb=320';
    $thumb = file_get_contents($thumbUrl, false, stream_context_create(['http'=>['ignore_errors'=>true,'timeout'=>5]]));
    $thumbInfo = is_string($thumb) ? getimagesizefromstring($thumb) : false;
    mediaExpect(str_contains(($http_response_header ?? [])[0] ?? '', '200') && is_array($thumbInfo)
        && max($thumbInfo[0], $thumbInfo[1]) <= 320, 'Vorschau fehlt oder überschreitet die Bildgröße.');
    file_get_contents(str_replace('thumb=320','thumb=999',$thumbUrl), false,
        stream_context_create(['http'=>['ignore_errors'=>true,'timeout'=>5]]));
    mediaExpect(str_contains(($http_response_header ?? [])[0] ?? '', '404'), 'Ungültige Vorschaugröße nicht abgewiesen.');
    // A JPEG's source metadata must never be copied into its public rendition.
    $jpegImage = imagecreatetruecolor(640, 480);
    imagefilledrectangle($jpegImage, 0, 0, 639, 479, imagecolorallocate($jpegImage, 40, 100, 170));
    ob_start(); imagejpeg($jpegImage, null, 95); $jpeg = ob_get_clean(); imagedestroy($jpegImage);
    $secret = 'PRIVATE-GPS-EXIF-TEST';
    $metadata = "Exif\0\0" . $secret;
    $jpeg = substr($jpeg, 0, 2) . "\xff\xe1" . pack('n', strlen($metadata) + 2) . $metadata . substr($jpeg, 2);
    $jpegPath = $mediaDir . '/test-private.jpg';
    file_put_contents($jpegPath, $jpeg);
    $testDb = new PDO('sqlite:' . $root . '/private/state/content.sqlite');
    $rewrite = $testDb->prepare('UPDATE media_files SET storage_key=?, mime_type=?, byte_size=?, checksum=? WHERE site_id=? AND file_id=?');
    $rewrite->execute(['media/' . $key . '/test-private.jpg', 'image/jpeg', strlen($jpeg), hash('sha256', $jpeg), 'test-site', $fileId]);
    try {
        $url = 'http://127.0.0.1:' . $port . '/media.php?id=' . $key . '&file=' . $fileId;
        foreach (['' => [640,480], '&thumb=320' => [320,240]] as $suffix => $dimensions) {
            $safe = file_get_contents($url . $suffix, false, stream_context_create(['http'=>['ignore_errors'=>true,'timeout'=>5]]));
            $safeHeaders = strtolower(implode("\n", $http_response_header ?? []));
            $safeSize = is_string($safe) ? getimagesizefromstring($safe) : false;
            mediaExpect(is_string($safe) && str_contains($safeHeaders,'content-type: image/jpeg')
                && str_contains($safeHeaders,'cache-control: no-store') && is_array($safeSize)
                && [$safeSize[0],$safeSize[1]] === $dimensions && !str_contains($safe, $secret)
                && $safe !== $jpeg, 'JPEG rendition not safely re-encoded.');
        }
        $webpOptions = stream_context_create(['http'=>['ignore_errors'=>true,'timeout'=>5,
            'header'=>'Accept: image/avif,image/webp,image/jpeg,*/*;q=0.8']]);
        $fallbackOptions = stream_context_create(['http'=>['ignore_errors'=>true,'timeout'=>5,
            'header'=>'Accept: image/webp;q=0,image/jpeg']]);
        $preferWebp = function_exists('imagewebp') && (gd_info()['WebP Support'] ?? false);
        foreach (['&thumb=320' => [320,240], '&thumb=640' => [640,480], '&thumb=1280' => [640,480]] as $suffix => $dimensions) {
            $safe = file_get_contents($url . $suffix, false, $webpOptions);
            $safeHeaders = strtolower(implode("\n", $http_response_header ?? []));
            $safeSize = is_string($safe) ? getimagesizefromstring($safe) : false;
            $mime = $preferWebp ? 'image/webp' : 'image/jpeg';
            mediaExpect(is_string($safe) && str_contains($safeHeaders,'content-type: ' . $mime)
                && str_contains($safeHeaders,'vary: accept') && str_contains($safeHeaders,'cache-control: no-store')
                && is_array($safeSize) && ($safeSize['mime'] ?? null) === $mime
                && [$safeSize[0],$safeSize[1]] === $dimensions && !str_contains($safe,$secret),
                'Negotiated preview invalid, upscaled or exposed private metadata.');
        }
        $fallback = file_get_contents($url . '&thumb=320', false, $fallbackOptions);
        mediaExpect(is_string($fallback) && str_contains(strtolower(implode("\n", $http_response_header ?? [])), 'content-type: image/jpeg'),
            'Explicitly excluded WebP did not preserve JPEG fallback.');
        $full = file_get_contents($url, false, $webpOptions);
        mediaExpect(is_string($full) && str_contains(strtolower(implode("\n", $http_response_header ?? [])), 'content-type: image/jpeg'),
            'Full-size rendition changed format by negotiation.');
        mediaExpect(file_get_contents($jpegPath) === $jpeg, 'Protected JPEG original was modified.');
        $testDb->prepare("UPDATE media_assets SET rights_status='restricted' WHERE site_id=? AND media_id=?")->execute(['test-site',$key]);
        file_get_contents($url, false, stream_context_create(['http'=>['ignore_errors'=>true,'timeout'=>5]]));
        mediaExpect(str_contains(($http_response_header ?? [])[0] ?? '', '404'), 'Previously served JPEG bypassed current restricted rights.');
        file_get_contents($url . '&thumb=320', false, $webpOptions);
        mediaExpect(str_contains(($http_response_header ?? [])[0] ?? '', '404'), 'Optimized thumbnail bypassed revoked rights.');
    } finally {
        $testDb->prepare("UPDATE media_assets SET rights_status='approved' WHERE site_id=? AND media_id=?")->execute(['test-site',$key]);
        $rewrite->execute(['media/' . $key . '/original.png', 'image/png', strlen($png), hash('sha256', $png), 'test-site', $fileId]);
        $rewrite = null;
        $testDb = null;
        unlink($jpegPath);
    }
    $pageBody = file_get_contents('http://127.0.0.1:' . $port . '/index.php?seite=testseite', false,
        stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 5]]));
    $figurePosition = is_string($pageBody) ? strpos($pageBody, '<figure>') : false;
    $figureHtml = $figurePosition === false ? 'kein figure' : substr($pageBody, $figurePosition, 250);
    mediaExpect(str_contains(($http_response_header ?? [])[0] ?? '', '200')
        && is_string($pageBody) && str_contains($pageBody, 'media.php?id=' . $key)
        && str_contains($pageBody, 'file=' . $fileId),
        'Freigegebenes Bild wurde nicht in der veröffentlichten Seite eingebunden: '
            . implode(' | ', $http_response_header ?? []) . ' '
            . $figureHtml . ' ' . (is_file($root . '/php-errors.log') ? file_get_contents($root . '/php-errors.log') : ''));
    $apiBody = file_get_contents('http://127.0.0.1:' . $port . '/api.php?slug=testseite', false,
        stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 5]]));
    $apiHeaders = $http_response_header ?? [];
    $api = json_decode((string) $apiBody, true, 32, JSON_THROW_ON_ERROR);
    mediaExpect(str_contains($apiHeaders[0] ?? '', '200')
        && str_contains(strtolower(implode("\n", $apiHeaders)), 'content-type: application/json')
        && $api['data']['slug'] === 'testseite'
        && $api['data']['media'][0]['url'] === 'media.php?id=' . $key . '&file=' . $fileId,
        'Die Content-API liefert die veröffentlichte Seite oder ihr freigegebenes Medium nicht korrekt.');
    $health = file_get_contents('http://127.0.0.1:' . $port . '/health.php', false,
        stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 5]]));
    mediaExpect(str_contains(($http_response_header ?? [])[0] ?? '', '200')
        && json_decode((string) $health, true, 8, JSON_THROW_ON_ERROR) === ['status' => 'ok'],
        'Der Bereitschaftscheck liefert nicht den erwarteten Status.');
    $http = static function (string $path, string $session = '', string $method = 'GET', array $data = []) use ($port): array {
        $headers = ['Content-Type: application/x-www-form-urlencoded'];
        if ($session !== '') {
            $headers[] = 'Cookie: PHPSESSID=' . $session;
        }
        $body = file_get_contents('http://127.0.0.1:' . $port . $path, false, stream_context_create(['http' => [
            'method' => $method, 'ignore_errors' => true, 'follow_location' => 0,
            'header' => implode("\r\n", $headers), 'content' => http_build_query($data), 'timeout' => 5,
        ]]));
        return [$body, $http_response_header ?? []];
    };
    [$body, $headers] = $http('/live.php');
    mediaExpect(str_contains($headers[0], '200')
        && json_decode((string) $body, true, 8, JSON_THROW_ON_ERROR) === ['status' => 'ok']
        && str_contains(strtolower(implode("\n", $headers)), 'cache-control: no-store'),
        'Der Liveness-Check liefert nicht den erwarteten Status oder ist cachebar.');
    [, $headers] = $http('/live.php', '', 'POST');
    mediaExpect(str_contains($headers[0], '405')
        && str_contains(strtolower(implode("\n", $headers)), 'allow: get'),
        'Der Liveness-Check akzeptiert unerlaubte Methoden.');
    [$body, $headers] = $http('/api.php?limit=1&offset=0');
    $page = json_decode((string) $body, true, 32, JSON_THROW_ON_ERROR);
    mediaExpect(str_contains($headers[0], '200') && count($page['data']) === 1
        && $page['meta'] === ['limit' => 1, 'offset' => 0, 'has_more' => false],
        'Die HTTP-API liefert keine begrenzte Ergebnisliste.');
    [$body, $headers] = $http('/api.php?slug=testseite&fields=title,media');
    $sparse = json_decode((string) $body, true, 32, JSON_THROW_ON_ERROR);
    mediaExpect(str_contains($headers[0], '200') && array_keys($sparse['data']) === ['title', 'media']
        && $sparse['data']['media'][0]['url'] === 'media.php?id=' . $key . '&file=' . $fileId,
        'Die HTTP-API liefert die ausgewählten Felder oder freigegebenen Medien falsch.');
    [, $headers] = $http('/api.php?fields=title,password_hash');
    mediaExpect(str_contains($headers[0], '400'), 'Die HTTP-API akzeptiert ein nicht öffentliches Feld.');
    [$body, $headers] = $http('/api.php?type=nonexistent&sort=title_asc&fields=slug');
    $filtered = json_decode((string) $body, true, 32, JSON_THROW_ON_ERROR);
    mediaExpect(str_contains($headers[0], '200') && $filtered['data'] === []
        && $filtered['meta'] === ['limit' => 50, 'offset' => 0, 'has_more' => false],
        'Typfilter und Sortierung werden über HTTP nicht korrekt angewendet.');
    [, $headers] = $http('/api.php?limit[]=1');
    mediaExpect(str_contains($headers[0], '400'), 'Die HTTP-API akzeptiert ein ungültiges Limit.');
    [, $headers] = $http('/health.php', '', 'POST');
    mediaExpect(str_contains($headers[0], '405'), 'Bereitschaftscheck akzeptiert unerlaubte Methoden.');
    $healthDatabase = new PDO('sqlite:' . $root . '/private/state/content.sqlite');
    $healthDatabase->exec('PRAGMA user_version=4');
    $healthDatabase = null;
    [$body, $headers] = $http('/health.php');
    mediaExpect(str_contains($headers[0], '503')
        && json_decode((string) $body, true, 8, JSON_THROW_ON_ERROR) === ['status' => 'unavailable']
        && !str_contains((string) $body, $root), 'Bereitschaftsfehler wurde nicht sicher gemeldet.');
    [$body, $headers] = $http('/live.php');
    mediaExpect(str_contains($headers[0], '200')
        && json_decode((string) $body, true, 8, JSON_THROW_ON_ERROR) === ['status' => 'ok'],
        'Ein Datenbankfehler darf den unabhängigen Liveness-Check nicht beeinflussen.');
    $healthDatabase = new PDO('sqlite:' . $root . '/private/state/content.sqlite');
    $healthDatabase->exec('PRAGMA user_version=5');
    $healthDatabase = null;
    [$body, $headers] = $http('/admin-redirects.php', 'testeditor');
    mediaExpect(str_contains($headers[0], '403'), 'Redaktion durfte Weiterleitungen verwalten.');
    [$body, $headers] = $http('/admin-redirects.php', 'testadmin');
    mediaExpect(str_contains($headers[0], '200') && str_contains((string) $body, '/alte-adresse')
        && str_contains((string) $body, '/frueheres-ziel'), 'Importierte Weiterleitung wurde nicht angezeigt.');
    $redirectForm = ['csrf' => 'test-csrf-token', 'seite' => '1', 'redirect_id' => $redirectId,
        'target_id' => $contentId, 'expected_status' => 'unresolved', 'expected_target' => ''];
    [, $headers] = $http('/alte-adresse');
    mediaExpect(str_contains($headers[0], '404'), 'Ungeprüfte alte Adresse wurde weitergeleitet.');
    [, $headers] = $http('/admin-redirects.php', 'testadmin', 'POST', array_replace($redirectForm, ['csrf' => 'invalid']));
    mediaExpect(str_contains($headers[0], '403'), 'Weiterleitung ohne CSRF-Schutz geändert.');
    [, $headers] = $http('/admin-redirects.php', 'testadmin', 'POST', array_replace($redirectForm, ['target_id' => str_repeat('1', 32)]));
    mediaExpect(str_contains($headers[0], '400'), 'Unbekanntes Weiterleitungsziel akzeptiert.');
    [, $headers] = $http('/admin-redirects.php', 'testadmin', 'POST', $redirectForm);
    mediaExpect(str_contains($headers[0], '303'), 'Geprüfte Weiterleitung wurde nicht gespeichert: ' . implode(' | ', $headers));
    [, $headers] = $http('/admin-redirects.php', 'testadmin', 'POST', array_replace($redirectForm, [
        'redirect_id' => $duplicateId,
    ]));
    mediaExpect(str_contains($headers[0], '400'), 'Normalisiert doppelte Weiterleitung wurde akzeptiert.');
    [, $headers] = $http('/alte-adresse');
    mediaExpect(str_contains($headers[0], '302')
        && str_contains(strtolower(implode("\n", $headers)), 'location: /index.php?seite=testseite')
        && str_contains(strtolower(implode("\n", $headers)), 'cache-control: no-store'),
        'Geprüfte Weiterleitung zeigt nicht auf das veröffentlichte interne Ziel: ' . implode(' | ', $headers));
    [, $headers] = $http('/admin-redirects.php', 'testadmin', 'POST', $redirectForm);
    mediaExpect(str_contains($headers[0], '400'), 'Veraltete Weiterleitungszuordnung akzeptiert.');
    $contentDb = new PDO('sqlite:' . $root . '/private/state/content.sqlite');
    $contentDb->exec("UPDATE content_publications SET expires_at = '2000-01-01T00:00:00Z'");
    $contentDb = null;
    [, $headers] = $http('/alte-adresse');
    mediaExpect(str_contains($headers[0], '404'), 'Nicht öffentliches Ziel wurde weitergeleitet.');
    $contentDb = new PDO('sqlite:' . $root . '/private/state/content.sqlite');
    $contentDb->exec('UPDATE content_publications SET expires_at = NULL');
    $contentDb->exec("UPDATE content_items SET deleted_at = '2020-01-01T00:00:00Z'");
    $contentDb = null;
    [, $headers] = $http('/alte-adresse');
    mediaExpect(str_contains($headers[0], '404'), 'Gelöschtes Ziel wurde weitergeleitet.');
    [, $headers] = $http('/api.php?slug=testseite');
    mediaExpect(str_contains($headers[0], '404'), 'Gelöschter Inhalt blieb über die API öffentlich.');
    [, $headers] = $http('/index.php?seite=testseite');
    mediaExpect(str_contains($headers[0], '404'), 'Gelöschter Inhalt blieb auf der Website öffentlich.');
    [, $headers] = $http('/media.php?id=' . $key . '&file=' . $fileId);
    mediaExpect(str_contains($headers[0], '404'), 'Ein ausschließlich gelöschtem Inhalt zugeordnetes Medium blieb öffentlich.');
    $contentDb = new PDO('sqlite:' . $root . '/private/state/content.sqlite');
    $contentDb->exec('UPDATE content_items SET deleted_at = NULL');
    $contentDb = null;
    [, $headers] = $http('/admin-redirects.php', 'testadmin', 'POST', array_replace($redirectForm, [
        'target_id' => '', 'expected_status' => 'resolved', 'expected_target' => $contentId,
    ]));
    mediaExpect(str_contains($headers[0], '303'), 'Weiterleitung konnte nicht deaktiviert werden.');
    [, $headers] = $http('/alte-adresse');
    mediaExpect(str_contains($headers[0], '404'), 'Deaktivierte Weiterleitung blieb aktiv.');
    $cmsCheck = new PDO('sqlite:' . $root . '/private/state/cms.sqlite');
    mediaExpect((int) $cmsCheck->query("SELECT COUNT(*) FROM cms_audit_events WHERE action = 'redirect.change_requested'")->fetchColumn() === 2
        && (int) $cmsCheck->query("SELECT COUNT(*) FROM cms_audit_events WHERE action = 'redirect.changed'")->fetchColumn() === 2,
        'Änderungen an Weiterleitungen wurden nicht vollständig protokolliert.');
    $cmsCheck = null;
    [, $headers] = mediaRequest($port, '?asset=' . $key . '&file=99', 'testeditor');
    mediaExpect(str_contains($headers[0], '404'), 'Unbekannte Datei akzeptiert.');
    file_put_contents($mediaDir . '/original.png', $png . 'x');
    [$body, $headers] = mediaRequest($port, '?asset=' . $key . '&file=0', 'testeditor');
    mediaExpect(str_contains($headers[0] ?? '', '503')
        && str_contains((string) $body, 'vorübergehend nicht verfügbar'),
        'Integritätsfehler wurde nicht sicher abgewiesen.');
    [, $headers] = mediaRequest($port, '?asset=' . $key . '&file=0&thumbnail=1', 'testeditor');
    mediaExpect(str_contains($headers[0], '503'), 'Kleine Vorschau umgeht die Integritätsprüfung.');
    file_put_contents($mediaDir . '/original.png', $png);
    [, $headers] = mediaRequest($port, '?q=' . str_repeat('x', 129), 'testeditor');
    mediaExpect(str_contains($headers[0], '400'), 'Zu lange Suche akzeptiert.');
    $many = $catalog;
    for ($i = 1; $i <= 31; $i++) {
        $many['assets'][] = ['asset_key' => sprintf('%032x', $i), 'legacy_media_id' => (string) (100 + $i),
            'deleted' => false, 'legacy_record' => [], 'files' => []];
    }
    $writeCatalog($many);
    [$body, $headers] = mediaRequest($port, '?page=2', 'testeditor');
    mediaExpect(str_contains($headers[0], '200') && str_contains($body, 'Seite 2 von 2')
        && str_contains($body, 'Medium 130'), 'Seitennavigation fehlerhaft.');
    [$body, $headers] = mediaRequest($port, '?type=other&view=list&page=2', 'testeditor');
    mediaExpect(str_contains($headers[0], '200') && str_contains($body, 'cms-media-list')
        && str_contains($body, 'type=other&amp;view=list&amp;page=1'),
        'Seitennavigation erhält Filter und Ansicht nicht.');
    [, $headers] = mediaRequest($port, '?page=3', 'testeditor');
    mediaExpect(str_contains($headers[0], '404'), 'Ungültige Seite akzeptiert.');
    $organizationForm = ['csrf' => 'test-csrf-token', 'action' => 'organization', 'media_id' => $key,
        'expected_revision' => '', 'folder' => 'Natur & Küste', 'tags' => 'Meer, Stein, MEER'];
    [, $headers] = mediaRequest($port, '', 'testeditor', 'POST', http_build_query($organizationForm));
    mediaExpect(str_contains($headers[0], '403'), 'Redaktion konnte die Medienorganisation ändern.');
    [, $headers] = mediaRequest($port, '', 'testadmin', 'POST',
        http_build_query(array_replace($organizationForm, ['csrf' => 'invalid'])));
    mediaExpect(str_contains($headers[0], '403'), 'Medienorganisation ohne gültigen CSRF-Schutz akzeptiert.');
    [, $headers] = mediaRequest($port, '', 'testadmin', 'POST',
        http_build_query(array_replace($organizationForm, ['media_id' => str_repeat('f', 32)])));
    mediaExpect(str_contains($headers[0], '400'), 'Ein unbekanntes Medium konnte organisiert werden.');
    [, $headers] = mediaRequest($port, '', 'testadmin', 'POST',
        http_build_query(array_replace($organizationForm, ['tags' => implode(',', range(1, 11))])));
    mediaExpect(str_contains($headers[0], '400'), 'Zu viele Schlagwörter wurden akzeptiert.');
    [, $headers] = mediaRequest($port, '', 'testadmin', 'POST', http_build_query($organizationForm));
    mediaExpect(str_contains($headers[0], '303'), 'Ordner und Schlagwörter konnten nicht gespeichert werden.');
    [, $headers] = mediaRequest($port, '', 'testadmin', 'POST', http_build_query($organizationForm));
    mediaExpect(str_contains($headers[0], '400'), 'Ein veralteter Organisationsstand wurde überschrieben.');
    [$body, $headers] = mediaRequest($port, '?folder=' . rawurlencode('Natur & Küste') . '&tag=meer', 'testeditor');
    mediaExpect(str_contains($headers[0], '200') && str_contains($body, $key)
        && str_contains($body, 'Natur &amp; Küste') && !str_contains($body, 'Medium 130'),
        'Ordner- und Schlagwortfilter funktionieren nicht.');
    [$body, $headers] = mediaRequest($port, '?q=Stein', 'testeditor');
    mediaExpect(str_contains($headers[0], '200') && str_contains($body, $key),
        'Die Mediensuche findet Schlagwörter nicht.');
    $orgDb = new PDO('sqlite:' . $root . '/private/state/media-organization.sqlite');
    $org = $orgDb->query("SELECT folder, tags_json, revision FROM media_organization WHERE media_id = '$key'")->fetch(PDO::FETCH_ASSOC);
    mediaExpect(is_array($org) && $org['folder'] === 'Natur & Küste'
        && count(json_decode($org['tags_json'], true, 16, JSON_THROW_ON_ERROR)) === 2,
        'Medienorganisation wurde nicht korrekt gespeichert.');
    $orgDb = null;
    $archiveForm = ['csrf' => 'test-csrf-token', 'action' => 'archive', 'media_id' => $key, 'confirm' => '1'];
    [, $headers] = mediaRequest($port, '', 'testeditor', 'POST', http_build_query($archiveForm));
    mediaExpect(str_contains($headers[0], '403'), 'Redaktion konnte Medien archivieren.');
    [, $headers] = mediaRequest($port, '', 'testadmin', 'POST',
        http_build_query(array_diff_key($archiveForm, ['confirm' => true])));
    mediaExpect(str_contains($headers[0], '400'), 'Medienarchivierung ohne Bestätigung akzeptiert.');
    [, $headers] = mediaRequest($port, '', 'testadmin', 'POST',
        http_build_query(array_replace($archiveForm, ['csrf' => 'invalid'])));
    mediaExpect(str_contains($headers[0], '403'), 'Medienarchivierung ohne CSRF-Schutz akzeptiert.');
    [, $headers] = mediaRequest($port, '', 'testadmin', 'POST', http_build_query($archiveForm));
    mediaExpect(str_contains($headers[0], '303'), 'Verwendetes historisches Medium konnte nicht archiviert werden.');
    [$body] = mediaRequest($port, '?q=' . $key, 'testadmin');
    mediaExpect(!str_contains($body, 'id="medium-' . $key . '"'), 'Archiviertes Medium blieb in der aktiven Liste.');
    [$body, $headers] = mediaRequest($port, '?archive=1&q=' . $key, 'testadmin');
    mediaExpect(str_contains($headers[0], '200') && str_contains($body, 'id="medium-' . $key . '"')
        && str_contains($body, 'Aus Medienarchiv holen') && str_contains($body, 'öffentliche Freigaben bleiben unverändert'),
        'Archiviertes Medium oder Hinweis fehlt im Medienarchiv.');
    [, $headers] = $http('/media.php?id=' . $key . '&file=' . $fileId);
    mediaExpect(str_contains($headers[0], '200'), 'Die Archivierung hat eine öffentliche Medienverwendung verändert.');
    [, $headers] = mediaRequest($port, '', 'testadmin', 'POST', http_build_query($archiveForm));
    mediaExpect(str_contains($headers[0], '400'), 'Ein veralteter Archivierungsstand wurde akzeptiert.');
    [, $headers] = mediaRequest($port, '?archive=1', 'testadmin', 'POST',
        http_build_query(array_replace($archiveForm, ['action' => 'unarchive'])));
    mediaExpect(str_contains($headers[0], '303'), 'Medium konnte nicht aus dem Archiv geholt werden.');
    [$body] = mediaRequest($port, '?q=' . $key, 'testadmin');
    mediaExpect(str_contains($body, 'id="medium-' . $key . '"'), 'Medium fehlt nach dem Wiederherstellen.');
    [, $headers] = mediaRequest($port, '?archive=1&trash=1', 'testadmin');
    mediaExpect(str_contains($headers[0], '400'), 'Archiv und Papierkorb konnten zugleich ausgewählt werden.');
    $organizationForm['expected_revision'] = $org['revision'];
    $organizationForm['folder'] = '';
    $organizationForm['tags'] = '';
    [, $headers] = mediaRequest($port, '', 'testadmin', 'POST', http_build_query($organizationForm));
    mediaExpect(str_contains($headers[0], '303'), 'Ordner und Schlagwörter konnten nicht entfernt werden.');
    [$body] = mediaRequest($port, '?tag=meer', 'testeditor');
    mediaExpect(!str_contains($body, $key), 'Entfernte Schlagwörter blieben im Filter sichtbar.');
    $orgDb = new PDO('sqlite:' . $root . '/private/state/media-organization.sqlite');
    $organizationForm['expected_revision'] = $orgDb->query("SELECT revision FROM media_organization WHERE media_id = '$key'")->fetchColumn();
    $orgDb = null;
    $cmsFault = new PDO('sqlite:' . $root . '/private/state/cms.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $cmsFault->exec("CREATE TRIGGER test_organization_audit_failure BEFORE INSERT ON cms_audit_events "
        . "WHEN NEW.action = 'media.organization_changed' BEGIN SELECT RAISE(FAIL, 'test audit failure'); END");
    try {
        $organizationForm['folder'] = 'Audit-Test';
        [$body, $headers] = mediaRequest($port, '', 'testadmin', 'POST', http_build_query($organizationForm));
        mediaExpect(str_contains($headers[0], '503') && str_contains($body, 'nicht bestätigt')
            && str_contains($body, 'tatsächlichen Stand prüfen'), 'Auditfehler wurde nicht als unbestätigt gemeldet.');
        $orgDb = new PDO('sqlite:' . $root . '/private/state/media-organization.sqlite');
        mediaExpect($orgDb->query("SELECT folder FROM media_organization WHERE media_id = '$key'")->fetchColumn() === 'Audit-Test',
            'Der Test deckt keinen Fehler nach der Speicherung ab.');
        $orgDb = null;
    } finally {
        $cmsFault->exec('DROP TRIGGER test_organization_audit_failure');
        $cmsFault = null;
    }
    [, $headers] = mediaRequest($port, '', 'testeditor', 'POST',
        'csrf=test-csrf-token&media_id=' . $key . '&rights_status=approved&expected_status=approved');
    mediaExpect(str_contains($headers[0], '403'), 'Redaktion konnte Medienrechte ändern.');
    [, $headers] = mediaRequest($port, '?type=image&view=list', 'testadmin', 'POST',
        'csrf=test-csrf-token&media_id=' . $key . '&rights_status=restricted&expected_status=approved');
    mediaExpect(str_contains($headers[0], '303')
        && str_contains(implode("\n", $headers), 'type=image&view=list&selected=' . $key),
        'Admin konnte den Rechtestatus nicht ändern: ' . implode(' | ', $headers)
            . ' ' . (string) file_get_contents($root . '/server.log'));
    [$selectedBody, $selectedHeaders] = mediaRequest($port, '?type=image&view=list&selected=' . $key, 'testadmin');
    mediaExpect(str_contains($selectedHeaders[0], '200')
        && str_contains($selectedBody, 'data-media-selected="true"')
        && str_contains($selectedBody, 'data-media-dialog-open'),
        'Das bearbeitete Medium wird nach dem Speichern nicht geöffnet.');
    $contentDb = new PDO('sqlite:' . $root . '/private/state/content.sqlite');
    $cmsCheck = new PDO('sqlite:' . $root . '/private/state/cms.sqlite');
    mediaExpect($contentDb->query('SELECT rights_status FROM media_assets')->fetchColumn() === 'restricted'
        && (int) $cmsCheck->query("SELECT COUNT(*) FROM cms_audit_events WHERE action = 'media.rights.review'")->fetchColumn() === 1,
        'Rechteprüfung oder Auditprotokoll wurde nicht gespeichert.');
    $reviewPath = $root . '/content-data/content/cms/media-metadata/' . $key . '.json';
    $reviewBytes = file_get_contents($reviewPath);
    $review = json_decode((string) $reviewBytes, true, 64, JSON_THROW_ON_ERROR);
    mediaExpect($review['rights_status'] === 'restricted'
        && $review['catalog_snapshot']['files'][0]['sha256'] === hash('sha256', $png)
        && $review['catalog_snapshot']['legacy_record']['altText'] === 'Suche'
        && (int) $cmsCheck->query("SELECT COUNT(*) FROM cms_audit_events WHERE action = 'media.rights.review_requested'")->fetchColumn() === 1,
        'Die Rechteprüfung oder ihre datenbankunabhängigen Metadaten fehlen.');
    $contentDb = null;
    $cmsCheck = null;
    $restrictedBody = file_get_contents('http://127.0.0.1:' . $port . '/media.php?id=' . $key . '&file=' . $fileId,
        false, stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 5]]));
    mediaExpect(str_contains(($http_response_header ?? [])[0] ?? '', '404'),
        'Eingeschränktes Medium wurde öffentlich ausgeliefert.');
    file_get_contents($thumbUrl, false, stream_context_create(['http'=>['ignore_errors'=>true,'timeout'=>5]]));
    mediaExpect(str_contains(($http_response_header ?? [])[0] ?? '', '404'), 'Vorschaubild trotz zurückgezogener Freigabe öffentlich.');
    $restrictedPage = file_get_contents('http://127.0.0.1:' . $port . '/index.php?seite=testseite', false,
        stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 5]]));
    mediaExpect(is_string($restrictedPage) && !str_contains($restrictedPage, 'media.php?id=' . $key),
        'Eingeschränktes Bild blieb auf der öffentlichen Seite eingebunden.');
    [, $headers] = mediaRequest($port, '', 'testadmin', 'POST',
        'csrf=test-csrf-token&media_id=' . $key . '&rights_status=approved&expected_status=approved');
    mediaExpect(str_contains($headers[0], '400'), 'Eine veraltete Rechteprüfung wurde akzeptiert.');
    $contentDb = new PDO('sqlite:' . $root . '/private/state/content.sqlite');
    $contentDb->exec("UPDATE media_assets SET rights_status = 'approved'");
    $contentDb = null;
    file_get_contents('http://127.0.0.1:' . $port . '/media.php?id=' . $key . '&file=' . $fileId,
        false, stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 5]]));
    mediaExpect(str_contains(($http_response_header ?? [])[0] ?? '', '404'),
        'Ein Widerspruch zwischen Dateistand und Datenbank wurde öffentlich ausgeliefert.');
    [$body, $headers] = mediaRequest($port, '?q=Suche', 'testadmin');
    mediaExpect(str_contains($headers[0], '200') && str_contains((string) $body, 'stimmt nicht mit der Datenbank überein'),
        'Ein widersprüchlicher Medienprüfstand wurde nicht angezeigt.');
    $corruptReview = $review;
    $corruptReview['catalog_snapshot']['files'][0]['sha256'] = 'invalid';
    file_put_contents($reviewPath, json_encode($corruptReview, JSON_THROW_ON_ERROR));
    file_get_contents('http://127.0.0.1:' . $port . '/media.php?id=' . $key . '&file=' . $fileId,
        false, stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 5]]));
    mediaExpect(str_contains(($http_response_header ?? [])[0] ?? '', '503'),
        'Ungültige unabhängige Medienmetadaten wurden nicht ausdrücklich abgewiesen.');
    unlink($reviewPath);
    file_get_contents('http://127.0.0.1:' . $port . '/media.php?id=' . $key . '&file=' . $fileId,
        false, stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 5]]));
    mediaExpect(str_contains(($http_response_header ?? [])[0] ?? '', '404'),
        'Eine fehlende protokollierte Medienprüfung wurde öffentlich ausgeliefert.');
    [$body, $headers] = mediaRequest($port, '?q=Suche', 'testadmin');
    mediaExpect(str_contains($headers[0], '200') && str_contains((string) $body, 'protokollierte Medienprüfung fehlt'),
        'Eine fehlende protokollierte Medienprüfung wurde nicht angezeigt.');
    file_put_contents($reviewPath, $reviewBytes);
    [, $headers] = mediaRequest($port, '', 'testadmin', 'POST',
        'csrf=test-csrf-token&media_id=' . $key . '&rights_status=restricted&expected_status=approved');
    mediaExpect(str_contains($headers[0], '303'), 'Ein widersprüchlicher Prüfstand konnte nicht abgeglichen werden.');
    $contentDb = new PDO('sqlite:' . $root . '/private/state/content.sqlite');
    mediaExpect($contentDb->query('SELECT rights_status FROM media_assets')->fetchColumn() === 'restricted',
        'Der Medienrechte-Abgleich hat die Datenbank nicht aktualisiert.');
    $contentDb = null;
    [$body, $headers] = mediaRequest($port, '?q=Suche', 'testadmin');
    mediaExpect(str_contains($headers[0], '200')
        && preg_match('/name="expected_revision" value="([a-f0-9]{64})"/', (string) $body, $revision) === 1,
        'Das Formular für Medienmetadaten fehlt.');
    $metadataForm = [
        'csrf' => 'test-csrf-token', 'action' => 'metadata', 'media_id' => $key,
        'expected_revision' => $revision[1], 'title' => 'Neuer Titel', 'alt_text' => 'Neuer Alternativtext',
        'creator' => 'Urheber', 'license' => 'Lizenz',
    ];
    [, $headers] = mediaRequest($port, '', 'testeditor', 'POST', http_build_query($metadataForm));
    mediaExpect(str_contains($headers[0], '403'), 'Redaktion konnte Medienmetadaten ändern.');
    [, $headers] = mediaRequest($port, '', 'testadmin', 'POST', http_build_query(
        array_replace($metadataForm, ['csrf' => 'invalid'])
    ));
    mediaExpect(str_contains($headers[0], '403'), 'Medienmetadaten ohne CSRF-Schutz geändert.');
    [, $headers] = mediaRequest($port, '', 'testadmin', 'POST', http_build_query($metadataForm));
    mediaExpect(str_contains($headers[0], '303'), 'Medienmetadaten wurden nicht gespeichert: ' . implode(' | ', $headers));
    [, $headers] = mediaRequest($port, '', 'testadmin', 'POST', http_build_query($metadataForm));
    mediaExpect(str_contains($headers[0], '400'), 'Veraltete Medienmetadaten wurden akzeptiert.');
    $review = json_decode((string) file_get_contents($reviewPath), true, 64, JSON_THROW_ON_ERROR);
    $contentDb = new PDO('sqlite:' . $root . '/private/state/content.sqlite');
    $updatedMedia = $contentDb->query('SELECT title, alt_text, creator, license FROM media_assets')->fetch(PDO::FETCH_ASSOC);
    mediaExpect($updatedMedia === $review['editorial_metadata']
        && $updatedMedia['title'] === 'Neuer Titel'
        && $review['catalog_snapshot']['legacy_record']['altText'] === 'Suche',
        'Medienmetadaten oder historischer Katalogsnapshot gingen verloren.');
    $contentDb = null;
    [, $headers] = mediaRequest($port, '', 'testadmin', 'POST',
        'csrf=test-csrf-token&media_id=' . $key . '&rights_status=approved&expected_status=restricted');
    mediaExpect(str_contains($headers[0], '303'), 'Das Medium konnte nach der Metadatenbearbeitung nicht freigegeben werden.');
    [$body, $headers] = $http('/api.php?slug=testseite');
    $updatedApi = json_decode((string) $body, true, 32, JSON_THROW_ON_ERROR);
    mediaExpect(str_contains($headers[0], '200') && $updatedApi['data']['media'][0]['title'] === 'Neuer Titel',
        'Geprüfte Medienmetadaten wurden nicht öffentlich ausgegeben.');
    $contentDb = new PDO('sqlite:' . $root . '/private/state/content.sqlite');
    $contentDb->exec("UPDATE media_assets SET title = 'Abweichung'");
    $contentDb = null;
    [, $headers] = $http('/media.php?id=' . $key . '&file=' . $fileId);
    mediaExpect(str_contains($headers[0], '404'), 'Ein widersprüchlicher Metadatenstand blieb öffentlich.');
    [$body, $headers] = mediaRequest($port, '?q=Suche', 'testadmin');
    mediaExpect(str_contains($headers[0], '200') && str_contains((string) $body, 'weichen von der Datenbank ab')
        && preg_match('/name="expected_revision" value="([a-f0-9]{64})"/', (string) $body, $reconcileRevision) === 1,
        'Der Metadatenkonflikt wurde nicht zur Prüfung angezeigt.');
    $metadataForm['expected_revision'] = $reconcileRevision[1];
    [, $headers] = mediaRequest($port, '', 'testadmin', 'POST', http_build_query($metadataForm));
    mediaExpect(str_contains($headers[0], '303'), 'Medienmetadaten konnten nicht abgeglichen werden.');
    [, $headers] = $http('/media.php?id=' . $key . '&file=' . $fileId);
    mediaExpect(str_contains($headers[0], '200'), 'Das abgeglichene freigegebene Medium blieb gesperrt.');
    [$body] = mediaRequest($port, '?q=Suche', 'testadmin');
    mediaExpect(preg_match('/name="expected_revision" value="([a-f0-9]{64})"/', (string) $body, $failureRevision) === 1,
        'Für den Fehlerfall fehlt eine aktuelle Medienrevision.');
    $contentDb = new PDO('sqlite:' . $root . '/private/state/content.sqlite');
    $contentDb->exec("CREATE TRIGGER test_metadata_failure BEFORE UPDATE OF title ON media_assets "
        . "BEGIN SELECT RAISE(IGNORE); END");
    $contentDb = null;
    $metadataForm['expected_revision'] = $failureRevision[1];
    $metadataForm['title'] = 'Nach Fehler';
    [, $headers] = mediaRequest($port, '', 'testadmin', 'POST', http_build_query($metadataForm));
    mediaExpect(str_contains($headers[0], '503'), 'Ein fehlgeschlagener Datenbankschritt wurde nicht gemeldet.');
    [, $headers] = $http('/media.php?id=' . $key . '&file=' . $fileId);
    mediaExpect(str_contains($headers[0], '404'), 'Das Medium blieb nach fehlgeschlagenem Datenbankschritt öffentlich.');
    [$body, $headers] = mediaRequest($port, '?q=Suche', 'testadmin');
    mediaExpect(str_contains($headers[0], '200') && str_contains((string) $body, 'value="Nach Fehler"')
        && str_contains((string) $body, 'weichen von der Datenbank ab'),
        'Der unabhängige Metadatenstand blieb nach dem Fehler nicht sichtbar.');
    $contentDb = new PDO('sqlite:' . $root . '/private/state/content.sqlite');
    $contentDb->exec('DROP TRIGGER test_metadata_failure');
    $contentDb = null;
    [, $headers] = mediaRequest($port, '', 'testadmin', 'POST', http_build_query($metadataForm));
    mediaExpect(str_contains($headers[0], '303'), 'Der fehlgeschlagene Metadatenabgleich konnte nicht wiederholt werden.');
    [$body, $headers] = $http('/api.php?slug=testseite');
    $updatedApi = json_decode((string) $body, true, 32, JSON_THROW_ON_ERROR);
    mediaExpect(str_contains($headers[0], '200') && $updatedApi['data']['media'][0]['title'] === 'Nach Fehler',
        'Die Medienmetadaten wurden nach der Wiederholung nicht öffentlich zugänglich.');
    [, $headers] = mediaUpload($port, '', 'bild.png', $png, 'test-csrf-token');
    mediaExpect(str_contains($headers[0], '303'), 'Ein anonymer Upload wurde nicht zur Anmeldung umgeleitet.');
    [, $headers] = mediaUpload($port, 'testeditor', 'bild.png', $png, 'test-csrf-token');
    mediaExpect(str_contains($headers[0], '403'), 'Ein Redaktionskonto konnte ein Medium hochladen.');
    [, $headers] = mediaUpload($port, 'testadmin', 'bild.png', $png, 'invalid');
    mediaExpect(str_contains($headers[0], '403'), 'Ein Upload ohne CSRF-Schutz wurde akzeptiert.');
    [, $headers] = mediaUpload($port, 'testadmin', 'bild.png', '<svg onload="alert(1)"/>', 'test-csrf-token');
    mediaExpect(str_contains($headers[0], '400'), 'Ein SVG wurde als Bild hochgeladen.');
    [, $headers] = mediaUpload($port, 'testadmin', 'bild.png', 'keine Bilddatei', 'test-csrf-token');
    mediaExpect(str_contains($headers[0], '400'), 'Eine gefälschte Bilddatei wurde akzeptiert.');
    $wideImage = imagecreatetruecolor(8001, 1);
    ob_start();
    imagepng($wideImage);
    $widePng = ob_get_clean();
    imagedestroy($wideImage);
    mediaExpect(is_string($widePng), 'Das Testbild für die Abmessungsgrenze fehlt.');
    [, $headers] = mediaUpload($port, 'testadmin', 'gross.png', $widePng, 'test-csrf-token');
    mediaExpect(str_contains($headers[0], '400'), 'Ein Bild mit übergroßen Abmessungen wurde akzeptiert.');
    [, $headers] = mediaUpload($port, 'testeditor', 'bild.png', $png, 'test-csrf-token', true);
    mediaExpect(str_contains($headers[0], '403'), 'Der Fortschrittsupload umging die Rollenprüfung.');
    [, $headers] = mediaUpload($port, 'testadmin', 'ungueltig.png', 'keine Bilddatei', 'test-csrf-token', true);
    mediaExpect(str_contains($headers[0], '400'), 'Der Fortschrittsupload akzeptierte eine ungültige Bilddatei.');
    [, $headers] = mediaUpload($port, 'testadmin', 'neues-bild.png', $png, 'test-csrf-token');
    mediaExpect(str_contains($headers[0], '303'), 'Der Bildupload ist fehlgeschlagen: '
        . implode(' | ', $headers) . ' ' . (string) file_get_contents($root . '/server.log'));
    $contentDb = new PDO('sqlite:' . $root . '/private/state/content.sqlite');
    $uploaded = $contentDb->query("SELECT media_id, rights_status, metadata_json FROM media_assets WHERE title = 'neues-bild.png'")
        ->fetch(PDO::FETCH_ASSOC);
    mediaExpect(is_array($uploaded) && $uploaded['rights_status'] === 'unverified', 'Der Upload wurde vorzeitig freigegeben.');
    $uploadedId = $uploaded['media_id'];
    $uploadedFile = $contentDb->query("SELECT file_id FROM media_files WHERE media_id = '$uploadedId'")
        ->fetchColumn();
    $contentDb = null;
    $uploadAsset = splitUploadedMediaAsset($root, 'test-site', $uploadedId);
    mediaExpect($uploadAsset['legacy_media_id'] === null && $uploadAsset['files'][0]['sha256'] === hash('sha256', $png)
        && splitMediaPreview($root, [$uploadAsset], $uploadedId, '0')['bytes'] === $png,
        'Upload-Datei oder unabhängige Metadaten fehlen.');
    [, $headers] = $http('/media.php?id=' . $uploadedId . '&file=' . $uploadedFile);
    mediaExpect(str_contains($headers[0], '404'), 'Ein ungeprüfter Upload war öffentlich erreichbar.');
    // A native upload has no legacy numeric mapping; direct references still use the same release gate.
    $nativeUsage = bin2hex(random_bytes(16));
    $nativeBody = "Text vor dem nativen Bild.\n\n![Kontextbeschreibung](media:" . $uploadedId . ")\n\nText danach.";
    $contentDb = new PDO('sqlite:' . $root . '/private/state/content.sqlite');
    $contentDb->prepare('UPDATE content_versions SET body_format = ?, body_json = ? WHERE version_id = ?')
        ->execute(['structured', json_encode($nativeBody, JSON_THROW_ON_ERROR), $versionId]);
    $contentDb->prepare('INSERT INTO content_media_usages (site_id, usage_id, media_id, content_id, version_id, sort_order) VALUES (?,?,?,?,?,?)')
        ->execute(['test-site', $nativeUsage, $uploadedId, $contentId, $versionId, 1]);
    $contentDb = null;
    [$nativePage, $nativeHeaders] = $http('/index.php?seite=testseite');
    [$nativeGallery] = $http('/gallery.php?seite=testseite');
    mediaExpect(str_contains($nativeHeaders[0], '200') && str_contains($nativePage, 'Bildverweis noch nicht freigegeben.')
        && !str_contains($nativePage, 'media.php?id=' . $uploadedId)
        && !str_contains($nativeGallery, 'media.php?id=' . $uploadedId),
        'Verknüpfter, aber ungeprüfter nativer Bildverweis erschien öffentlich.');

    [, $headers] = mediaRequest($port, '', 'testadmin', 'POST',
        'csrf=test-csrf-token&media_id=' . $uploadedId . '&rights_status=approved&expected_status=unverified');
    mediaExpect(str_contains($headers[0], '303'), 'Die Upload-Rechte konnten nicht geprüft werden.');
    [$nativePage, $nativeHeaders] = $http('/index.php?seite=testseite');
    [$nativeGallery, $nativeGalleryHeaders] = $http('/gallery.php?seite=testseite');
    $nativeUrl = 'media.php?id=' . $uploadedId . '&amp;file=' . $uploadedFile;
    mediaExpect(str_contains($nativeHeaders[0], '200') && str_contains($nativeGalleryHeaders[0], '200')
        && substr_count($nativePage, $nativeUrl) === 1 && substr_count($nativeGallery, $nativeUrl) === 1
        && str_contains($nativePage, 'alt="Kontextbeschreibung"') && str_contains($nativeGallery, 'alt="Kontextbeschreibung"')
        && strpos($nativePage, 'Text vor dem nativen Bild.') < strpos($nativePage, $nativeUrl)
        && strpos($nativePage, $nativeUrl) < strpos($nativePage, 'Text danach.'),
        'Freigegebener nativer Upload fehlt an der richtigen Textposition oder in der Galerie.');
    $contentDb = new PDO('sqlite:' . $root . '/private/state/content.sqlite');
    $contentDb->prepare('DELETE FROM content_media_usages WHERE site_id = ? AND usage_id = ?')
        ->execute(['test-site', $nativeUsage]);
    $contentDb = null;
    [$nativePage] = $http('/index.php?seite=testseite');
    [$nativeGallery] = $http('/gallery.php?seite=testseite');
    mediaExpect(str_contains($nativePage, 'Bildverweis noch nicht freigegeben.')
        && !str_contains($nativePage, 'media.php?id=' . $uploadedId)
        && !str_contains($nativeGallery, 'media.php?id=' . $uploadedId),
        'Freigegebenes, aber nicht verknüpftes natives Medium erschien öffentlich.');
    $contentDb = new PDO('sqlite:' . $root . '/private/state/content.sqlite');
    $contentDb->prepare('UPDATE content_versions SET body_format = ?, body_json = ? WHERE version_id = ?')
        ->execute(['plain', '""', $versionId]);
    $contentDb = null;

    [$body, $headers] = mediaRequest($port, '?q=neues-bild.png', 'testadmin');
    mediaExpect(str_contains($headers[0], '200')
        && preg_match('/name="expected_revision" value="([a-f0-9]{64})"/', (string) $body, $uploadRevision) === 1,
        'Die Upload-Metadaten sind nicht bearbeitbar.');
    [, $headers] = mediaRequest($port, '', 'testadmin', 'POST', http_build_query([
        'csrf' => 'test-csrf-token', 'action' => 'metadata', 'media_id' => $uploadedId,
        'expected_revision' => $uploadRevision[1], 'title' => 'Gesicherter Titel', 'alt_text' => 'Bildbeschreibung',
        'creator' => 'Urheber', 'license' => 'Lizenz',
    ]));
    mediaExpect(str_contains($headers[0], '303'), 'Die Upload-Metadaten wurden nicht gespeichert.');
    $trashForm = ['csrf' => 'test-csrf-token', 'action' => 'trash', 'media_id' => $uploadedId, 'confirm' => '1'];
    [, $headers] = mediaRequest($port, '', 'testeditor', 'POST', http_build_query($trashForm));
    mediaExpect(str_contains($headers[0], '403'), 'Redaktion konnte einen Upload in den Papierkorb verschieben.');
    [, $headers] = mediaRequest($port, '', 'testadmin', 'POST', http_build_query(array_diff_key($trashForm, ['confirm' => true])));
    mediaExpect(str_contains($headers[0], '400'), 'Ein Upload wurde ohne Bestätigung verschoben.');
    [, $headers] = mediaRequest($port, '', 'testadmin', 'POST',
        http_build_query(array_replace($trashForm, ['csrf' => 'invalid'])));
    mediaExpect(str_contains($headers[0], '403'), 'Medienpapierkorb ohne gültigen CSRF-Schutz akzeptiert.');
    [, $headers] = mediaRequest($port, '', 'testadmin', 'POST',
        http_build_query(array_replace($trashForm, ['media_id' => $key])));
    mediaExpect(str_contains($headers[0], '400'), 'Ein historisches Medium wurde in den Upload-Papierkorb verschoben.');
    [, $headers] = mediaRequest($port, '', 'testadmin', 'POST', http_build_query($trashForm));
    mediaExpect(str_contains($headers[0], '303'), 'Ein ungenutzter Upload konnte nicht verschoben werden.');
    [$body] = mediaRequest($port, '?q=Gesicherter%20Titel', 'testadmin');
    mediaExpect(!str_contains($body, $uploadedId), 'Ein Upload im Papierkorb blieb in der aktiven Liste sichtbar.');
    [$body, $headers] = mediaRequest($port, '?trash=1', 'testadmin');
    mediaExpect(str_contains($headers[0], '200') && str_contains($body, $uploadedId)
        && str_contains($body, 'Upload wiederherstellen'), 'Der verschobene Upload fehlt im Papierkorb.');
    $document = new DOMDocument();
    $oldErrors = libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">' . $body);
    libxml_clear_errors();
    libxml_use_internal_errors($oldErrors);
    $xpath = new DOMXPath($document);
    mediaExpect($xpath->query('//form//form')->length === 0, 'Der Papierkorb erzeugt verschachtelte Formulare.');
    [, $headers] = mediaRequest($port, '?asset=' . $uploadedId . '&file=0', 'testeditor');
    mediaExpect(str_contains($headers[0], '404'), 'Ein Upload im Papierkorb blieb in der Vorschau sichtbar.');
    [, $headers] = $http('/media.php?id=' . $uploadedId . '&file=' . $uploadedFile);
    mediaExpect(str_contains($headers[0], '404'), 'Ein Upload im Papierkorb blieb öffentlich erreichbar.');
    $databasePath = $root . '/private/state/content.sqlite';
    mediaExpect(rename($databasePath, $databasePath . '.missing'), 'Die Testdatenbank konnte nicht ausgeblendet werden.');
    try {
        [$body, $headers] = mediaRequest($port, '?trash=1', 'testadmin');
        mediaExpect(str_contains($headers[0], '200') && str_contains($body, 'Papierkorb und Bearbeitung stehen derzeit nicht zur Verfügung')
            && !str_contains($body, 'Keine Uploads im Papierkorb'), 'Ein nicht verfügbarer Papierkorb wurde als leer angezeigt.');
        [, $headers] = mediaRequest($port, '?asset=' . $uploadedId . '&file=0', 'testeditor');
        mediaExpect(str_contains($headers[0], '503'), 'Ein Upload wurde ohne prüfbaren Status angezeigt.');
    } finally {
        rename($databasePath . '.missing', $databasePath);
    }
    [, $headers] = mediaRequest($port, '?trash=1', 'testeditor', 'POST',
        http_build_query(array_replace($trashForm, ['action' => 'restore'])));
    mediaExpect(str_contains($headers[0], '403'), 'Redaktion konnte einen Upload wiederherstellen.');
    [, $headers] = mediaRequest($port, '?trash=1', 'testadmin', 'POST',
        http_build_query(array_replace($trashForm, ['action' => 'restore'])));
    mediaExpect(str_contains($headers[0], '303'), 'Der Upload konnte nicht wiederhergestellt werden.');
    $contentDb = new PDO('sqlite:' . $root . '/private/state/content.sqlite');
    $restoredTrash = $contentDb->query("SELECT status, deleted, rights_status FROM media_assets WHERE media_id = '$uploadedId'")
        ->fetch(PDO::FETCH_ASSOC);
    mediaExpect(is_array($restoredTrash) && $restoredTrash['status'] === 'active' && (int) $restoredTrash['deleted'] === 0
        && $restoredTrash['rights_status'] === 'approved', 'Der Uploadstatus oder die Rechte wurden nicht korrekt wiederhergestellt.');
    $contentDb = null;
    $contentDb = new PDO('sqlite:' . $root . '/private/state/content.sqlite');
    $contentDb->prepare(
        'INSERT INTO content_media_usages (site_id, usage_id, media_id, content_id, version_id, sort_order) '
        . 'VALUES (:site, :usage, :media, :content, :version, 1)'
    )->execute(['site' => 'test-site', 'usage' => str_repeat('8', 32), 'media' => $uploadedId,
        'content' => $contentId, 'version' => $versionId]);
    $contentDb = null;
    [, $headers] = mediaRequest($port, '', 'testadmin', 'POST', http_build_query($trashForm));
    mediaExpect(str_contains($headers[0], '400'), 'Ein einer Fassung zugeordnetes Medium konnte verschoben werden.');
    [, $headers] = $http('/media.php?id=' . $uploadedId . '&file=' . $uploadedFile);
    mediaExpect(str_contains($headers[0], '200'), 'Ein freigegebener, verwendeter Upload wurde nicht ausgeliefert.');
    $manifestPath = $root . '/content-data/content/cms/uploads/' . $uploadedId . '/asset.json';
    $manifestBytes = file_get_contents($manifestPath);
    file_put_contents($manifestPath, str_replace('neues-bild.png', 'abweichung.png', $manifestBytes));
    [, $headers] = $http('/media.php?id=' . $uploadedId . '&file=' . $uploadedFile);
    mediaExpect(str_contains($headers[0], '404'), 'Ein Upload mit verändertem Prüfstand blieb öffentlich.');
    file_put_contents($manifestPath, $manifestBytes);
    rename($manifestPath, $manifestPath . '.missing');
    [, $headers] = $http('/media.php?id=' . $uploadedId . '&file=' . $uploadedFile);
    mediaExpect(str_contains($headers[0], '404'), 'Ein Upload ohne Metadaten blieb öffentlich.');
    rename($manifestPath . '.missing', $manifestPath);
    $recovery = [PHP_BINARY, dirname(__DIR__) . '/core/bin/recover-upload-media.php', $root, '--dry-run'];
    $uploadPath = $root . '/content-data/content/cms/' . $uploadAsset['files'][0]['path'];
    $uploadReviewPath = $root . '/content-data/content/cms/media-metadata/' . $uploadedId . '.json';
    rename($uploadReviewPath, $uploadReviewPath . '.missing');
    $auditDb = new PDO('sqlite:' . $root . '/private/state/cms.sqlite');
    $auditDb->prepare(
        "UPDATE cms_audit_events SET action = 'test.hidden' "
        . "WHERE object_id = :media AND action = 'media.rights.review_requested'"
    )->execute(['media' => $uploadedId]);
    $auditDb = null;
    [, $headers] = $http('/media.php?id=' . $uploadedId . '&file=' . $uploadedFile);
    mediaExpect(str_contains($headers[0], '404'),
        'Ein Upload ohne Rechteprüfstand wurde bei fehlendem Auditprotokoll ausgeliefert.');
    $auditDb = new PDO('sqlite:' . $root . '/private/state/cms.sqlite');
    $auditDb->prepare("UPDATE cms_audit_events SET action = 'media.rights.review_requested' "
        . "WHERE object_id = :media AND action = 'test.hidden'")->execute(['media' => $uploadedId]);
    $auditDb = null;
    [$code] = mediaCommand($recovery);
    mediaExpect($code !== 0, 'Ein fehlender protokollierter Upload-Rechteprüfstand wurde übergangen.');
    rename($uploadReviewPath . '.missing', $uploadReviewPath);
    $contentDb = new PDO('sqlite:' . $root . '/private/state/content.sqlite');
    $contentDb->prepare("UPDATE media_assets SET storage_key = 'abweichung' WHERE media_id = :media")
        ->execute(['media' => $uploadedId]);
    $contentDb = null;
    [$code] = mediaCommand($recovery);
    mediaExpect($code !== 0, 'Ein widersprüchlicher vorhandener Upload wurde überschrieben.');
    $contentDb = new PDO('sqlite:' . $root . '/private/state/content.sqlite');
    $contentDb->prepare('UPDATE media_assets SET storage_key = :storage WHERE media_id = :media')
        ->execute(['storage' => $uploadedId, 'media' => $uploadedId]);
    $contentDb = null;
    file_put_contents($uploadPath, $png . 'x');
    [$code] = mediaCommand($recovery);
    mediaExpect($code !== 0, 'Ein veränderter Upload wurde zur Wiederherstellung akzeptiert.');
    file_put_contents($uploadPath, $png);
    $contentDb = new PDO('sqlite:' . $root . '/private/state/content.sqlite');
    $contentDb->prepare('DELETE FROM media_files WHERE media_id = :media')->execute(['media' => $uploadedId]);
    $contentDb->prepare('DELETE FROM media_assets WHERE media_id = :media')->execute(['media' => $uploadedId]);
    $contentDb = null;
    [$code, $dryOutput, $error] = mediaCommand($recovery);
    $dryRecovery = $code === 0 ? json_decode($dryOutput, true, 16, JSON_THROW_ON_ERROR) : null;
    mediaExpect($code === 0 && $dryRecovery['restore'] === 1,
        'Der Upload wurde ohne Datenbank nicht zur Wiederherstellung erkannt: ' . $error);
    $recovery[3] = '--apply';
    [$code, $applyOutput, $error] = mediaCommand($recovery);
    $applyRecovery = $code === 0 ? json_decode($applyOutput, true, 16, JSON_THROW_ON_ERROR) : null;
    $contentDb = new PDO('sqlite:' . $root . '/private/state/content.sqlite');
    $restored = $contentDb->query("SELECT title, alt_text, rights_status FROM media_assets WHERE media_id = '$uploadedId'")
        ->fetch(PDO::FETCH_ASSOC);
    $contentDb = null;
    mediaExpect($code === 0 && $applyRecovery['restore'] === 1 && is_array($restored)
        && $restored['title'] === 'Gesicherter Titel' && $restored['alt_text'] === 'Bildbeschreibung'
        && $restored['rights_status'] === 'unverified',
        'Der Upload wurde nicht sicher wiederhergestellt: ' . $error);
    [, $headers] = $http('/media.php?id=' . $uploadedId . '&file=' . $uploadedFile);
    mediaExpect(str_contains($headers[0], '404'), 'Die Wiederherstellung gab Upload-Rechte automatisch frei.');
    [$code, $repeatOutput, $error] = mediaCommand($recovery);
    $repeatRecovery = $code === 0 ? json_decode($repeatOutput, true, 16, JSON_THROW_ON_ERROR) : null;
    mediaExpect($code === 0 && $repeatRecovery['restore'] === 0 && $repeatRecovery['already_present'] === 1,
        'Die Upload-Wiederherstellung ist nicht wiederholbar: ' . $error);
    [, $headers] = mediaRequest($port, '', 'testadmin', 'POST',
        'csrf=test-csrf-token&media_id=' . $uploadedId . '&rights_status=approved&expected_status=unverified');
    mediaExpect(str_contains($headers[0], '303'), 'Der wiederhergestellte Upload konnte nicht erneut geprüft werden.');
    [, $headers] = $http('/media.php?id=' . $uploadedId . '&file=' . $uploadedFile);
    mediaExpect(str_contains($headers[0], '200'), 'Der erneut geprüfte Upload blieb gesperrt.');
    $contentDb = new PDO('sqlite:' . $root . '/private/state/content.sqlite');
    $contentDb->exec("CREATE TRIGGER test_upload_failure BEFORE INSERT ON media_files "
        . "BEGIN SELECT RAISE(FAIL, 'test failure'); END");
    $contentDb = null;
    [, $headers] = mediaUpload($port, 'testadmin', 'fehlgeschlagen.png', $png, 'test-csrf-token');
    mediaExpect(str_contains($headers[0], '503'), 'Ein fehlgeschlagener Upload wurde nicht gemeldet.');
    $contentDb = new PDO('sqlite:' . $root . '/private/state/content.sqlite');
    mediaExpect((int) $contentDb->query(
        "SELECT COUNT(*) FROM media_assets WHERE title = 'fehlgeschlagen.png'"
    )->fetchColumn() === 0, 'Ein fehlgeschlagener Upload blieb in der Datenbank zurück.');
    $contentDb->exec('DROP TRIGGER test_upload_failure');
    $contentDb = null;
    [$body, $headers] = mediaRequest($port, '', 'testadmin');
    mediaExpect(str_contains($headers[0], '200') && str_contains((string) $body, 'unvollständige Uploads'),
        'Der liegengebliebene Upload wurde nicht angezeigt.');
    [$code, $pendingOutput] = mediaCommand($recovery);
    $pendingRecovery = $code === 0 ? json_decode($pendingOutput, true, 16, JSON_THROW_ON_ERROR) : null;
    mediaExpect($code === 0 && $pendingRecovery['pending'] === 1,
        'Das Wiederherstellungswerkzeug verschwieg einen unvollständigen Upload.');
    [$response, $headers] = mediaUpload($port, 'testadmin', 'fortschritt.png', $png, 'test-csrf-token', true);
    mediaExpect(str_contains($headers[0], '204') && $response === '',
        'Der erfolgreiche Fortschrittsupload wurde nicht eindeutig bestätigt.');
    [$body, $headers] = mediaRequest($port, '?q=fortschritt.png', 'testadmin');
    mediaExpect(str_contains($headers[0], '200') && str_contains((string) $body, 'fortschritt.png')
        && str_contains((string) $body, 'data-media-upload'),
        'Der Fortschrittsupload wurde nicht gespeichert oder das Upload-Formular fehlt.');
    $attachments = [
        'test.mp3' => [file_get_contents(__DIR__ . '/fixtures/theme-test-audio.mp3'), 'audio/mpeg', '<audio controls'],
        'test.mp4' => [file_get_contents(__DIR__ . '/fixtures/theme-test-video.mp4'), 'video/mp4', '<video controls'],
        'test.pdf' => ["%PDF-1.4\n1 0 obj<<>>endobj\n%%EOF\n", 'application/pdf', 'PDF herunterladen'],
    ];
    [, $headers] = mediaUpload($port, 'testadmin', 'broken.pdf', '%PDF-1.4 ohne Ende', 'test-csrf-token');
    mediaExpect(str_contains($headers[0], '400'), 'Ein unvollständiges PDF wurde akzeptiert.');
    foreach ($attachments as $name => [$bytes, $mime, $markup]) {
        mediaExpect(is_string($bytes), 'Die Mediendatei für den Test fehlt.');
        [, $headers] = mediaUpload($port, 'testadmin', $name, $bytes, 'test-csrf-token');
        mediaExpect(str_contains($headers[0], '303'), 'Mediendatei konnte nicht hochgeladen werden: ' . $name);
        $contentDb = new PDO('sqlite:' . $root . '/private/state/content.sqlite');
        $query = $contentDb->prepare('SELECT a.media_id, f.file_id, a.rights_status FROM media_assets a '
            . 'JOIN media_files f ON f.site_id = a.site_id AND f.media_id = a.media_id WHERE a.title = :title');
        $query->execute(['title' => $name]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        $query = null;
        $contentDb = null;
        mediaExpect(is_array($row) && $row['rights_status'] === 'unverified', 'Neuer Upload war nicht ungeprüft.');
        $path = '/media.php?id=' . $row['media_id'] . '&file=' . $row['file_id'];
        [, $headers] = $http($path);
        mediaExpect(str_contains($headers[0], '404'), 'Ungeprüfte Datei war öffentlich.');
        [$adminBytes, $headers] = mediaRequest($port, '?asset=' . $row['media_id'] . '&file=0', 'testeditor');
        mediaExpect(str_contains($headers[0], '200') && $adminBytes === $bytes,
            'Die private Medienvorschau ist nicht verfügbar.');
        [, $headers] = mediaRequest($port, '', 'testadmin', 'POST', http_build_query([
            'csrf' => 'test-csrf-token', 'media_id' => $row['media_id'],
            'rights_status' => 'approved', 'expected_status' => 'unverified',
        ]));
        mediaExpect(str_contains($headers[0], '303'), 'Mediendatei konnte nicht freigegeben werden.');
        [, $headers] = $http($path);
        mediaExpect(str_contains($headers[0], '404'), 'Nicht zugeordnete Datei war öffentlich.');
        $contentDb = new PDO('sqlite:' . $root . '/private/state/content.sqlite');
        $contentDb->prepare('INSERT INTO content_media_usages (site_id, usage_id, media_id, content_id, version_id, sort_order) '
            . 'VALUES (:site, :usage, :media, :content, :version, 2)')->execute([
                'site' => 'test-site', 'usage' => bin2hex(random_bytes(16)), 'media' => $row['media_id'],
                'content' => $contentId, 'version' => $versionId,
            ]);
        $contentDb = null;
        [$body, $headers] = $http($path);
        mediaExpect(str_contains($headers[0], '200') && $body === $bytes
            && str_contains(implode("\n", $headers), 'Content-Type: ' . $mime), 'Öffentliche Medienausgabe ist ungültig.');
        if ($mime === 'application/pdf') {
            mediaExpect(str_contains(implode("\n", $headers), 'Content-Disposition: attachment'),
                'PDF wurde nicht als Download ausgeliefert.');
        } else {
            $context = stream_context_create(['http' => ['ignore_errors' => true, 'header' => 'Range: bytes=0-9']]);
            $partial = file_get_contents('http://127.0.0.1:' . $port . $path, false, $context);
            mediaExpect(str_contains(($http_response_header ?? [])[0] ?? '', '206')
                && $partial === substr($bytes, 0, 10), 'Medien-Bytebereich wurde falsch ausgeliefert.');
            $context = stream_context_create(['http' => ['ignore_errors' => true, 'header' => 'Range: bytes=999999-']]);
            file_get_contents('http://127.0.0.1:' . $port . $path, false, $context);
            mediaExpect(str_contains(($http_response_header ?? [])[0] ?? '', '416'),
                'Ein ungültiger Medien-Bytebereich wurde akzeptiert.');
        }
        [$body, $headers] = $http('/index.php?seite=testseite');
        mediaExpect(str_contains($headers[0], '200') && str_contains((string) $body, $markup),
            'Die veröffentlichte Mediendatei fehlt im Inhalt.');
    }
    [$code] = mediaCommand($recovery);
    mediaExpect($code === 0, 'Wiederherstellungsprüfung unterstützt die neuen Dateitypen nicht.');
    // The existing archive contains MP4 originals larger than the image/upload preview limit.
    // Use deliberately synthetic padded test data and request only a small byte range.
    $largeId = bin2hex(random_bytes(16));
    $largeFile = hash('sha256', 'large-video-fixture-' . $largeId);
    $largeStorage = 'media/' . $largeId . '/original.mp4';
    $largeDirectory = $root . '/content-data/content/cms/native/media/' . $largeId;
    mediaExpect(mkdir($largeDirectory, 0700, true), 'Große Medienfixture konnte nicht angelegt werden.');
    $largePath = $largeDirectory . '/original.mp4';
    $sample = file_get_contents(__DIR__ . '/fixtures/theme-test-video.mp4');
    $padding = 21 * 1024 * 1024;
    $testFile = fopen($largePath, 'wb');
    fwrite($testFile, $sample . pack('N', $padding + 8) . 'free');
    for ($i = 0; $i < 21; $i++) { fwrite($testFile, str_repeat("\0", 1024 * 1024)); }
    fclose($testFile);
    $size = filesize($largePath); $hash = hash_file('sha256', $largePath);
    $contentDb = new PDO('sqlite:' . $root . '/private/state/content.sqlite');
    $contentDb->prepare("INSERT INTO media_assets (site_id,media_id,storage_key,media_type,mime_type,checksum,title,rights_status,created_at,status,deleted,metadata_json) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)")
        ->execute(['test-site',$largeId,$largeStorage,'video','video/mp4',$hash,'Großer Film','approved',gmdate('Y-m-d\TH:i:s\Z'),'active',0,'{}']);
    $contentDb->prepare('INSERT INTO media_files (site_id,file_id,media_id,variant_key,storage_key,mime_type,byte_size,checksum) VALUES (?,?,?,?,?,?,?,?)')
        ->execute(['test-site',$largeFile,$largeId,'original',$largeStorage,'video/mp4',$size,$hash]);
    $largeUrl = '/media.php?id=' . $largeId . '&file=' . $largeFile;
    [, $headers] = $http($largeUrl);
    mediaExpect(str_contains($headers[0], '404'), 'Großer unverknüpfter Film war öffentlich.');
    $contentDb->prepare("INSERT INTO content_media_usages (site_id,usage_id,media_id,content_id,version_id,sort_order) VALUES (?,?,?,?,?,?)")
        ->execute(['test-site',bin2hex(random_bytes(16)),$largeId,$contentId,$versionId,99]);
    $contentDb = null;
    $context = stream_context_create(['http' => ['ignore_errors' => true, 'header' => 'Range: bytes=-16']]);
    $partial = file_get_contents('http://127.0.0.1:' . $port . $largeUrl, false, $context);
    mediaExpect(str_contains(($http_response_header ?? [])[0] ?? '', '206') && $partial === str_repeat("\0", 16),
        'Großer MP4-Originalbereich wurde nicht gestreamt.');
    $context = stream_context_create(['http' => ['ignore_errors' => true, 'method' => 'HEAD']]);
    $headerBody = file_get_contents('http://127.0.0.1:' . $port . $largeUrl, false, $context);
    mediaExpect(str_contains(($http_response_header ?? [])[0] ?? '', '200') && $headerBody === ''
        && str_contains(implode("\n", $http_response_header ?? []), 'Content-Length: ' . $size),
        'HEAD für großes Video wurde nicht korrekt beantwortet.');
    [$body, $headers] = $http('/index.php?seite=testseite');
    mediaExpect(str_contains($headers[0], '200') && str_contains((string) $body, 'Großer Film')
        && str_contains((string) $body, '<video controls'), 'Großer Film fehlt im Beitrag.');


    $purgeIds = [];
    foreach (['purge-eins.png', 'purge-zwei.png'] as $name) {
        [, $headers] = mediaUpload($port, 'testadmin', $name, $png, 'test-csrf-token');
        mediaExpect(str_contains($headers[0], '303'), 'Upload für Löschtest fehlgeschlagen.');
        $contentDb = new PDO('sqlite:' . $root . '/private/state/content.sqlite');
        $query = $contentDb->prepare('SELECT media_id FROM media_assets WHERE title = ?');
        $query->execute([$name]);
        $purgeId = $query->fetchColumn();
        $query = null;
        $contentDb = null;
        mediaExpect(is_string($purgeId), 'Upload für Löschtest fehlt.');
        if ($name === 'purge-eins.png') {
            [, $headers] = mediaRequest($port, '', 'testadmin', 'POST',
                'csrf=test-csrf-token&action=archive&confirm=1&media_id=' . $purgeId);
            mediaExpect(str_contains($headers[0], '303'), 'Upload konnte nicht archiviert werden.');
        }
        [, $headers] = mediaRequest($port, '', 'testadmin', 'POST',
            'csrf=test-csrf-token&action=trash&confirm=1&media_id=' . $purgeId);
        mediaExpect(str_contains($headers[0], '303'), 'Upload konnte nicht in den Papierkorb verschoben werden.');
        if ($name === 'purge-eins.png') {
            [, $headers] = mediaRequest($port, '?trash=1', 'testadmin', 'POST',
                'csrf=test-csrf-token&action=restore&confirm=1&media_id=' . $purgeId);
            mediaExpect(str_contains($headers[0], '303') && str_contains(implode("\n", $headers), 'archive=1'),
                'Wiederherstellung eines archivierten Uploads führte nicht zurück ins Archiv.');
            [, $headers] = mediaRequest($port, '?archive=1', 'testadmin', 'POST',
                'csrf=test-csrf-token&action=trash&confirm=1&media_id=' . $purgeId);
            mediaExpect(str_contains($headers[0], '303'), 'Archivierter Upload konnte nicht erneut in den Papierkorb.');
            [$body] = mediaRequest($port, '?trash=1&selected=' . $purgeId, 'testadmin');
            mediaExpect(str_contains($body, 'Aus Medienarchiv holen'), 'Archivmarkierung ist im Papierkorb nicht entfernbar.');
            [, $headers] = mediaRequest($port, '?trash=1', 'testadmin', 'POST',
                'csrf=test-csrf-token&action=unarchive&confirm=1&media_id=' . $purgeId);
            mediaExpect(str_contains($headers[0], '303'), 'Archivmarkierung konnte im Papierkorb nicht entfernt werden.');
        }
        $purgeIds[] = $purgeId;
    }
    $contentDb = new PDO('sqlite:' . $root . '/private/state/content.sqlite');
    $contentDb->prepare("UPDATE media_assets SET status = 'purging' WHERE media_id = ?")->execute([$purgeIds[1]]);
    $contentDb = null;
    [$body, $headers] = mediaRequest($port, '?trash=1', 'testadmin');
    mediaExpect(str_contains($headers[0], '200') && str_contains((string) $body, 'Löschung unvollständig')
        && str_contains((string) $body, 'Eine Medienlöschung ist unvollständig'),
        'Eine unterbrochene Löschung ist im Backend nicht sichtbar.');
    [, $headers] = mediaRequest($port, '', 'testadmin', 'POST',
        'csrf=test-csrf-token&action=organization&media_id=' . $purgeIds[1] . '&folder=test&tags=&expected_revision=');
    mediaExpect(str_contains($headers[0], '400'), 'Die Organisation eines unvollständig gelöschten Mediums war änderbar.');
    $contentDb = new PDO('sqlite:' . $root . '/private/state/content.sqlite');
    $contentDb->prepare("UPDATE media_assets SET status = 'trashed' WHERE media_id = ?")->execute([$purgeIds[1]]);
    $contentDb = null;
    // Real private image editing: upload a new asymmetric raster, preview without persistence,
    // create a distinct draft copy, then test rights gating on both derivative and source.
    $editImage = imagecreatetruecolor(800, 600);
    imagealphablending($editImage, false); imagesavealpha($editImage, true);
    imagefill($editImage, 0, 0, imagecolorallocatealpha($editImage, 0, 0, 0, 127));
    imagefilledrectangle($editImage, 200, 150, 599, 449, imagecolorallocatealpha($editImage, 40, 100, 170, 0));
    ob_start(); imagepng($editImage); $editSourceBytes = ob_get_clean(); imagedestroy($editImage);
    $editSourceChecksum = hash('sha256', $editSourceBytes);
    [, $headers] = mediaUpload($port, 'testadmin', 'bildbearbeitung-original.png', $editSourceBytes, 'test-csrf-token');
    mediaExpect(str_contains($headers[0], '303'), 'Bildbearbeitungsoriginal konnte nicht hochgeladen werden.');
    $contentDb = new PDO('sqlite:' . $root . '/private/state/content.sqlite');
    $editSourceId = $contentDb->query("SELECT media_id FROM media_assets WHERE title='bildbearbeitung-original.png'")->fetchColumn();
    mediaExpect(is_string($editSourceId), 'Originaldatensatz fehlt.');
    $editSourcePath = $root . '/content-data/content/cms/uploads/' . $editSourceId . '/original.png';
    $editSourceFile = hash('sha256', $editSourceId . "\0uploads/" . $editSourceId . '/original.png');
    $contentDb = null;
    [, $headers] = $http('/admin-media.php', 'testadmin', 'POST', ['csrf'=>'test-csrf-token','media_id'=>$editSourceId,
        'rights_status'=>'approved','expected_status'=>'unverified']);
    mediaExpect(str_contains($headers[0], '303'), 'Original-Rechteprüfung fehlgeschlagen.');
    $contentDb = new PDO('sqlite:' . $root . '/private/state/content.sqlite');
    $rows = $contentDb->prepare('SELECT rights_status,title,alt_text,creator,license FROM media_assets WHERE media_id=?');
    $rows->execute([$editSourceId]); $sourceRow = $rows->fetch(PDO::FETCH_ASSOC); $rows = null;
    $contentDb = null;
    [, $headers] = $http('/admin-media.php', 'testadmin', 'POST', ['csrf'=>'test-csrf-token','action'=>'metadata','media_id'=>$editSourceId,
        'expected_revision'=>splitMediaMetadataRevision($sourceRow),'title'=>'Bearbeitungsquelle','alt_text'=>'Synthetisches Testbild',
        'creator'=>'Bildurheber Test','license'=>'CC BY 4.0']);
    mediaExpect(str_contains($headers[0], '303'), 'Original-Urheberangaben konnten nicht gespeichert werden.');
    [$sourceAdmin, $headers] = $http('/admin-media.php?q=' . $editSourceId, 'testadmin');
    mediaExpect(str_contains($headers[0], '200') && str_contains($sourceAdmin, 'admin-image-edit.php?media_id=' . $editSourceId)
        && str_contains($sourceAdmin, 'Bild bearbeiten'), 'Der Einstieg zur Bildbearbeitung fehlt.');
    $editorUrl = '/admin-image-edit.php?media_id=' . $editSourceId . '&file=0';
    [, $headers] = $http($editorUrl);
    mediaExpect(str_contains($headers[0], '303'), 'Private Bildbearbeitung ohne Anmeldung erreichbar.');
    [, $headers] = $http($editorUrl, 'testeditor');
    mediaExpect(str_contains($headers[0], '403'), 'Redakteur konnte ohne Adminrolle Bilder bearbeiten.');
    [$editForm, $headers] = $http($editorUrl, 'testadmin');
    mediaExpect(str_contains($headers[0], '200') && str_contains($editForm, $editSourceChecksum)
        && str_contains($editForm, 'Private Vorschau öffnen') && str_contains($editForm, 'name="brightness"')
        && str_contains($editForm, 'name="crop_left"'), 'Werkzeugoptionen oder Originalidentität fehlen.');
    $ops = array_replace(splitImageEditDefaults(), ['rotate'=>90,'crop_left'=>10,'crop_right'=>10,
        'brightness'=>15,'contrast'=>10,'max_edge'=>320]);
    $editPost = ['csrf'=>'test-csrf-token','media_id'=>$editSourceId,'file'=>'0','expected_checksum'=>$editSourceChecksum,
        'action'=>'preview'] + $ops;
    [, $headers] = $http('/admin-image-edit.php', 'testadmin', 'POST', array_replace($editPost, ['csrf'=>'invalid']));
    mediaExpect(str_contains($headers[0], '403'), 'Bildbearbeitung ohne CSRF-Schutz zugelassen.');
    [, $headers] = $http('/admin-image-edit.php', 'testadmin', 'POST', array_replace($editPost, ['expected_checksum'=>str_repeat('f',64)]));
    mediaExpect(str_contains($headers[0], '400'), 'Veraltete Bildquelle akzeptiert.');
    [, $headers] = $http('/admin-image-edit.php', 'testadmin', 'POST', array_replace($editPost, ['brightness'=>999]));
    mediaExpect(str_contains($headers[0], '400'), 'Ungültige Bildbearbeitungswerte akzeptiert.');
    $contentDb = new PDO('sqlite:' . $root . '/private/state/content.sqlite');
    $countBeforeEdit = (int) $contentDb->query('SELECT COUNT(*) FROM media_assets')->fetchColumn();
    $contentDb = null;
    [$previewBytes, $headers] = $http('/admin-image-edit.php', 'testadmin', 'POST', $editPost);
    $previewSize = is_string($previewBytes) ? getimagesizefromstring($previewBytes) : false;
    mediaExpect(str_contains($headers[0], '200') && str_contains(strtolower(implode("\n", $headers)), 'cache-control: no-store')
        && is_array($previewSize) && [$previewSize[0],$previewSize[1]] === [300,320],
        'Drehung, Zuschnitt, Ausgabegröße oder geschützte Vorschau sind fehlerhaft.');
    $previewImage = imagecreatefromstring($previewBytes);
    mediaExpect($previewImage instanceof GdImage && ((imagecolorat($previewImage, 0, 0) >> 24) & 127) === 127
        && imagecolorat($previewImage, 150, 160) !== imagecolorallocate($previewImage,40,100,170),
        'Transparenz oder Farbkorrektur ging verloren.');
    imagedestroy($previewImage);
    $contentDb = new PDO('sqlite:' . $root . '/private/state/content.sqlite');
    mediaExpect((int) $contentDb->query('SELECT COUNT(*) FROM media_assets')->fetchColumn() === $countBeforeEdit
        && hash_file('sha256', $editSourcePath) === $editSourceChecksum, 'Vorschau veränderte Daten oder Original.');
    $contentDb = null;
    [, $headers] = $http('/admin-image-edit.php', 'testadmin', 'POST', array_replace($editPost, ['action'=>'save']));
    mediaExpect(str_contains($headers[0], '400'), 'Speichern ohne ausdrückliche Bestätigung zugelassen.');
    [$saved, $headers] = $http('/admin-image-edit.php', 'testadmin', 'POST', array_replace($editPost, ['action'=>'save','confirm'=>'1']));
    mediaExpect(str_contains($headers[0], '200') && preg_match('/admin-media.php\?selected=([a-f0-9]{32})/', (string)$saved, $derivedMatch) === 1,
        'Bildkopie wurde nicht angelegt: ' . implode(' | ', $headers) . ' ' . substr((string)$saved,0,500));
    $derivedId = $derivedMatch[1];
    $derivedFileId = hash('sha256', $derivedId . "\0uploads/" . $derivedId . '/original.png');
    $derivedPath = $root . '/content-data/content/cms/uploads/' . $derivedId . '/original.png';
    $contentDb = new PDO('sqlite:' . $root . '/private/state/content.sqlite');
    $rows = $contentDb->prepare('SELECT rights_status,title,alt_text,creator,license,metadata_json FROM media_assets WHERE media_id=?');
    $rows->execute([$derivedId]); $derivedRow = $rows->fetch(PDO::FETCH_ASSOC); $rows = null;
    $record = json_decode($derivedRow['metadata_json'],true,16,JSON_THROW_ON_ERROR);
    mediaExpect($derivedId !== $editSourceId && $derivedRow['rights_status'] === 'unverified'
        && $derivedRow['creator'] === 'Bildurheber Test' && $derivedRow['license'] === 'CC BY 4.0'
        && $derivedRow['alt_text'] === 'Synthetisches Testbild' && $record['imageEdit']['source_media_id'] === $editSourceId
        && $record['imageEdit']['source_file_id'] === $editSourceFile && $record['imageEdit']['source_sha256'] === $editSourceChecksum
        && $record['imageEdit']['operations'] === $ops && file_get_contents($derivedPath) === $previewBytes
        && hash_file('sha256', $editSourcePath) === $editSourceChecksum,
        'Bearbeitung verlor Herkunftsangaben, änderte Original oder übernahm Freigabe.');
    $rows = $contentDb->prepare('SELECT COUNT(*) FROM content_media_usages WHERE media_id=?');
    $rows->execute([$derivedId]); mediaExpect((int)$rows->fetchColumn() === 0, 'Bildbearbeitung wurde automatisch in Inhalte eingefügt.');
    $rows=null;
    $contentDb->prepare('INSERT INTO content_media_usages(site_id,usage_id,media_id,content_id,version_id,sort_order,usage_role) VALUES (?,?,?,?,?,?,?)')
        ->execute(['test-site',bin2hex(random_bytes(16)),$derivedId,$contentId,$versionId,99,'body']);
    $contentDb = null;
    $publicDerived = '/media.php?id=' . $derivedId . '&file=' . $derivedFileId;
    [, $headers] = $http($publicDerived);
    mediaExpect(str_contains($headers[0], '404'), 'Ungeprüfte Bildkopie trotz Verwendungsbezug öffentlich.');
    [, $headers] = $http('/admin-image-edit.php?media_id=' . $derivedId . '&file=0', 'testadmin');
    mediaExpect(str_contains($headers[0], '400'), 'Unkontrollierte Bearbeitungskette zulässig.');
    $rightsForm = ['csrf'=>'test-csrf-token', 'media_id'=>$editSourceId, 'expected_status'=>'approved', 'rights_status'=>'restricted'];
    [, $headers] = $http('/admin-media.php', 'testadmin', 'POST', $rightsForm);
    mediaExpect(str_contains($headers[0], '303'), 'Originalrechte nicht widerrufbar.');
    $approveDerived = ['csrf'=>'test-csrf-token','media_id'=>$derivedId,'expected_status'=>'unverified','rights_status'=>'approved','confirm_image_edit_rights'=>'1'];
    [, $headers] = $http('/admin-media.php', 'testadmin', 'POST', $approveDerived);
    mediaExpect(str_contains($headers[0], '400'), 'Bildkopie mit gesperrtem Original freigegeben.');
    [, $headers] = $http('/admin-media.php', 'testadmin', 'POST', array_replace($rightsForm, ['expected_status'=>'restricted','rights_status'=>'approved']));
    mediaExpect(str_contains($headers[0], '303'), 'Originalfreigabe nicht wiederherstellbar.');
    [, $headers] = $http('/admin-media.php', 'testadmin', 'POST', array_replace($approveDerived,['confirm_image_edit_rights'=>'0']));
    mediaExpect(str_contains($headers[0], '400'), 'Bearbeitung ohne ausdrückliche Bestätigung der Bearbeitungsrechte freigegeben.');
    [$derivedAdmin,$headers] = $http('/admin-media.php?q=' . $derivedId,'testadmin');
    mediaExpect(str_contains($headers[0], '200') && str_contains($derivedAdmin,'confirm_image_edit_rights')
        && str_contains($derivedAdmin,'Originalmedium öffnen'), 'Bearbeitungsrechte oder Herkunft nicht im Admin erkennbar.');
    [, $headers] = $http('/admin-media.php', 'testadmin', 'POST', $approveDerived);
    mediaExpect(str_contains($headers[0], '303'), 'Bildkopie konnte mit Originalfreigabe nicht geprüft werden.');
    [$publicBytes, $headers] = $http($publicDerived);
    mediaExpect(str_contains($headers[0], '200') && is_string($publicBytes), 'Geprüfte Bildkopie nicht öffentlich abrufbar.');
    $derivedRow['rights_status'] = 'approved';
    [, $headers] = $http('/admin-media.php','testadmin','POST',['csrf'=>'test-csrf-token','action'=>'metadata','media_id'=>$derivedId,
        'expected_revision'=>splitMediaMetadataRevision($derivedRow),'title'=>$derivedRow['title'],'alt_text'=>$derivedRow['alt_text'],
        'creator'=>'Unzulässige neue Zuschreibung','license'=>$derivedRow['license']]);
    mediaExpect(str_contains($headers[0], '400'), 'Freigegebene Bearbeitung konnte Urheber des Originals umgehen.');
    [$detail, $headers] = $http('/bilderbibliothek.php?id=' . $derivedId . '&file=' . $derivedFileId);
    mediaExpect(str_contains($headers[0], '200') && str_contains($detail, 'Digital bearbeitete Bildkopie')
        && !str_contains($detail, $editSourceId), 'Öffentliche Bearbeitungskennzeichnung fehlt oder verrät private Herkunfts-ID.');
    $contentDb = new PDO('sqlite:' . $root . '/private/state/content.sqlite');
    $sourceUsage = bin2hex(random_bytes(16));
    $contentDb->prepare('INSERT INTO content_media_usages(site_id,usage_id,media_id,content_id,version_id,sort_order,usage_role) VALUES (?,?,?,?,?,?,?)')
        ->execute(['test-site',$sourceUsage,$editSourceId,$contentId,$versionId,98,'body']);
    $contentDb = null;
    [$detail, $headers] = $http('/bilderbibliothek.php?id=' . $derivedId . '&file=' . $derivedFileId);
    mediaExpect(str_contains($headers[0], '200') && str_contains($detail, 'bilderbibliothek.php?id=' . $editSourceId . '&amp;file=' . $editSourceFile),
        'Eigenständig veröffentlichtes Original wurde nicht als Quelle verlinkt.');
    $contentDb = new PDO('sqlite:' . $root . '/private/state/content.sqlite');
    $contentDb->prepare('DELETE FROM content_media_usages WHERE usage_id=?')->execute([$sourceUsage]);
    $contentDb = null;
    [, $headers] = $http('/admin-media.php', 'testadmin', 'POST', $rightsForm);
    mediaExpect(str_contains($headers[0], '303'), 'Originalrechte nicht erneut widerrufbar.');
    [, $headers] = $http($publicDerived);
    mediaExpect(str_contains($headers[0], '404'), 'Bildkopie blieb nach Rechtewiderruf beim Original öffentlich.');
    [$page, $headers] = $http('/index.php?seite=testseite');
    mediaExpect(!str_contains($page, $derivedId), 'Wieder entzogene Bildkopie blieb im öffentlichen Inhalt verknüpft.');
    [$code, , $error] = mediaCommand($recovery);
    mediaExpect($code === 0, 'Recovery kann Bildkopie nicht verifizieren: ' . $error);
    // Pure image helpers: reject animation and retain original format policies.
    mediaReject(fn()=>splitImageEditRender($editSourceBytes, 'image/gif', $ops), 'Nicht unterstütztes Animationsformat bearbeitet.');
    mediaReject(fn()=>splitImageEditRender($editSourceBytes, 'image/png', splitImageEditDefaults()), 'Unveränderte leere Bearbeitung akzeptiert.');
    $jpegImage = imagecreatetruecolor(400,200);
    ob_start(); imagejpeg($jpegImage); $editJpeg = ob_get_clean(); imagedestroy($jpegImage);
    $marker = 'PRIVATE-EDIT-EXIF-TEST'; $exif = "Exif\0\0" . $marker;
    $editJpeg = substr($editJpeg,0,2) . "\xff\xe1" . pack('n',strlen($exif)+2) . $exif . substr($editJpeg,2);
    $jpegEdit = splitImageEditRender($editJpeg,'image/jpeg',array_replace(splitImageEditDefaults(), ['rotate'=>90]));
    mediaExpect($jpegEdit['mime_type'] === 'image/jpeg' && $jpegEdit['width'] === 200 && $jpegEdit['height'] === 400
        && !str_contains($jpegEdit['bytes'],$marker), 'JPEG-Bearbeitung übernahm private EXIF-Daten oder änderte das Ausgabeformat.');
    [, $headers] = $http('/admin-media.php', 'testadmin', 'POST', ['csrf'=>'test-csrf-token','action'=>'trash','media_id'=>$editSourceId,'confirm'=>'1']);
    mediaExpect(str_contains($headers[0], '303'), 'Original mit Bearbeitung konnte nicht in den wiederherstellbaren Papierkorb verschoben werden.');
    proc_terminate($server);
    proc_close($server);
    $server = null;

    $purgeScript = dirname(__DIR__) . '/core/bin/purge-upload-media.php';
    [$code, , $error] = mediaCommand([PHP_BINARY, $purgeScript, $root, $editSourceId, '--dry-run', '--confirm-stopped', '--confirm-independent-backup']);
    mediaExpect($code !== 0 && str_contains($error,'digitale Bildbearbeitung') && is_file($editSourcePath),
        'Endgültige Löschprüfung übersah bestehende Bildbearbeitung: ' . $error);
    [$purgeId, $interruptedId] = $purgeIds;
    $purge = [PHP_BINARY, $purgeScript, $root, $purgeId, '--dry-run',
        '--confirm-stopped', '--confirm-independent-backup'];
    $uploadDirectory = $root . '/content-data/content/cms/uploads/' . $purgeId;
    $assetSnapshot = file_get_contents($uploadDirectory . '/asset.json');
    mediaExpect(is_string($assetSnapshot), 'Upload-Metadaten für den Löschtest fehlen.');
    [$code] = mediaCommand([PHP_BINARY, $purgeScript, $root, $purgeId, '--apply']);
    mediaExpect($code === 2 && is_file($uploadDirectory . '/original.png'),
        'Eine Löschung ohne Bestätigungen wurde akzeptiert.');
    [$code, $output, $error] = mediaCommand($purge);
    $result = $code === 0 ? json_decode($output, true, 16, JSON_THROW_ON_ERROR) : null;
    mediaExpect($code === 0 && ($result['status'] ?? null) === 'eligible' && is_file($uploadDirectory . '/original.png'),
        'Die Offline-Vorprüfung eines Papierkorb-Uploads scheiterte: ' . $error);
    $purgeLock = fopen($root . '/private/state/media-purge-' . $purgeId . '.lock', 'c+b');
    mediaExpect(is_resource($purgeLock) && flock($purgeLock, LOCK_EX | LOCK_NB), 'Testsperre konnte nicht gesetzt werden.');
    [$code] = mediaCommand($purge);
    mediaExpect($code !== 0 && is_file($uploadDirectory . '/original.png'),
        'Eine parallele Löschung wurde nicht gesperrt.');
    flock($purgeLock, LOCK_UN);
    fclose($purgeLock);

    $contentDb = new PDO('sqlite:' . $root . '/private/state/content.sqlite');
    $contentDb->prepare("UPDATE media_assets SET status = 'active', deleted = 0 WHERE media_id = ?")->execute([$purgeId]);
    $contentDb = null;
    [$code] = mediaCommand($purge);
    mediaExpect($code !== 0, 'Ein aktiver Upload wurde zur endgültigen Löschung zugelassen.');
    $contentDb = new PDO('sqlite:' . $root . '/private/state/content.sqlite');
    $contentDb->prepare("UPDATE media_assets SET status = 'trashed', deleted = 1 WHERE media_id = ?")->execute([$purgeId]);
    $contentDb->prepare("INSERT INTO content_media_usages (site_id, usage_id, media_id, sort_order) "
        . "VALUES ('test-site', 'purge-usage', ?, 0)")->execute([$purgeId]);
    $contentDb = null;
    [$code] = mediaCommand($purge);
    mediaExpect($code !== 0 && is_file($uploadDirectory . '/original.png'),
        'Ein referenzierter Upload wurde zur Löschung zugelassen.');
    $contentDb = new PDO('sqlite:' . $root . '/private/state/content.sqlite');
    $contentDb->exec("DELETE FROM content_media_usages WHERE usage_id = 'purge-usage'");
    $contentDb->prepare("INSERT INTO media_asset_sources (site_id, media_id, source_system, legacy_id) "
        . "VALUES ('test-site', ?, 'test', '1')")->execute([$purgeId]);
    $contentDb = null;
    [$code] = mediaCommand($purge);
    mediaExpect($code !== 0, 'Ein Upload mit Herkunftsreferenz wurde zur Löschung zugelassen.');
    $contentDb = new PDO('sqlite:' . $root . '/private/state/content.sqlite');
    $contentDb->exec("DELETE FROM media_asset_sources WHERE source_system = 'test'");
    $contentDb->prepare("INSERT INTO media_asset_versions (site_id, media_version_id, media_id, version_no, snapshot_json) "
        . "VALUES ('test-site', 'purge-version', ?, 1, '{}')")->execute([$purgeId]);
    $contentDb = null;
    [$code] = mediaCommand($purge);
    mediaExpect($code !== 0, 'Ein Upload mit Versionsreferenz wurde zur Löschung zugelassen.');
    $contentDb = new PDO('sqlite:' . $root . '/private/state/content.sqlite');
    $contentDb->exec("DELETE FROM media_asset_versions WHERE media_version_id = 'purge-version'");
    $contentDb = null;
    $orgDb = new PDO('sqlite:' . $root . '/private/state/media-organization.sqlite');
    $orgDb->prepare("INSERT INTO media_organization (site_id, media_id, folder, tags_json, revision) "
        . "VALUES ('test-site', ?, 'Ordner', '[]', ?)")->execute([$purgeId, str_repeat('a', 32)]);
    $orgDb = null;
    [$code] = mediaCommand($purge);
    mediaExpect($code !== 0, 'Ein Upload mit Organisationsdaten wurde zur Löschung zugelassen.');
    $orgDb = new PDO('sqlite:' . $root . '/private/state/media-organization.sqlite');
    $orgDb->prepare('DELETE FROM media_organization WHERE media_id = ?')->execute([$purgeId]);
    $orgDb->prepare("INSERT INTO media_archive (site_id, media_id, archived_at, archived_by) "
        . "VALUES ('test-site', ?, '2026', 'testadmin')")->execute([$purgeId]);
    $orgDb = null;
    [$code] = mediaCommand($purge);
    mediaExpect($code !== 0 && is_file($uploadDirectory . '/original.png'),
        'Ein Upload mit Archivmarkierung wurde zur Löschung zugelassen.');
    $orgDb = new PDO('sqlite:' . $root . '/private/state/media-organization.sqlite');
    $orgDb->prepare('DELETE FROM media_archive WHERE media_id = ?')->execute([$purgeId]);
    $orgDb = null;
    $rightsPath = $root . '/private/state/rights-requests.json';
    $previousRights = is_file($rightsPath) ? file_get_contents($rightsPath) : null;
    $rightsEntry = array_fill_keys(['created_at', 'updated_at', 'subject', 'owner', 'request_type', 'source_url',
        'article_slug', 'confirmation', 'confirmation_date', 'scope', 'notes'], '');
    $rightsEntry += ['id' => 1, 'media_id' => 0, 'status' => 'pending', 'linked_media_id' => $purgeId];
    file_put_contents($rightsPath, json_encode(['schema' => 1, 'next_id' => 2, 'requests' => [$rightsEntry]], JSON_THROW_ON_ERROR));
    [$code] = mediaCommand($purge);
    mediaExpect($code !== 0, 'Ein Upload mit Rechteanfrage wurde zur Löschung zugelassen.');
    if ($previousRights === null) {
        unlink($rightsPath);
    } else {
        file_put_contents($rightsPath, $previousRights);
    }
    $auditDb = new PDO('sqlite:' . $root . '/private/state/cms.sqlite');
    splitRecordAudit($auditDb, 'test-site', null, 'media.rights.review_requested', 'media_asset', $purgeId,
        [], gmdate('Y-m-d\TH:i:s\Z'));
    $auditDb = null;
    [$code] = mediaCommand($purge);
    mediaExpect($code !== 0, 'Ein Upload mit protokollierter Rechteprüfung wurde zur Löschung zugelassen.');
    $auditDb = new PDO('sqlite:' . $root . '/private/state/cms.sqlite');
    $auditDb->prepare("DELETE FROM cms_audit_events WHERE object_id = ? AND action = 'media.rights.review_requested'")
        ->execute([$purgeId]);
    $auditDb = null;
    file_put_contents($uploadDirectory . '/fremd.txt', 'bleibt erhalten');
    [$code] = mediaCommand($purge);
    mediaExpect($code !== 0 && file_get_contents($uploadDirectory . '/fremd.txt') === 'bleibt erhalten',
        'Fremde Dateien wurden bei der Löschung übergangen oder entfernt.');
    unlink($uploadDirectory . '/fremd.txt');
    if (@symlink($root . '/private/state/cms.sqlite', $uploadDirectory . '/fremd-link')) {
        [$code] = mediaCommand($purge);
        mediaExpect($code !== 0 && is_link($uploadDirectory . '/fremd-link'),
            'Eine fremde symbolische Verknüpfung wurde übergangen.');
        unlink($uploadDirectory . '/fremd-link');
    }
    $hardlinkPath = $root . '/purge-hardlink.png';
    if (@link($uploadDirectory . '/original.png', $hardlinkPath)) {
        clearstatcache(true, $uploadDirectory . '/original.png');
        $stat = stat($uploadDirectory . '/original.png');
        if (is_array($stat) && ($stat['nlink'] ?? 0) > 1) {
            [$code] = mediaCommand($purge);
            mediaExpect($code !== 0, 'Eine Datei mit erkennbarem Hardlink wurde zur Löschung zugelassen.');
        }
        unlink($hardlinkPath);
    }
    $cmsFault = new PDO('sqlite:' . $root . '/private/state/cms.sqlite');
    $cmsFault->exec("CREATE TRIGGER test_purge_audit_failure BEFORE INSERT ON cms_audit_events "
        . "WHEN NEW.action = 'media.purge.completed' BEGIN SELECT RAISE(FAIL, 'test failure'); END");
    $cmsFault = null;
    $purge[4] = '--apply';
    [$code] = mediaCommand($purge);
    mediaExpect($code !== 0 && !file_exists($uploadDirectory),
        'Ein Fehler bei der abschließenden Löschbestätigung wurde nicht gemeldet.');
    $cmsFault = new PDO('sqlite:' . $root . '/private/state/cms.sqlite');
    $cmsFault->exec('DROP TRIGGER test_purge_audit_failure');
    $cmsFault = null;
    [$code, $output, $error] = mediaCommand($purge);
    $result = $code === 0 ? json_decode($output, true, 16, JSON_THROW_ON_ERROR) : null;
    mediaExpect($code === 0 && ($result['status'] ?? null) === 'already_removed',
        'Die Löschbestätigung konnte nicht wiederholt werden: ' . $error);
    [$code, , $error] = mediaCommand($recovery);
    mediaExpect($code === 0, 'Die Wiederherstellung akzeptiert einen endgültig gelöschten Upload nicht: ' . $error);
    $contentDb = new PDO('sqlite:' . $root . '/private/state/content.sqlite');
    $query = $contentDb->prepare('SELECT COUNT(*) FROM media_assets WHERE media_id = ?');
    $query->execute([$purgeId]);
    mediaExpect((int) $query->fetchColumn() === 0, 'Ein endgültig gelöschter Upload wurde wiederhergestellt.');
    $query = null;
    $contentDb = null;
    mkdir($uploadDirectory);
    file_put_contents($uploadDirectory . '/asset.json', $assetSnapshot);
    file_put_contents($uploadDirectory . '/original.png', $png);
    [$code] = mediaCommand($recovery);
    mediaExpect($code !== 0, 'Ein nach Löschung wieder erschienener Upload wurde zur Wiederherstellung akzeptiert.');
    unlink($uploadDirectory . '/asset.json');
    unlink($uploadDirectory . '/original.png');
    rmdir($uploadDirectory);

    $interrupted = [PHP_BINARY, $purgeScript, $root, $interruptedId, '--apply',
        '--confirm-stopped', '--confirm-independent-backup'];
    $cmsFault = new PDO('sqlite:' . $root . '/private/state/cms.sqlite');
    $cmsFault->exec("CREATE TRIGGER test_purge_files_failure BEFORE INSERT ON cms_audit_events "
        . "WHEN NEW.action = 'media.purge.files_removed' BEGIN SELECT RAISE(FAIL, 'test failure'); END");
    $cmsFault = null;
    [$code] = mediaCommand($interrupted);
    $stage = $root . '/content-data/content/cms/uploads/.purge-' . $interruptedId;
    mediaExpect($code !== 0 && is_dir($stage), 'Eine unterbrochene Löschung wurde nicht sichtbar vorgemerkt.');
    [$code] = mediaCommand($recovery);
    mediaExpect($code !== 0, 'Die Upload-Wiederherstellung ignorierte eine unvollständige Löschung.');
    $cmsFault = new PDO('sqlite:' . $root . '/private/state/cms.sqlite');
    $cmsFault->exec('DROP TRIGGER test_purge_files_failure');
    $cmsFault = null;
    [$code, $output, $error] = mediaCommand($interrupted);
    $result = $code === 0 ? json_decode($output, true, 16, JSON_THROW_ON_ERROR) : null;
    mediaExpect($code === 0 && ($result['status'] ?? null) === 'removed' && !file_exists($stage),
        'Eine unterbrochene Löschung konnte nicht sicher fortgesetzt werden: ' . $error);
    [$code, , $error] = mediaCommand($recovery);
    mediaExpect($code === 0, 'Recovery schlug nach fortgesetzter Löschung fehl: ' . $error);
    echo "Split-Medienkatalogtests bestanden.\n";
} finally {
    $query = null;
    $contentDb = null;
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    putenv('CMS_INSTANCE_ROOT');
    mediaRemove($root);
}
