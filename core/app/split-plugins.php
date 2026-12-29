<?php
declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'split-site-config.php';

function splitPluginCatalog(): array
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'split-portable-plugins.php';
    $core = \HybridCms\Plugins\loadCatalog(true);
    foreach ($core['entries'] as $entry) {
        if (str_starts_with($entry['id'], 'ext-')) {
            $core['problems'][] = 'Der Core-Katalog verwendet die reservierte externe Plugin-Kennung: ' . $entry['id'];
        }
    }
    $portable = splitPortablePluginCatalog($core['entries']);
    $core['entries'] = array_merge($core['entries'], $portable['entries']);
    // A corrupt unused external catalog must not disable verified native plugins.
    // Missing active pins are still rejected by the normal graph validation.
    $core['portable_problems'] = $portable['problems'];
    return $core;
}

function splitPluginState(): array
{
    $path = splitSiteConfigFile('plugins.json');
    if (is_link($path)) {
        throw new SplitRuntimeException('Die Plugin-Auswahl darf kein symbolischer Link sein.');
    }
    if (!file_exists($path)) {
        return [];
    }
    $bytes = is_file($path) && is_readable($path) ? file_get_contents($path, false, null, 0, 262145) : false;
    if ($bytes === false || strlen($bytes) > 262144) {
        throw new SplitRuntimeException('Die Plugin-Auswahl ist nicht lesbar oder zu groß.');
    }
    $state = json_decode($bytes, true, 16, JSON_THROW_ON_ERROR);
    if (!is_array($state) || count($state) !== 3 || ($state['schema_version'] ?? null) !== 1
        || ($state['site_id'] ?? null) !== splitSiteConfig()['site_id']
        || !is_array($state['plugins'] ?? null) || !array_is_list($state['plugins'])
        || count($state['plugins']) > 64) {
        throw new SplitRuntimeException('Die Plugin-Auswahl ist ungültig.');
    }
    $plugins = [];
    foreach ($state['plugins'] as $entry) {
        if (!is_array($entry) || count($entry) !== 3 || !is_string($entry['id'] ?? null)
            || preg_match('/\A[a-z0-9][a-z0-9-]{1,63}\z/D', $entry['id']) !== 1
            || !is_bool($entry['enabled'] ?? null) || !is_string($entry['manifest_sha256'] ?? null)
            || preg_match('/\A[a-f0-9]{64}\z/D', $entry['manifest_sha256']) !== 1
            || isset($plugins[$entry['id']])) {
            throw new SplitRuntimeException('Ein gespeicherter Plugin-Eintrag ist ungültig oder doppelt.');
        }
        $plugins[$entry['id']] = $entry;
    }
    ksort($plugins);
    return $plugins;
}

