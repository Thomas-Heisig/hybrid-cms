<?php
declare(strict_types=1);

if (($argv[1] ?? null) !== '--child') {
    $fixture = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hybrid-cms-theme-governance-' . bin2hex(random_bytes(8));
    try {
        $process = proc_open([PHP_BINARY, __FILE__, '--child', $fixture],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Der Theme-Test konnte nicht gestartet werden.');
        }
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        if ($exit !== 0) {
            throw new RuntimeException('Theme-Governance-Test fehlgeschlagen: ' . $stderr . $stdout);
        }
        echo $stdout;
    } finally {
        if (is_dir($fixture)) {
            themeTestRemove($fixture);
        }
    }
    exit;
}
$fixture = $argv[2] ?? '';
$state = $fixture . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'state';
$config = $fixture . DIRECTORY_SEPARATOR . 'content-data' . DIRECTORY_SEPARATOR . 'site-config';
if (!mkdir($state, 0700, true) || !mkdir($config, 0700, true)) {
    throw new RuntimeException('Die Testinstanz konnte nicht angelegt werden.');
}

function themeTestExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function themeTestRemove(string $path): void
{
    if (!is_dir($path) || is_link($path)) {
        unlink($path);
        return;
    }
    foreach (new FilesystemIterator($path) as $entry) {
        themeTestRemove($entry->getPathname());
    }
    rmdir($path);
}

$previousRoot = getenv('CMS_INSTANCE_ROOT');
try {
    file_put_contents($config . DIRECTORY_SEPARATOR . 'site.json', json_encode([
        'schema_version' => 1, 'site_id' => 'theme-test', 'site_key' => 'theme-test',
        'site_name' => 'Theme Test', 'language' => 'de', 'require_theme_approval' => true,
    ], JSON_THROW_ON_ERROR));
    $db = new PDO('sqlite:' . $state . DIRECTORY_SEPARATOR . 'cms.sqlite');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->exec("PRAGMA user_version=1;
        CREATE TABLE cms_users (site_id TEXT, user_id TEXT, status TEXT);
        CREATE TABLE cms_user_roles (site_id TEXT, user_id TEXT, role_key TEXT);
        CREATE TABLE cms_audit_events (event_id TEXT, site_id TEXT, actor_id TEXT, action TEXT,
            object_type TEXT, object_id TEXT, created_at TEXT, details_json TEXT)");
    $admin = str_repeat('a', 32);
    $reviewer = str_repeat('b', 32);
    $editor = str_repeat('c', 32);
    $insertUser = $db->prepare('INSERT INTO cms_users VALUES (?, ?, ?)');
    $insertRole = $db->prepare('INSERT INTO cms_user_roles VALUES (?, ?, ?)');
    foreach ([$admin => 'admin', $reviewer => 'admin', $editor => 'editor'] as $id => $role) {
        $insertUser->execute(['theme-test', $id, 'active']);
        $insertRole->execute(['theme-test', $id, $role]);
    }
    putenv('CMS_INSTANCE_ROOT=' . $fixture);
    require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
        . DIRECTORY_SEPARATOR . 'split-runtime.php';

    foreach (splitThemeCatalog() as $themeId => $theme) {
        themeTestExpect(isset($theme['config_schema']['logo'], $theme['config_schema']['favicon'],
            $theme['config_schema']['navigation_alignment'], $theme['config_schema']['navigation_style'],
            $theme['config_schema']['box_style'], $theme['config_schema']['animation'],
            $theme['config_schema']['language_selector'], $theme['config_schema']['language_default']),
            'Ein Theme enthält nicht alle gemeinsamen Gestaltungsoptionen: ' . $themeId);
        themeTestExpect(splitThemeSettingsValid(['navigation_style' => 'pills', 'favicon' => ''], $theme['config_schema'])
            && !splitThemeSettingsValid(['navigation_style' => 'unsupported'], $theme['config_schema']),
            'Gemeinsame Theme-Optionen werden nicht sicher validiert: ' . $themeId);
    }

    foreach (['heimatatlas', 'zahlenforum', 'werkportraet', 'steinwerk', 'www1991', 'webkirmes'] as $requiredTheme) {
        $manifest = splitThemeCatalog()[$requiredTheme] ?? null;
        themeTestExpect(is_array($manifest)
            && isset($manifest['config_schema']['hero_image'], $manifest['config_schema']['hero_title'],
                $manifest['config_schema']['hero'], $manifest['config_schema']['discover'],
                $manifest['config_schema']['recent']), 'Vollständiges Core-Theme fehlt: ' . $requiredTheme);
        themeTestExpect(splitThemeSettingsValid(['hero_title' => 'Neutrales Beispiel', 'hero' => 'off',
            'section_spacing' => 'airy'], $manifest['config_schema']), 'Expert-System nicht vollständig: ' . $requiredTheme);
    }

    $blocked = false;
    try {
        splitSaveThemeSelection('klar', null, $admin);
    } catch (InvalidArgumentException) {
        $blocked = true;
    }
    themeTestExpect($blocked && splitThemeSelection() === null, 'Die Freigabepflicht konnte umgangen werden.');
    splitThemeRequestChange('klar', null, null, $admin);
    $pending = splitThemeSelectionState()['pending_change'];
    $revision = hash('sha256', json_encode($pending, JSON_THROW_ON_ERROR));
    foreach ([$admin, $editor] as $actor) {
        $blocked = false;
        try {
            splitThemeDecideChange('approve', $revision, $actor);
        } catch (InvalidArgumentException) {
            $blocked = true;
        }
        themeTestExpect($blocked && splitThemeSelection() === null, 'Selbstfreigabe oder Editorfreigabe wurde akzeptiert.');
    }
    splitThemeDecideChange('approve', $revision, $reviewer);
    themeTestExpect(splitThemeSelection() === 'klar' && splitThemeSelectionState()['pending_change'] === null,
        'Der getrennt freigegebene Wechsel wurde nicht aktiviert.');
    splitThemeRequestChange('nordlicht', 'klar', gmdate('Y-m-d\TH:i:s\Z', time() + 3600), $admin);
    $pending = splitThemeSelectionState()['pending_change'];
    $revision = hash('sha256', json_encode($pending, JSON_THROW_ON_ERROR));
    splitThemeDecideChange('approve', $revision, $reviewer);
    themeTestExpect(splitThemeSelection() === 'klar'
        && splitThemeSelectionState()['pending_change']['approver'] === $reviewer,
        'Ein freigegebener geplanter Wechsel wurde vorzeitig aktiviert.');
    $path = splitThemeSelectionPath();
    $data = json_decode(file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
    $data['pending_change']['scheduled_at'] = gmdate('Y-m-d\TH:i:s\Z', time() - 10);
    file_put_contents($path, json_encode($data, JSON_THROW_ON_ERROR));
    themeTestExpect(splitThemeSelection() === 'nordlicht'
        && splitThemeSelectionState()['previous_theme_id'] === 'klar',
        'Der freigegebene geplante Wechsel wurde nicht zum Termin wirksam.');
    $audits = $db->query("SELECT COUNT(*) FROM cms_audit_events WHERE action IN ('theme.approval_requested', 'theme.change_approved')")->fetchColumn();
    themeTestExpect((int) $audits === 4, 'Anfrage und Freigabe wurden nicht vollständig protokolliert.');
    fwrite(STDOUT, "Theme-Governance-Tests bestanden.\n");
} finally {
    putenv($previousRoot === false ? 'CMS_INSTANCE_ROOT' : 'CMS_INSTANCE_ROOT=' . $previousRoot);
}
