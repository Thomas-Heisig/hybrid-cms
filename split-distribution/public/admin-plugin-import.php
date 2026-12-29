<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/core/app/split-runtime.php';
require_once dirname(__DIR__) . '/core/app/split-plugins.php';
require_once dirname(__DIR__) . '/core/app/split-portable-plugins.php';

/** Only PHP-verified upload temporary files are accepted from the browser. */
function splitPortablePluginUploadPath(string $field, int $maxBytes, bool $optional = false): ?string
{
    $upload = $_FILES[$field] ?? null;
    if ($optional && ($upload === null || (is_array($upload) && ($upload['error'] ?? null) === UPLOAD_ERR_NO_FILE))) {
        return null;
    }
    if (!is_array($upload) || ($upload['error'] ?? null) !== UPLOAD_ERR_OK
        || !is_string($upload['tmp_name'] ?? null) || !is_uploaded_file($upload['tmp_name'])
        || !is_int($upload['size'] ?? null) || $upload['size'] < 1 || $upload['size'] > $maxBytes
        || filesize($upload['tmp_name']) !== $upload['size']) {
        throw new InvalidArgumentException('Der Paket-Upload ist fehlgeschlagen oder überschreitet die zulässige Größe.');
    }
    return $upload['tmp_name'];
}

try {
    $site = splitSiteInstance();
    $user = splitCurrentUser();
    if ($user === null) {
        redirect('login.php');
    }
    if ($user['role_key'] !== 'admin') {
        http_response_code(403);
        exit('Nur Admins dürfen externe Plugins verwalten.');
    }
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if (!in_array($method, ['GET', 'POST'], true)) {
        http_response_code(405);
        header('Allow: GET, POST');
        exit;
    }
    $error = '';
    $sessionKey = 'split_portable_plugin_preview';
    $pending = static function () use ($sessionKey, $site, $user): ?array {
        $stage = $_SESSION[$sessionKey] ?? null;
        if (!is_array($stage) || ($stage['site_id'] ?? null) !== $site['site_id']
            || ($stage['actor_id'] ?? null) !== $user['user_id'] || !is_int($stage['expires'] ?? null)
            || $stage['expires'] < time() || !is_string($stage['generation'] ?? null)
            || !is_array($stage['candidate'] ?? null)) {
            unset($_SESSION[$sessionKey]);
            return null;
        }
        try {
            $candidate = splitPortablePluginNormalizeCandidate($stage['candidate']);
            if (!is_string($stage['digest'] ?? null)
                || !hash_equals($stage['digest'], splitPortablePluginReceiptDigest($candidate))) {
                unset($_SESSION[$sessionKey]);
                return null;
            }
        } catch (InvalidArgumentException | JsonException) {
            unset($_SESSION[$sessionKey]);
            return null;
        }
        return $stage;
    };
    if ($method === 'POST') {
        checkCsrf();
        try {
            $action = $_POST['action'] ?? null;
            if ($action === 'prepare') {
                unset($_SESSION[$sessionKey]);
                $package = splitPortablePluginUploadPath('package', SPLIT_PORTABLE_PLUGIN_MAX_ARCHIVE);
                $adapter = splitPortablePluginUploadPath('adapter', SPLIT_PORTABLE_PLUGIN_MAX_JSON, true);
                $candidate = splitInspectPortablePluginPackage($package, $adapter);
                $_SESSION[$sessionKey] = ['site_id' => $site['site_id'], 'actor_id' => $user['user_id'],
                    'generation' => bin2hex(random_bytes(16)), 'expires' => time() + 900,
                    'candidate' => $candidate, 'digest' => splitPortablePluginReceiptDigest($candidate)];
                redirect('admin-plugin-import.php#plugin-preview');
            } elseif ($action === 'approve') {
                $stage = $pending();
                $generation = $_POST['generation'] ?? null;
                if ($stage === null || !is_string($generation) || !hash_equals($stage['generation'], $generation)
                    || ($_POST['rights'] ?? null) !== '1') {
                    throw new InvalidArgumentException('Die Paketprüfung ist abgelaufen oder die ausdrückliche Rechtebestätigung fehlt.');
                }
                splitApprovePortablePluginPackage($stage['candidate'], $user['user_id'], true);
                unset($_SESSION[$sessionKey]);
                redirect('admin-plugin-import.php?approved=1#portable-releases');
            } elseif ($action === 'cancel') {
                unset($_SESSION[$sessionKey]);
                redirect('admin-plugin-import.php');
            } elseif ($action === 'revoke') {
                $key = $_POST['release'] ?? null;
                $receipt = $_POST['receipt'] ?? null;
                if (!is_string($key) || !is_string($receipt) || ($_POST['confirm'] ?? null) !== '1') {
                    throw new InvalidArgumentException('Die Rücknahme der Freigabe muss bestätigt werden.');
                }
                splitRevokePortablePluginPackage($key, $receipt, $user['user_id']);
                redirect('admin-plugin-import.php?revoked=1#portable-releases');
            } else {
                throw new InvalidArgumentException('Unbekannte Paketaktion.');
            }
        } catch (InvalidArgumentException | SplitRuntimeException $exception) {
            http_response_code(400);
            $error = $exception->getMessage();
        }
    }
    $stage = $pending();
    $records = [];
    $catalogError = '';
    try {
        $records = splitPortablePluginRegistry();
    } catch (SplitRuntimeException $exception) {
        $catalogError = $exception->getMessage();
    }
    splitSecurityHeaders(true);
    splitHtmlStart($site, 'Externe Plugin-Pakete', true);
    echo '<header class="plugin-page-header"><div><h1>Externe Plugin-Pakete</h1>'
        . '<p>Portable Adapter für WordPress, Drupal, Joomla, Hugo oder andere Systeme prüfen und freigeben.</p></div>'
        . '<a class="cms-secondary-action" href="admin-plugins.php">Zur Plugin-Verwaltung</a></header>'
        . '<div class="plugin-info"><strong>Sicherheitsgrenze</strong><p>Nur deklarative Adapter mit bekannten CMS-Fähigkeiten. '
        . 'Native Fremdprogramme werden weder ausgeführt noch entpackt oder gespeichert. '
        . 'Ein beliebiges WordPress-Plugin benötigt einen kompatiblen Adapter; der Import ist keine Code- oder Signaturprüfung.</p></div>';
    if ($error !== '') {
        echo '<p class="plugin-alert plugin-alert--error" role="alert">' . h($error) . '</p>';
    }
    if (($_GET['approved'] ?? null) === '1') {
        echo '<p class="plugin-alert plugin-alert--success" role="status">Die geprüfte Fassung ist im Katalog verfügbar; '
            . '<a href="admin-plugins.php#plugins-verfuegbar">Installation und Aktivierung erfolgen getrennt in der Plugin-Verwaltung.</a></p>';
    } elseif (($_GET['revoked'] ?? null) === '1') {
        echo '<p class="plugin-alert plugin-alert--success" role="status">Die externe Paketfreigabe wurde zurückgenommen.</p>';
    }
    if ($catalogError !== '') {
        echo '<p role="alert">' . h($catalogError) . '</p>';
    }
    echo '<section class="plugin-card"><h2>1. Paket auswählen</h2>'
        . '<form method="post" enctype="multipart/form-data">'
        . '<input type="hidden" name="csrf" value="' . h(csrfToken()) . '"><input type="hidden" name="action" value="prepare">'
        . '<label for="plugin-package">Portables Adapter-JSON oder Original-ZIP (maximal 16 MiB)</label>'
        . '<input id="plugin-package" type="file" name="package" accept=".json,.zip,application/json,application/zip" required>'
        . '<label for="plugin-adapter">Separates Adapter-JSON (nur für ein ZIP ohne eingebettetes Manifest, maximal 64 KiB)</label>'
        . '<input id="plugin-adapter" type="file" name="adapter" accept=".json,application/json">'
        . '<button type="submit">Paket nur prüfen</button></form>'
        . '<details><summary>Adapterbeispiel und unterstützte Funktionen</summary>'
        . '<p>Quelle und Lizenz dokumentieren; die kombinierte Kennung lautet ext-&lt;system&gt;-&lt;slug&gt;. '
        . 'Bei einem separaten Original-ZIP muss die Quelle zusätzlich genau dessen <code>archive_sha256</code> enthalten. '
        . 'Keine Passwörter oder Zugriffstoken in den Adapter schreiben.</p>'
        . '<pre>' . h(json_encode(['format' => 'hybrid-cms-portable-plugin', 'schema' => 1,
            'source' => ['system' => 'wordpress', 'slug' => 'hinweis-beispiel', 'version' => '1.0',
                'url' => 'https://example.org/hinweis', 'license' => 'MIT'],
            'manifest' => ['schema' => 1, 'id' => 'ext-wordpress-hinweis-beispiel', 'name' => 'Portabler Hinweis',
                'version' => '1.0.0', 'license' => 'MIT', 'capabilities' => ['public.notice'],
                'settings' => ['public.notice' => ['text' => 'Beispielhinweis']]]],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)) . '</pre><ul>';
    foreach (\HybridCms\Plugins\CAPABILITIES as $key => $capability) {
        echo '<li><code>' . h($key) . '</code>: ' . h($capability['label']) . ' (' . h(implode(', ', array_keys($capability['settings']))) . ')</li>';
    }
    echo '</ul></details></section>';
    if ($stage !== null) {
        $candidate = $stage['candidate'];
        $manifest = $candidate['manifest'];
        $source = $candidate['source'];
        echo '<section id="plugin-preview" class="plugin-card"><h2>2. Geprüfte Deklaration bestätigen</h2>'
            . '<dl><dt>Adapter</dt><dd>' . h($manifest['name']) . ' · ' . h($manifest['id'])
            . ' · ' . h($manifest['version']) . '</dd><dt>Adapterlizenz</dt><dd>' . h($manifest['license'])
            . '</dd><dt>Quelle</dt><dd>' . h($source['system']) . ' / ' . h($source['slug']) . ' · ' . h($source['version'])
            . ' · ' . h($source['license']) . ' · ' . h($source['url']) . '</dd>'
            . '<dt>Prüfstatus</dt><dd>' . ($candidate['package_kind'] === 'json'
                ? 'Portables JSON; Originalarchiv nicht beigefügt.' : 'Original-ZIP gelesen und SHA-256 ermittelt; Code nicht übernommen.')
            . '</dd><dt>Paket SHA-256</dt><dd><code>' . h($candidate['package_sha256']) . '</code></dd>'
            . '<dt>Manifest SHA-256</dt><dd><code>' . h($candidate['manifest_sha256']) . '</code></dd></dl>'
            . '<h3>Fähigkeiten und genaue Einstellungen</h3><pre>'
            . h(json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))
            . '</pre><p>Die Vorschau legt keine Fassung an. Prüfsummen belegen die gelesenen Bytes, nicht die Vertrauenswürdigkeit '
            . 'oder Nutzungsrechte des Herstellers. Die Freigabe stellt die Fassung nur zur späteren Installation bereit; sie aktiviert keinen Code.</p>'
            . '<form method="post"><input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
            . '<input type="hidden" name="action" value="approve"><input type="hidden" name="generation" value="'
            . h($stage['generation']) . '"><label><input type="checkbox" name="rights" value="1" required> '
            . 'Ich habe Herkunft, Lizenzbedingungen, Veröffentlichungsrechte und sämtliche Adapter-Einstellungen geprüft '
            . 'und darf die angezeigte Fassung für diese Website verwenden.</label>'
            . '<button type="submit">Geprüfte Fassung freigeben</button></form>'
            . '<form method="post"><input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
            . '<input type="hidden" name="action" value="cancel"><button type="submit">Prüfung verwerfen</button></form></section>';
    }
    echo '<section id="portable-releases" class="plugin-card"><h2>Freigegebene externe Fassungen</h2>';
    if ($records === []) {
        echo '<p>Keine externen Fassungen im Katalog.</p>';
    }
    $selection = splitPluginState();
    foreach ($records as $key => $record) {
        $manifest = $record['manifest'];
        $source = $record['source'];
        $pinned = isset($selection[$manifest['id']])
            && hash_equals($selection[$manifest['id']]['manifest_sha256'], $record['manifest_sha256']);
        echo '<article class="plugin-card"><h3>' . h($manifest['name']) . ' · ' . h($manifest['version']) . '</h3>'
            . '<p>' . h($source['system']) . ' / ' . h($source['slug']) . ' · ' . h($source['version'])
            . ' · ' . h($source['license']) . ' · Freigabe ' . h($record['approved_at']) . '</p>'
            . '<p>Quelle: ' . h($source['url']) . '</p><p>Paket SHA-256: <code>' . h($record['package_sha256']) . '</code></p>';
        if ($pinned) {
            echo '<p>Diese Fassung ist installiert. Ein Versionswechsel oder Entfernen ist in der Plugin-Verwaltung möglich.</p>';
        } else {
            echo '<form method="post"><input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
                . '<input type="hidden" name="action" value="revoke"><input type="hidden" name="release" value="' . h($key)
                . '"><input type="hidden" name="receipt" value="' . h($record['approval_sha256']) . '">'
                . '<label><input type="checkbox" name="confirm" value="1" required> Freigabe dieser Fassung zurücknehmen</label>'
                . '<button type="submit">Katalogfreigabe entfernen</button></form>';
        }
        echo '</article>';
    }
    echo '</section>';
    splitHtmlEnd('', true);
} catch (Throwable $error) {
    splitHttpError($error);
}
