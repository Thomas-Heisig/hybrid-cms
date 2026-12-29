<?php
declare(strict_types=1);

namespace HybridCms\Plugins;

require_once __DIR__ . '/storage.php';

/**
 * Declarative extension registry: an extension is data, never code.
 *
 * Every capability is implemented by this core and writes into a fixed slot.
 * Loading arbitrary third-party PHP and sandboxing it stays a separate,
 * unimplemented step; nothing here executes extension-supplied code.
 */
const SCHEMA = 1;
const CATALOG_FILE = __DIR__ . '/../config/plugins/catalog.json';
const MAX_CATALOG_BYTES = 262144;
const MAX_MANIFEST_BYTES = 32768;
const MAX_STATE_BYTES = 262144;
const MAX_PLUGINS = 64;
const MAX_PROBLEMS = 40;
const ID_PATTERN = '/\A[a-z0-9][a-z0-9-]{1,63}\z/D';
const VERSION_PATTERN = '/\A\d{1,3}\.\d{1,3}\.\d{1,3}\z/D';
const PHP_PATTERN = '/\A\d{1,2}\.\d{1,2}(?:\.\d{1,2})?\z/D';
const CONTROL_CHARS = '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/';
const MANIFEST_FIELDS = ['schema','id','name','version','description','author','homepage','license','requires_php','capabilities','settings','dependencies'];
const CATALOG_FIELDS = ['id','version','name','description','author','homepage','license','manifest','sha256'];

/** The complete capability surface. Each entry names one slot and its required settings. */
const CAPABILITIES = [
    'public.notice' => [
        'slot' => 'public.main.before',
        'label' => 'Hinweis im öffentlichen Inhalt',
        'settings' => ['text' => ['type' => 'text', 'max' => 500]],
    ],
    'public.footer-note' => [
        'slot' => 'public.footer.note',
        'label' => 'Zusatz im öffentlichen Fußbereich',
        'settings' => ['text' => ['type' => 'text', 'max' => 200]],
    ],
    'public.api-info' => [
        'slot' => 'public.api',
        'label' => 'Öffentliche Plugin-API-Information',
        'settings' => [
            'title' => ['type' => 'text', 'max' => 120],
            'text' => ['type' => 'text', 'max' => 500],
        ],
    ],
    'admin.nav-link' => [
        'slot' => 'admin.nav',
        'label' => 'Zusätzlicher Link in der Redaktion',
        'settings' => [
            'label' => ['type' => 'text', 'max' => 40],
            'url' => ['type' => 'https-url', 'max' => 2048],
        ],
    ],
];

function problem(array &$problems, string $message): void
{
    if (count($problems) < MAX_PROBLEMS) {
        $problems[] = $message;
    }
}

function settingText(mixed $value, int $max): ?string
{
    if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || preg_match(CONTROL_CHARS, $value) === 1) {
        return null;
    }
    $text = trim($value);
    return $text === '' || mb_strlen($text) > $max ? null : $text;
}

function settingHttpsUrl(mixed $value, int $max): ?string
{
    if (!is_string($value) || strlen($value) > $max || !mb_check_encoding($value, 'UTF-8')) {
        return null;
    }
    $url = trim($value);
    if (filter_var($url, FILTER_VALIDATE_URL) === false) {
        return null;
    }
    $parts = parse_url($url);
    return is_array($parts) && ($parts['scheme'] ?? '') === 'https' &&
        !isset($parts['user']) && !isset($parts['pass']) ? $url : null;
}

/** @return array{0:bool,1:?string} */
function settingValue(array $spec, mixed $value): array
{
    $type = $spec['type'] ?? '';
    $max = (int)($spec['max'] ?? 0);
    $normalized = $type === 'https-url' ? settingHttpsUrl($value, $max) : settingText($value, $max);
    return [$normalized !== null, $normalized];
}

/**
 * Validate one manifest and return its canonical form.
 *
 * @return array{problems:list<string>,manifest:?array<string,mixed>}
 */
