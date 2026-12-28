<?php
declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'calculator.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'split-site-config.php';
require_once __DIR__.'/split-calculator-tools.php';

function splitCalculatorState(): array
{
    $siteId = splitSiteConfig()['site_id'];
    $path = splitSiteConfigFile('calculators.json');
    if (is_link($path)) {
        throw new SplitRuntimeException('Die Rechnerkonfiguration darf kein symbolischer Link sein.');
    }
    if (!file_exists($path)) {
        return ['schema_version' => 1, 'site_id' => $siteId, 'enabled' => false, 'definitions' => []];
    }
    $bytes = is_file($path) && is_readable($path) ? file_get_contents($path, false, null, 0, 60001) : false;
    if (!is_string($bytes) || strlen($bytes) > 60000) {
        throw new SplitRuntimeException('Die Rechnerkonfiguration ist nicht lesbar oder zu groß.');
    }
    try {
        return splitValidateCalculatorState(json_decode($bytes, true, 32, JSON_THROW_ON_ERROR), $siteId);
    } catch (JsonException | InvalidArgumentException $error) {
        throw new SplitRuntimeException('Die Rechnerkonfiguration ist ungültig.', 0, $error);
    }
}

function splitValidateCalculatorState(mixed $state, string $siteId): array
{
    if (!is_array($state) || count($state) !== 4
        || ($state['schema_version'] ?? null) !== 1 || ($state['site_id'] ?? null) !== $siteId
        || !is_bool($state['enabled'] ?? null) || !is_array($state['definitions'] ?? null)
        || !array_is_list($state['definitions']) || count($state['definitions']) > 100) {
        throw new InvalidArgumentException('Ungültiger Rechnerbestand.');
    }
    $items = [];
    foreach ($state['definitions'] as $definition) {
        if (!is_array($definition)) {
            throw new InvalidArgumentException('Eine Rechnerdefinition ist ungültig.');
        }
        $allowed = ($definition['kind'] ?? null) === 'calculator'
            ? ['kind', 'status', 'id', 'title', 'inputs', 'formula', 'hints', 'unit']
            : ['kind', 'status', 'id', 'title', 'columns', 'rows'];
        if (array_diff(array_keys($definition), $allowed) !== []) {
            throw new InvalidArgumentException('Die Definition enthält unbekannte Felder.');
        }
        foreach (['inputs' => ['key', 'label', 'unit', 'type', 'required', 'min', 'max', 'options'],
            'columns' => ['key', 'label', 'unit', 'type', 'format']] as $group => $keys) {
            if (!isset($definition[$group]) || !is_array($definition[$group])) {
                continue;
            }
            foreach ($definition[$group] as $entry) {
                if (!is_array($entry) || array_diff(array_keys($entry), $keys) !== []) {
                    throw new InvalidArgumentException('Eine Eingabe oder Spalte enthält unbekannte Felder.');
                }
                $options = $entry['options'] ?? [];
                if (!is_array($options) || !array_is_list($options)) {
                    throw new InvalidArgumentException('Die Auswahloptionen sind ungültig.');
                }
                foreach ($options as $option) {
                    if (!is_array($option) || array_diff(array_keys($option), ['value', 'label']) !== []) {
                        throw new InvalidArgumentException('Eine Auswahloption enthält unbekannte Felder.');
                    }
                }
            }
        }
        $definition = \HybridCms\Calculator\normalizeDefinition($definition);
        if (isset($items[$definition['id']])) {
            throw new InvalidArgumentException('Eine Rechnerkennung ist doppelt.');
        }
        $items[$definition['id']] = $definition;
    }
    $state['definitions'] = array_values($items);
    return $state;
}

/** Public output exists only when enabled and at least one usable item is published. */
function splitPublicCalculatorDefinitions(?array $state = null): array
{
    $state ??= splitCalculatorState();
    if (!$state['enabled']) {
        return [];
    }
    return array_values(array_filter($state['definitions'], static fn(array $item): bool =>
        $item['status'] === 'published' && ($item['kind'] === 'calculator' || $item['rows'] !== [])
    ));
}

function splitPublicCalculatorAvailable():bool {
    return splitPublicCalculatorDefinitions()!==[]||splitPublicAuditedCalculatorTools()!==[];
}

function splitCalculatorRevision(array $state): string
{
    return hash('sha256', json_encode($state, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
}

function splitSaveCalculatorState(array $state, string $expected, string $actorId): bool
{
    $siteId = splitSiteConfig()['site_id'];
    $state = splitValidateCalculatorState($state, $siteId);
    $bytes = json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    if (strlen($bytes) > 60000 || preg_match('/\A[a-f0-9]{64}\z/D', $expected) !== 1) {
        throw new InvalidArgumentException('Der Rechnerbestand ist zu groß oder die Revision ungültig.');
    }
    $cms = splitCmsDatabase();
    splitAssertAdminActor($cms, $siteId, $actorId);
    $reportSaved = true;
    splitAtomicSiteConfigUpdate(splitSiteConfigFile('calculators.json'), 'calculators',
        static function () use ($state, $expected, $bytes, $cms, $siteId, $actorId): ?string {
            $current = splitCalculatorState();
            if (!hash_equals(splitCalculatorRevision($current), $expected)) {
                throw new InvalidArgumentException('Die Rechner wurden zwischenzeitlich geändert. Bitte neu laden.');
            }
            if (hash_equals(splitCalculatorRevision($current), splitCalculatorRevision($state))) {
                return null;
            }
            splitRecordAudit($cms, $siteId, $actorId, 'calculators.change_requested', 'site', $siteId,
                ['definitions' => count($state['definitions'])], gmdate('Y-m-d\TH:i:s\Z'));
            return $bytes;
        },
        static function () use ($cms, $siteId, $actorId, &$reportSaved): void {
            try {
                splitRecordAudit($cms, $siteId, $actorId, 'calculators.changed', 'site', $siteId,
                    [], gmdate('Y-m-d\TH:i:s\Z'));
            } catch (PDOException $error) {
                error_log('Calculator configuration saved but audit event failed: ' . $error->getMessage());
                $reportSaved = false;
            }
        }
    );
    return $reportSaved;
}