function splitPluginRevision(array $plugins): string
{
    return hash('sha256', json_encode(array_values($plugins), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
}

/** Group the checked local catalog by module and descending available version. */
function splitPluginVersions(array $catalog): array
{
    $versions = [];
    foreach ($catalog['entries'] as $entry) {
        $versions[$entry['id']][] = $entry;
    }
    foreach ($versions as &$entries) {
        usort($entries, static fn(array $a, array $b): int => version_compare($b['version'], $a['version']));
    }
    unset($entries);
    ksort($versions);
    return $versions;
}

/** Keep incompatible future releases visible, but never activate them. */
function splitCompatiblePluginVersions(array $entries): array
{
    return array_values(array_filter($entries, static fn(array $entry): bool => $entry['compatible'] ?? true));
}

/** Find exactly the release approved by this installation, not merely the newest one. */
function splitPluginPinnedEntry(array $versions, array $state): ?array
{
    foreach ($versions[$state['id']] ?? [] as $entry) {
        if (hash_equals($state['manifest_sha256'], \HybridCms\Plugins\manifestDigest($entry['manifest']))) {
            return $entry;
        }
    }
    return null;
}

/** Validate all active pins and their dependency graph without changing state.
 * @return array{manifests: array, issues: array}
 */
function splitPluginGraph(array $plugins, array $catalog): array
{
    $versions = splitPluginVersions($catalog);
    $active = [];
    $issues = [];
    ksort($plugins);
    foreach ($plugins as $id => $state) {
        if (!$state['enabled']) {
            continue;
        }
        $entry = splitPluginPinnedEntry($versions, $state);
        if ($entry === null) {
            $issues['pin:' . $id] = 'Das aktive Plugin ' . $id . ' fehlt im geprüften Katalog oder hat sich geändert.';
            continue;
        }
        if (!($entry['compatible'] ?? true)) {
            $issues['php:' . $id] = $id . ' benötigt PHP ' . $entry['manifest']['requires_php'] . '.';
            continue;
        }
        $active[$id] = $entry['manifest'];
    }
    $requires = [];
    foreach ($active as $id => $manifest) {
        $requires[$id] = [];
        foreach ($manifest['dependencies'] ?? [] as $dependency) {
            $requiredId = $dependency['id'];
            $version = $active[$requiredId]['version'] ?? null;
            if ($version === null
                || version_compare($version, $dependency['min_version'], '<')
                || version_compare($version, $dependency['max_version_exclusive'], '>=')) {
                $issues['dependency:' . $id . ':' . $requiredId] = $id . ' benötigt das aktive Plugin ' . $requiredId
                    . ' ab ' . $dependency['min_version'] . ' und vor ' . $dependency['max_version_exclusive']
                    . ($version === null ? '.' : ' (aktiv: ' . $version . ').');
                continue;
            }
            $requires[$id][] = $requiredId;
        }
    }
    // Visit each dependency first. An active cyclic graph is rejected, never recursively loaded.
    $visiting = [];
    $ordered = [];
    $visit = static function (string $id) use (&$visit, &$visiting, &$ordered, &$issues, $requires, $active): void {
        if (isset($ordered[$id])) {
            return;
        }
        if (isset($visiting[$id])) {
            $issues['cycle:' . $id] = 'Zyklische Plugin-Abhängigkeit bei ' . $id . '.';
            return;
        }
        $visiting[$id] = true;
        foreach ($requires[$id] as $requiredId) {
            $visit($requiredId);
        }
        unset($visiting[$id]);
        $ordered[$id] = $active[$id];
    };
    foreach (array_keys($active) as $id) {
        $visit($id);
    }
    return ['manifests' => $issues === [] ? array_values($ordered) : [], 'issues' => $issues];
}

/**
 * Isolate only failures caused by externally imported releases. Existing native
 * catalog/pin integrity errors stay fail-closed. No persisted selection changes.
 */
function splitIsolatePortablePluginGraph(array $plugins, array $catalog): array
{
    $isolated = [];
    $maxPasses = count($plugins);
    for ($pass = 0; $pass <= $maxPasses; $pass++) {
        $graph = splitPluginGraph($plugins, $catalog);
        if ($graph['issues'] === []) {
            if ($isolated !== []) {
                error_log('Portable plugins unavailable for this request: ' . implode(', ', array_keys($isolated)));
            }
            return $graph['manifests'];
        }
        $remove = [];
        foreach ($graph['issues'] as $key => $issue) {
            [$kind, $id, $dependency] = array_pad(explode(':', $key, 3), 3, '');
            $external = str_starts_with($id, 'ext-')
                || ($kind === 'dependency' && (str_starts_with($dependency, 'ext-') || isset($isolated[$dependency])));
            if (!$external) {
                // A native independent fault must still block just as before.
                throw new SplitRuntimeException($issue);
            }
            $remove[$id] = true;
        }
        foreach ($remove as $id => $_) {
            unset($plugins[$id]);
            $isolated[$id] = true;
        }
    }
    throw new SplitRuntimeException('Externe Plugin-Abhängigkeiten konnten nicht isoliert werden.');
}

function splitActivePlugins(bool $isolatePortableFailures = false): array
{
    $plugins = splitPluginState();
    if (array_filter($plugins, static fn(array $plugin): bool => $plugin['enabled']) === []) {
        return [];
    }
    $catalog = splitPluginCatalog();
    if ($catalog['problems'] !== []) {
        throw new SplitRuntimeException('Der Plugin-Katalog enthält ungültige Einträge.');
    }
    $graph = splitPluginGraph($plugins, $catalog);
    if ($graph['issues'] !== []) {
        if ($isolatePortableFailures) {
            return splitIsolatePortablePluginGraph($plugins, $catalog);
        }
        throw new SplitRuntimeException(reset($graph['issues']));
    }
    return $graph['manifests'];
}

function splitChangePluginState(string $id, string $action, string $expectedRevision, string $actorId, ?string $targetVersion = null): void
{
    if (preg_match('/\A[a-z0-9][a-z0-9-]{1,63}\z/D', $id) !== 1
        || !in_array($action, ['install', 'update', 'enable', 'disable', 'remove'], true)
        || preg_match('/\A[a-f0-9]{64}\z/D', $expectedRevision) !== 1
        || ($targetVersion !== null && (!in_array($action, ['install', 'update'], true)
            || preg_match('/\A\d{1,3}\.\d{1,3}\.\d{1,3}\z/D', $targetVersion) !== 1))) {
        throw new InvalidArgumentException('Ungültige Plugin-Aktion.');
    }
    $siteId = splitSiteConfig()['site_id'];
    $cms = splitCmsDatabase();
    splitAssertAdminActor($cms, $siteId, $actorId);
    $path = splitSiteConfigFile('plugins.json');
    splitAtomicSiteConfigUpdate($path, 'plugin-selection', static function () use (
        $id, $action, $expectedRevision, $cms, $siteId, $actorId, $targetVersion
    ): ?string {
        $plugins = splitPluginState();
        if (!hash_equals(splitPluginRevision($plugins), $expectedRevision)) {
            throw new InvalidArgumentException('Die Plugin-Auswahl wurde geändert. Bitte neu laden.');
        }
        $existing = $plugins[$id] ?? null;
        if (($action === 'install' && $existing !== null)
            || ($action !== 'install' && $existing === null)) {
            throw new InvalidArgumentException('Der Installationsstatus hat sich geändert.');
        }
        if ($action === 'install' && count($plugins) >= 64) {
            throw new InvalidArgumentException('Es sind höchstens 64 Plugins zulässig.');
        }
        $catalog = splitPluginCatalog();
        $versions = splitPluginVersions($catalog);
        $beforeIssues = splitPluginGraph($plugins, $catalog)['issues'];
        if ($action === 'remove') {
            unset($plugins[$id]);
        } elseif ($action === 'disable') {
            $plugins[$id]['enabled'] = false;
        } else {
            $entry = null;
            if ($action === 'enable') {
                $entry = splitPluginPinnedEntry($versions, $existing);
                if ($entry === null) {
                    throw new InvalidArgumentException('Das Plugin hat sich geändert und muss zuerst aktualisiert werden.');
                }
            } else {
                foreach ($versions[$id] ?? [] as $release) {
                    if (($targetVersion === null && ($release['compatible'] ?? true))
                        || $release['version'] === $targetVersion) {
                        $entry = $release;
                        break;
                    }
                }
            }
            if ($catalog['problems'] !== [] || !is_array($entry)) {
                throw new InvalidArgumentException('Die Plugin-Version ist nicht im fehlerfreien, geprüften Katalog verfügbar.');
            }
            if (!($entry['compatible'] ?? true)) {
                throw new InvalidArgumentException('Diese Plugin-Version benötigt PHP ' . $entry['manifest']['requires_php'] . '.');
            }
            $digest = \HybridCms\Plugins\manifestDigest($entry['manifest']);
            $plugins[$id] = [
                'id' => $id,
                'enabled' => $action === 'enable' ? true : ($existing['enabled'] ?? false),
                'manifest_sha256' => $digest,
            ];
        }
        // A state change must never invalidate another active module. Existing errors
        // may be repaired individually; disabled modules can be prepared in any order.
        $afterIssues = splitPluginGraph($plugins, $catalog)['issues'];
        $newIssues = array_diff_key($afterIssues, $beforeIssues);
        if ($newIssues !== []) {
            throw new InvalidArgumentException(reset($newIssues));
        }
        if (($plugins[$id]['enabled'] ?? false) && in_array($action, ['enable', 'update'], true)) {
            foreach ($afterIssues as $key => $issue) {
                if ($key === 'pin:' . $id || str_starts_with($key, 'dependency:' . $id . ':')
                    || str_ends_with($key, ':' . $id)) {
                    throw new InvalidArgumentException($issue);
                }
            }
        }
        ksort($plugins);
        if (hash_equals(splitPluginRevision($plugins), $expectedRevision)) {
            return null;
        }
        splitRecordAudit($cms, $siteId, $actorId, 'plugin.change_requested', 'plugin', $id,
            ['action' => $action, 'target_version' => $targetVersion], gmdate('Y-m-d\TH:i:s\Z'));
        return json_encode(['schema_version' => 1, 'site_id' => $siteId, 'plugins' => array_values($plugins)],
            JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
    }, static function () use ($cms, $siteId, $actorId, $id, $action, $targetVersion): void {
        splitRecordAudit($cms, $siteId, $actorId, 'plugin.changed', 'plugin', $id,
            ['action' => $action, 'target_version' => $targetVersion], gmdate('Y-m-d\TH:i:s\Z'));
    });
}

function splitPluginSlot(array $plugins, string $slot): string
{
    $html = '';
    foreach ($plugins as $plugin) {
        foreach ($plugin['capabilities'] as $capability) {
            $definition = \HybridCms\Plugins\CAPABILITIES[$capability];
            if ($definition['slot'] !== $slot || !isset($plugin['settings'][$capability]['text'])) {
                continue;
            }
            $text = h($plugin['settings'][$capability]['text']);
            $html .= $slot === 'public.footer.note'
                ? '<span class="plugin-footer-note">' . $text . '</span>'
                : '<aside class="plugin-note" role="note"><p>' . $text . '</p></aside>';
        }
    }
    return $html;
}

function splitPluginAdminLinks(array $plugins): array
{
    $links = [];
    foreach ($plugins as $plugin) {
        if (in_array('admin.nav-link', $plugin['capabilities'], true)) {
            $links[] = $plugin['settings']['admin.nav-link'];
        }
    }
    return $links;
}

function splitPluginPublicApi(array $plugins, string $id): ?array
{
    foreach ($plugins as $plugin) {
        if ($plugin['id'] === $id && in_array('public.api-info', $plugin['capabilities'], true)) {
            $info = $plugin['settings']['public.api-info'];
            return ['plugin' => $id, 'title' => $info['title'], 'text' => $info['text']];
        }
    }
    return null;
}