function inspectManifest(mixed $value, bool $checkRuntime = true): array
{
    $problems = [];
    if (!is_array($value) || array_is_list($value)) {
        return ['problems' => ['Das Manifest ist kein JSON-Objekt.'], 'manifest' => null];
    }
    foreach (array_diff(array_keys($value), MANIFEST_FIELDS) as $unknown) {
        problem($problems, 'Unbekanntes Manifestfeld: ' . $unknown);
    }
    if (($value['schema'] ?? null) !== SCHEMA) {
        problem($problems, 'Das Manifest benötigt "schema": ' . SCHEMA . '.');
    }
    $id = $value['id'] ?? null;
    if (!is_string($id) || preg_match(ID_PATTERN, $id) !== 1) {
        problem($problems, 'Die Kennung muss aus Kleinbuchstaben, Ziffern und Bindestrichen bestehen.');
    }
    $name = settingText($value['name'] ?? null, 80);
    if ($name === null) {
        problem($problems, 'Ein Name mit 1 bis 80 Zeichen ist erforderlich.');
    }
    $version = $value['version'] ?? null;
    if (!is_string($version) || preg_match(VERSION_PATTERN, $version) !== 1) {
        problem($problems, 'Die Version muss dem Muster 1.0.0 entsprechen.');
    }
    $optional = [];
    foreach (['description' => 300, 'author' => 120, 'license' => 40] as $field => $max) {
        if (!array_key_exists($field, $value)) {
            continue;
        }
        $optional[$field] = settingText($value[$field], $max);
        if ($optional[$field] === null) {
            problem($problems, 'Das Feld "' . $field . '" ist ungültig oder zu lang.');
        }
    }
    if (array_key_exists('homepage', $value)) {
        $optional['homepage'] = settingHttpsUrl($value['homepage'], 2048);
        if ($optional['homepage'] === null) {
            problem($problems, 'Die Projektadresse muss eine absolute HTTPS-Adresse sein.');
        }
    }
    if (array_key_exists('requires_php', $value)) {
        $requires = $value['requires_php'];
        if (!is_string($requires) || preg_match(PHP_PATTERN, $requires) !== 1) {
            problem($problems, '"requires_php" muss eine PHP-Version wie 8.3 sein.');
        } elseif ($checkRuntime && version_compare(PHP_VERSION, $requires, '<')) {
            problem($problems, 'Diese Installation erfüllt PHP ' . $requires . ' nicht.');
        }
    }
    // Dependencies name declarative modules and bounded compatible release versions.
    // The field is optional so existing canonical manifest digests remain unchanged.
    $dependencies = [];
    if (array_key_exists('dependencies', $value)) {
        $rawDependencies = $value['dependencies'];
        if (!is_array($rawDependencies) || !array_is_list($rawDependencies) || count($rawDependencies) > MAX_PLUGINS) {
            problem($problems, '"dependencies" muss eine Liste von höchstens ' . MAX_PLUGINS . ' Abhängigkeiten sein.');
        } else {
            foreach ($rawDependencies as $dependency) {
                if (!is_array($dependency) || count($dependency) !== 3
                    || !is_string($dependency['id'] ?? null) || preg_match(ID_PATTERN, $dependency['id']) !== 1
                    || !is_string($dependency['min_version'] ?? null)
                    || preg_match(VERSION_PATTERN, $dependency['min_version']) !== 1
                    || !is_string($dependency['max_version_exclusive'] ?? null)
                    || preg_match(VERSION_PATTERN, $dependency['max_version_exclusive']) !== 1
                    || version_compare($dependency['min_version'], $dependency['max_version_exclusive'], '>=')) {
                    problem($problems, 'Ungültige Modulabhängigkeit oder Versionsgrenze.');
                    continue;
                }
                $dependencyId = $dependency['id'];
                if ($dependencyId === $id || isset($dependencies[$dependencyId])) {
                    problem($problems, 'Eigene oder doppelte Modulabhängigkeit: ' . $dependencyId);
                    continue;
                }
                $dependencies[$dependencyId] = ['id' => $dependencyId,
                    'min_version' => $dependency['min_version'],
                    'max_version_exclusive' => $dependency['max_version_exclusive']];
            }
        }
        ksort($dependencies);
    }
    $capabilities = $value['capabilities'] ?? null;
    if (!is_array($capabilities) || !array_is_list($capabilities) || $capabilities === []) {
        problem($problems, 'Mindestens eine Fähigkeit ist erforderlich.');
        $capabilities = [];
    }
    $declared = [];
    foreach ($capabilities as $capability) {
        if (!is_string($capability) || !isset(CAPABILITIES[$capability])) {
            problem($problems, 'Unbekannte Fähigkeit: ' . (is_string($capability) ? $capability : gettype($capability)));
            continue;
        }
        if (isset($declared[$capability])) {
            problem($problems, 'Doppelte Fähigkeit: ' . $capability);
            continue;
        }
        $declared[$capability] = true;
    }
    // Settings are nested per capability so equal keys cannot collide.
    $settings = $value['settings'] ?? [];
    if (!is_array($settings) || array_is_list($settings)) {
        problem($problems, '"settings" muss ein JSON-Objekt sein.');
        $settings = [];
    }
    foreach (array_diff(array_keys($settings), array_keys($declared)) as $unknown) {
        problem($problems, 'Unbekannter Einstellungsbereich: ' . $unknown);
    }
    $normalizedSettings = [];
    foreach (array_keys($declared) as $capability) {
        $group = $settings[$capability] ?? null;
        if (!is_array($group) || array_is_list($group)) {
            problem($problems, 'Die Einstellungen für "' . $capability . '" fehlen.');
            continue;
        }
        $required = CAPABILITIES[$capability]['settings'];
        foreach (array_diff(array_keys($group), array_keys($required)) as $unknown) {
            problem($problems, 'Unbekannte Einstellung "' . $unknown . '" für ' . $capability . '.');
        }
        foreach ($required as $key => $spec) {
            if (!array_key_exists($key, $group)) {
                problem($problems, 'Die Einstellung "' . $key . '" für ' . $capability . ' fehlt.');
                continue;
            }
            [$ok, $normalized] = settingValue($spec, $group[$key]);
            if (!$ok) {
                problem($problems, 'Die Einstellung "' . $key . '" für ' . $capability . ' ist ungültig.');
                continue;
            }
            $normalizedSettings[$capability][$key] = $normalized;
        }
    }
    if ($problems !== []) {
        return ['problems' => $problems, 'manifest' => null];
    }
    $manifest = ['schema' => SCHEMA, 'id' => $id, 'name' => $name, 'version' => $version];
    foreach (['description', 'author', 'homepage', 'license'] as $field) {
        if (isset($optional[$field])) {
            $manifest[$field] = $optional[$field];
        }
    }
    if (isset($value['requires_php'])) {
        $manifest['requires_php'] = $value['requires_php'];
    }
    $manifest['capabilities'] = array_keys($declared);
    $manifest['settings'] = $normalizedSettings;
    if ($dependencies !== []) {
        $manifest['dependencies'] = array_values($dependencies);
    }
    return ['problems' => [], 'manifest' => $manifest];
}

/** @param array<string,mixed> $manifest */
function manifestDigest(array $manifest): string
{
    return hash('sha256', json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

/** @return array{entries:list<array<string,mixed>>,problems:list<string>} */
function loadCatalog(bool $allowIncompatible = false): array
{
    $problems = [];
    if (!is_file(CATALOG_FILE)) {
        return ['entries' => [], 'problems' => ['Kein Katalog vorhanden.']];
    }
    $raw = @file_get_contents(CATALOG_FILE, false, null, 0, MAX_CATALOG_BYTES + 1);
    if ($raw === false || strlen($raw) > MAX_CATALOG_BYTES) {
        return ['entries' => [], 'problems' => ['Der Katalog ist nicht lesbar oder zu groß.']];
    }
    try {
        $data = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
    } catch (\JsonException) {
        return ['entries' => [], 'problems' => ['Der Katalog enthält ungültiges JSON.']];
    }
    if (!is_array($data) || ($data['schema'] ?? null) !== SCHEMA ||
        !isset($data['plugins']) || !is_array($data['plugins']) || !array_is_list($data['plugins'])) {
        return ['entries' => [], 'problems' => ['Der Katalog benötigt "schema": ' . SCHEMA . ' und eine Plugin-Liste.']];
    }
    $directory = realpath(dirname(CATALOG_FILE));
    if ($directory === false) {
        return ['entries' => [], 'problems' => ['Das Katalogverzeichnis ist nicht verfügbar.']];
    }
    $entries = [];
    $seen = [];
    foreach ($data['plugins'] as $index => $entry) {
        $label = 'Eintrag ' . ($index + 1);
        if (!is_array($entry) || array_is_list($entry)) {
            problem($problems, $label . ': kein JSON-Objekt.');
            continue;
        }
        $unknown = array_diff(array_keys($entry), CATALOG_FIELDS);
        if ($unknown !== []) {
            problem($problems, $label . ': unbekannte Felder (' . implode(', ', $unknown) . ').');
            continue;
        }
        $id = $entry['id'] ?? null;
        if (!is_string($id) || preg_match(ID_PATTERN, $id) !== 1) {
            problem($problems, $label . ': ungültige Kennung.');
            continue;
        }
        $label = $id;
        if (!is_string($entry['version'] ?? null) || preg_match(VERSION_PATTERN, $entry['version']) !== 1 ||
            settingText($entry['name'] ?? null, 80) === null) {
            problem($problems, $label . ': Version oder Name fehlen.');
            continue;
        }
        // Multiple releases may coexist, but a release identity must be unique.
        $releaseKey = $id . ':' . implode('.', array_map('intval', explode('.', $entry['version'])));
        if (isset($seen[$releaseKey])) {
            problem($problems, $label . ': doppelte Kennung und Version im Katalog.');
            continue;
        }
        $seen[$releaseKey] = true;
        $relative = $entry['manifest'] ?? null;
        if (!is_string($relative) || $relative === '' || str_starts_with($relative, '/') ||
            preg_match('~\A[A-Za-z0-9][A-Za-z0-9._/-]*\z~D', $relative) !== 1 ||
            in_array('..', explode('/', $relative), true)) {
            problem($problems, $label . ': ungültiger Manifestpfad.');
            continue;
        }
        $path = realpath($directory . '/' . $relative);
        if ($path === false || !is_file($path) || !str_starts_with($path, $directory . DIRECTORY_SEPARATOR)) {
            problem($problems, $label . ': Manifestdatei fehlt oder liegt außerhalb des Katalogs.');
            continue;
        }
        $bytes = @file_get_contents($path, false, null, 0, MAX_MANIFEST_BYTES + 1);
        if ($bytes === false || strlen($bytes) > MAX_MANIFEST_BYTES) {
            problem($problems, $label . ': Manifest nicht lesbar oder zu groß.');
            continue;
        }
        $digest = $entry['sha256'] ?? null;
        if (!is_string($digest) || preg_match('/\A[a-f0-9]{64}\z/D', $digest) !== 1 ||
            !hash_equals($digest, hash('sha256', $bytes))) {
            problem($problems, $label . ': Prüfsumme des Manifests stimmt nicht.');
            continue;
        }
        try {
            $manifest = json_decode($bytes, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            problem($problems, $label . ': Manifest enthält ungültiges JSON.');
            continue;
        }
        $inspected = inspectManifest($manifest, !$allowIncompatible);
        if ($inspected['manifest'] === null) {
            foreach ($inspected['problems'] as $detail) {
                problem($problems, $label . ': ' . $detail);
            }
            continue;
        }
        if ($inspected['manifest']['id'] !== $id || $inspected['manifest']['version'] !== $entry['version']) {
            problem($problems, $label . ': Katalogeintrag und Manifest widersprechen sich.');
            continue;
        }
        $entries[] = [
            'id' => $id,
            'version' => $entry['version'],
            'name' => $inspected['manifest']['name'],
            'description' => $inspected['manifest']['description'] ?? (settingText($entry['description'] ?? null, 300) ?? ''),
            'author' => $inspected['manifest']['author'] ?? (settingText($entry['author'] ?? null, 120) ?? ''),
            'homepage' => $inspected['manifest']['homepage'] ?? null,
            'license' => $inspected['manifest']['license'] ?? null,
            'capabilities' => $inspected['manifest']['capabilities'],
            'compatible' => !isset($inspected['manifest']['requires_php'])
                || version_compare(PHP_VERSION, $inspected['manifest']['requires_php'], '>='),
            'file_sha256' => $digest,
            'manifest' => $inspected['manifest'],
        ];
    }
    return ['entries' => $entries, 'problems' => $problems];
}

function stateFile(): string
{
    return \starterPrivateFile('plugins.json');
}

/** @return array{schema:int,plugins:list<array<string,mixed>>,problems:list<string>} */
function readState(): array
{
    try {
        $state = \starterStorage()->pluginState();
    } catch (\Throwable) {
        return ['schema' => SCHEMA, 'plugins' => [], 'problems' => ['Der Erweiterungsspeicher ist nicht verfügbar.']];
    }
    if ($state === null) { return readLegacyState(); }
    return validateState($state);
}

function readLegacyState(): array
{
    $empty = ['schema' => SCHEMA, 'plugins' => [], 'problems' => []];
    $path = stateFile();
    if (!is_file($path)) {
        return $empty;
    }
    try {
        $state = \starterReadJson($path, MAX_STATE_BYTES);
    } catch (\Throwable) {
        return ['schema' => SCHEMA, 'plugins' => [], 'problems' => ['Der Erweiterungszustand ist nicht lesbar.']];
    }
    return validateState($state);
}

function validateState(array $state): array
{
    if (array_diff(array_keys($state), ['schema', 'plugins']) !== [] ||
        ($state['schema'] ?? null) !== SCHEMA || !isset($state['plugins']) ||
        !is_array($state['plugins']) || !array_is_list($state['plugins'])) {
        return ['schema' => SCHEMA, 'plugins' => [], 'problems' => ['Der Erweiterungszustand ist ungültig.']];
    }
    $plugins = [];
    $problems = [];
    $seen = [];
    foreach ($state['plugins'] as $record) {
        if (!is_array($record) || array_diff(array_keys($record), ['id','enabled','installed_at','manifest_sha256','manifest']) !== []
            || !is_string($record['id'] ?? null) || preg_match(ID_PATTERN, $record['id']) !== 1
            || !is_bool($record['enabled'] ?? null) || !is_string($record['installed_at'] ?? null)) {
            problem($problems, 'Ein gespeicherter Eintrag ist ungültig.');
            continue;
        }
        if (isset($seen[$record['id']])) {
            problem($problems, $record['id'] . ': doppelter Eintrag im Zustand.');
            continue;
        }
        $seen[$record['id']] = true;
        if (count($plugins) >= MAX_PLUGINS) {
            problem($problems, 'Es sind höchstens ' . MAX_PLUGINS . ' Erweiterungen zulässig.');
            break;
        }
        $inspected = inspectManifest($record['manifest'] ?? null);
        if ($inspected['manifest'] === null || $inspected['manifest']['id'] !== $record['id']) {
            problem($problems, $record['id'] . ': gespeichertes Manifest ist ungültig.');
            continue;
        }
        $digest = $record['manifest_sha256'] ?? null;
        if (!is_string($digest) || !hash_equals($digest, manifestDigest($inspected['manifest']))) {
            problem($problems, $record['id'] . ': Prüfsumme des Manifests stimmt nicht.');
            continue;
        }
        $plugins[] = [
            'id' => $record['id'],
            'enabled' => ($record['enabled'] ?? false) === true,
            'installed_at' => is_string($record['installed_at'] ?? null) ? $record['installed_at'] : '',
            'manifest_sha256' => $digest,
            'manifest' => $inspected['manifest'],
        ];
    }
    return ['schema' => SCHEMA, 'plugins' => $plugins, 'problems' => $problems];
}

/** @param list<array<string,mixed>> $plugins */
function writeState(array $plugins): void
{
    $records = [];
    foreach ($plugins as $plugin) {
        $records[] = [
            'id' => $plugin['id'],
            'enabled' => $plugin['enabled'] === true,
            'installed_at' => (string)$plugin['installed_at'],
            'manifest_sha256' => $plugin['manifest_sha256'],
            'manifest' => $plugin['manifest'],
        ];
    }
    $state = ['schema' => SCHEMA, 'plugins' => $records];
    $store = \starterStorage();
    if ($store->pluginState() === null) {
        \starterAtomicJson(stateFile(), $state);
        return;
    }
    $store->savePluginState($state);
}

function migrateState(): bool
{
    return \starterLocked('plugins.lock', LOCK_EX, static function (): bool {
        $legacy = readLegacyState();
        if ($legacy['problems'] !== []) {
            throw new \RuntimeException('Der bisherige Erweiterungszustand ist beschädigt und wurde nicht übernommen.');
        }
        unset($legacy['problems']);
        $store = \starterStorage();
        $current = $store->pluginState();
        if ($current !== null) {
            if (is_file(stateFile()) && $current !== $legacy) {
                throw new \RuntimeException('Datei und Speicher enthalten unterschiedliche Erweiterungszustände; keine Daten wurden überschrieben.');
            }
            return false;
        }
        return $store->initializePluginState($legacy);
    });
}

function mutateState(callable $work): mixed
{
    return \starterLocked('plugins.lock', LOCK_EX, static function () use ($work): mixed {
        $state = readState();
        if ($state['problems'] !== []) {
            throw new \RuntimeException('Der Erweiterungszustand ist beschädigt. Bitte zuerst prüfen.');
        }
        return $work($state['plugins']);
    });
}

/** @return array{ok:bool,message:string} */
function install(string $id, bool $enable = false): array
{
    if (preg_match(ID_PATTERN, $id) !== 1) {
        return ['ok' => false, 'message' => 'Ungültige Erweiterungskennung.'];
    }
    $catalog = loadCatalog();
    $entry = null;
    foreach ($catalog['entries'] as $candidate) {
        if ($candidate['id'] === $id) {
            $entry = $candidate;
            break;
        }
    }
    if ($entry === null) {
        return ['ok' => false, 'message' => 'Die Erweiterung steht nicht im geprüften Katalog.'];
    }
    try {
        return mutateState(static function (array $plugins) use ($entry, $enable, $id): array {
            $record = [
                'id' => $id,
                'enabled' => $enable,
                'installed_at' => gmdate('c'),
                'manifest_sha256' => manifestDigest($entry['manifest']),
                'manifest' => $entry['manifest'],
            ];
            $replaced = false;
            foreach ($plugins as $index => $plugin) {
                if ($plugin['id'] === $id) {
                    $record['installed_at'] = $plugin['installed_at'] !== '' ? $plugin['installed_at'] : $record['installed_at'];
                    $plugins[$index] = $record;
                    $replaced = true;
                    break;
                }
            }
            if (!$replaced) {
                if (count($plugins) >= MAX_PLUGINS) {
                    return ['ok' => false, 'message' => 'Es sind höchstens ' . MAX_PLUGINS . ' Erweiterungen zulässig.'];
                }
                $plugins[] = $record;
            }
            writeState($plugins);
            return ['ok' => true, 'message' => ($replaced ? 'Erweiterung aktualisiert: ' : 'Erweiterung installiert: ') . $id];
        });
    } catch (\Throwable $error) {
        return ['ok' => false, 'message' => $error->getMessage()];
    }
}

/** @return array{ok:bool,message:string} */
function setEnabled(string $id, bool $enabled): array
{
    try {
        return mutateState(static function (array $plugins) use ($id, $enabled): array {
            foreach ($plugins as $index => $plugin) {
                if ($plugin['id'] !== $id) {
                    continue;
                }
                $plugins[$index]['enabled'] = $enabled;
                writeState($plugins);
                return ['ok' => true, 'message' => ($enabled ? 'Erweiterung aktiviert: ' : 'Erweiterung deaktiviert: ') . $id];
            }
            return ['ok' => false, 'message' => 'Die Erweiterung ist nicht installiert.'];
        });
    } catch (\Throwable $error) {
        return ['ok' => false, 'message' => $error->getMessage()];
    }
}

/** @return array{ok:bool,message:string} */
function remove(string $id): array
{
    try {
        return mutateState(static function (array $plugins) use ($id): array {
            $remaining = array_values(array_filter($plugins, static fn(array $plugin): bool => $plugin['id'] !== $id));
            if (count($remaining) === count($plugins)) {
                return ['ok' => false, 'message' => 'Die Erweiterung ist nicht installiert.'];
            }
            writeState($remaining);
            return ['ok' => true, 'message' => 'Erweiterung entfernt: ' . $id];
        });
    } catch (\Throwable $error) {
        return ['ok' => false, 'message' => $error->getMessage()];
    }
}

/**
 * Enabled and verified extensions in slot order.
 *
 * @return array{plugins:list<array<string,mixed>>,problems:list<string>}
 */
function activePlugins(): array
{
    try {
        $state = readState();
    } catch (\Throwable) {
        return ['plugins' => [], 'problems' => ['Der Erweiterungszustand ist nicht verfügbar.']];
    }
    $plugins = [];
    foreach ($state['plugins'] as $plugin) {
        if ($plugin['enabled']) {
            $plugins[] = $plugin;
        }
    }
    return ['plugins' => $plugins, 'problems' => $state['problems']];
}

/** Render one slot. A broken extension never breaks the public page. */
function renderSlot(string $slot): string
{
    try {
        $active = activePlugins();
    } catch (\Throwable) {
        return '';
    }
    $html = '';
    foreach ($active['plugins'] as $plugin) {
        foreach ($plugin['manifest']['capabilities'] as $capability) {
            $definition = CAPABILITIES[$capability] ?? null;
            if ($definition === null || $definition['slot'] !== $slot) {
                continue;
            }
            $text = $plugin['manifest']['settings'][$capability]['text'] ?? '';
            $html .= $slot === 'public.footer.note'
                ? '<span class="plugin-footer-note">' . \h($text) . '</span>'
                : '<aside class="plugin-note" role="note"><p>' . \h($text) . '</p></aside>';
        }
    }
    return $html;
}

/** @return list<array{label:string,url:string}> */
function adminNavLinks(): array
{
    $links = [];
    try {
        $active = activePlugins();
    } catch (\Throwable) {
        return $links;
    }
    foreach ($active['plugins'] as $plugin) {
        if (!in_array('admin.nav-link', $plugin['manifest']['capabilities'], true)) {
            continue;
        }
        $settings = $plugin['manifest']['settings']['admin.nav-link'] ?? [];
        $url = settingHttpsUrl($settings['url'] ?? null, 2048);
        $label = settingText($settings['label'] ?? null, 40);
        if ($url !== null && $label !== null) {
            $links[] = ['label' => $label, 'url' => $url];
        }
    }
    return $links;
}

/** @return array{installed:int,enabled:int,available:int,problems:list<string>} */
function summary(): array
{
    $state = readState();
    $catalog = loadCatalog();
    $enabled = 0;
    foreach ($state['plugins'] as $plugin) {
        if ($plugin['enabled']) {
            $enabled++;
        }
    }
    $installedIds = array_column($state['plugins'], 'id');
    $available = 0;
    foreach ($catalog['entries'] as $entry) {
        if (!in_array($entry['id'], $installedIds, true)) {
            $available++;
        }
    }
    return [
        'installed' => count($state['plugins']),
        'enabled' => $enabled,
        'available' => $available,
        'problems' => array_merge($state['problems'], $catalog['problems']),
    ];
}

/** @return list<array<string,mixed>> */
function installedPlugins(): array
{
    return readState()['plugins'];
}
