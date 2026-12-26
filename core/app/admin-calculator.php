<?php
declare(strict_types=1);

namespace HybridCms\AdminCalculator;

require_once __DIR__ . '/calculator.php';

function decodeField(array $post, string $key): array
{
    $raw = \HybridCms\Calculator\text($post[$key] ?? null, $key, 60000, true);
    try { $value = json_decode($raw, true, 32, JSON_THROW_ON_ERROR); }
    catch (\JsonException $error) { throw new \InvalidArgumentException('Ungültiges JSON im Feld „' . $key . '“: ' . $error->getMessage()); }
    if (!is_array($value)) { throw new \InvalidArgumentException('Das Feld „' . $key . '“ muss eine JSON-Liste oder ein Objekt sein.'); }
    return $value;
}

function submitted(array $post): array
{
    $data = [
        'id'=>\HybridCms\Calculator\identifier($post['definition_id'] ?? null),
        'title'=>\HybridCms\Calculator\text($post['title'] ?? null, 'Titel', 180, true),
        'status'=>$post['status'] ?? null, 'kind'=>$post['kind'] ?? null,
    ];
    if ($data['kind'] === 'calculator') {
        $hintText = \HybridCms\Calculator\text($post['hints'] ?? '', 'Hinweise', 20000);
        $data += ['inputs'=>decodeField($post, 'inputs'), 'formula'=>$post['formula'] ?? null,
            'unit'=>$post['unit'] ?? '', 'hints'=>$hintText === '' ? [] : preg_split('/\r\n|\r|\n/', $hintText)];
    } else {
        $data += ['columns'=>decodeField($post, 'columns'), 'rows'=>decodeField($post, 'rows')];
    }
    return \HybridCms\Calculator\normalizeDefinition($data);
}

function handleAction(\StarterStorage $store, string $action, array $post): array
{
    $result = ['post'=>$post, 'error'=>'', 'preview'=>null, 'table'=>null];
    try {
        if (!\HybridCms\Calculator\enabled()) { throw new \InvalidArgumentException('CMS-17 ist nicht aktiviert.'); }
        $revision = filter_var($post['revision'] ?? null, FILTER_VALIDATE_INT);
        if ($revision === false || $revision < 0) { throw new \InvalidArgumentException('Die Speicherrevision fehlt.'); }
        $original = \HybridCms\Calculator\text($post['original_id'] ?? null, 'ursprüngliche Kennung', 80);
        if ($action === 'delete-calculator') {
            \HybridCms\Calculator\saveDefinition($store, $revision, $original, null);
            \redirect('admin.php?bereich=rechner');
        }
        $definition = submitted($post);
        if ($action === 'preview-calculator') {
            if ($definition['kind'] === 'calculator') {
                $result['preview'] = \HybridCms\Calculator\evaluateCalculator(
                    \HybridCms\Calculator\CalculatorDefinition::fromArray($definition), decodeField($post, 'sample'));
            } else { $result['table'] = \HybridCms\Calculator\renderTable($definition); }
        } elseif ($action === 'save-calculator') {
            \HybridCms\Calculator\saveDefinition($store, $revision, $original, $definition);
            \redirect('admin.php?bereich=rechner&definition=' . rawurlencode($definition['id']));
        } else { throw new \InvalidArgumentException('Unbekannte CMS-17-Aktion.'); }
    } catch (\InvalidArgumentException $error) {
        http_response_code($error->getMessage() === \STORAGE_RECORD_REVISION_CONFLICT ? 409 : 422);
        $result['error'] = $error->getMessage();
    }
    return $result;
}

function editor(\StarterStorage $store, array $query, array $result): void
{
    $state = $store->calculatorState();
    $items = \HybridCms\Calculator\definitions($store, false);
    $requested = $query['definition'] ?? '';
    $selected = null;
    foreach ($items as $item) { if ($item['id'] === $requested) { $selected = $item; } }
    if ($requested !== '' && $selected === null && !isset($result['post'])) {
        http_response_code(404);
        \adminAlert('Diese Definition ist nicht vorhanden.');
    }
    $json = static fn(array $value): string => json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $values = $result['post'] ?? [
        'original_id'=>$selected['id'] ?? '', 'definition_id'=>$selected['id'] ?? '',
        'revision'=>$state['revision'], 'title'=>$selected['title'] ?? '',
        'kind'=>$selected['kind'] ?? 'calculator', 'status'=>$selected['status'] ?? 'draft',
        'formula'=>$selected['formula'] ?? '', 'unit'=>$selected['unit'] ?? '',
        'inputs'=>$json($selected['inputs'] ?? []), 'hints'=>implode("\n", $selected['hints'] ?? []),
        'columns'=>$json($selected['columns'] ?? []), 'rows'=>$json($selected['rows'] ?? []), 'sample'=>'{}',
    ];
    $value = static fn(string $key): string => \h(is_scalar($values[$key] ?? null) ? (string)$values[$key] : '');
    \adminPageHeader('Rechner und Tabellen', 'Optionale CMS-17-Definitionen getrennt von klassischen Inhalten pflegen.');
    ?>
<section class="admin-card"><div class="admin-card-body">
<p>Der Kern enthält nur generische Mathematik. Projektspezifische Formeln, insbesondere Steuerformeln, gehören in eine separate Projektkonfiguration oder Erweiterung.</p>
<p><a href="admin.php?bereich=rechner">Neue Definition</a> · <a href="calculator.php" target="_blank" rel="noopener">Öffentliche Ausgabe</a></p>
<ul>
<?php foreach ($items as $item): ?>
<li><a href="admin.php?bereich=rechner&amp;definition=<?= rawurlencode($item['id']) ?>"><?= \h($item['title']) ?></a> — <?= \h($item['kind'] . ' / ' . $item['status']) ?></li>
<?php endforeach; ?>
</ul>
<form method="post">
<input type="hidden" name="csrf" value="<?= \h(\csrfToken()) ?>">
<input type="hidden" name="revision" value="<?= $value('revision') ?>">
<input type="hidden" name="original_id" value="<?= $value('original_id') ?>">
<label for="definition-id">Kennung</label><input id="definition-id" name="definition_id" value="<?= $value('definition_id') ?>" required>
<label for="definition-title">Titel</label><input id="definition-title" name="title" value="<?= $value('title') ?>" required>
<label for="definition-kind">Typ</label><select id="definition-kind" name="kind">
<?php foreach (['calculator'=>'Rechner', 'table'=>'Tabelle'] as $key => $label): ?>
<option value="<?= $key ?>"<?= ($values['kind'] ?? '') === $key ? ' selected' : '' ?>><?= $label ?></option>
<?php endforeach; ?>
</select>
<label for="definition-status">Sichtbarkeit (Speichern gilt sofort)</label><select id="definition-status" name="status">
<?php foreach (['draft'=>'Entwurf', 'published'=>'Veröffentlicht', 'withdrawn'=>'Zurückgezogen'] as $key => $label): ?>
<option value="<?= $key ?>"<?= ($values['status'] ?? '') === $key ? ' selected' : '' ?>><?= $label ?></option>
<?php endforeach; ?>
</select>
<fieldset><legend>Rechner: getrennte Eingaben, Formel und Hinweise</legend>
<p>Eingaben als JSON-Liste mit key, label, unit, type, required, min, max und optional options (value/label). Zahlen verwenden einen Dezimalpunkt.</p>
<label for="definition-inputs">Eingaben und Einheiten (JSON)</label><textarea id="definition-inputs" name="inputs" rows="10"><?= $value('inputs') ?></textarea>
<label for="definition-formula">Mathematische Formel (+ - * / und Klammern)</label><input id="definition-formula" name="formula" value="<?= $value('formula') ?>">
<label for="definition-unit">Ergebniseinheit</label><input id="definition-unit" name="unit" value="<?= $value('unit') ?>">
<label for="definition-hints">Hinweise (ein Hinweis pro Zeile)</label><textarea id="definition-hints" name="hints" rows="4"><?= $value('hints') ?></textarea>
<label for="definition-sample">Beispieldaten für Vorschau (JSON-Objekt)</label><textarea id="definition-sample" name="sample" rows="3"><?= $value('sample') ?></textarea>
</fieldset>
<fieldset><legend>Tabelle: Spalten und Daten</legend>
<p>Spalten als JSON-Liste mit key, label, unit, type (number/text), optional format (0–10 Nachkommastellen). Zeilen als Liste von Objekten mit den Spaltenkennungen.</p>
<label for="definition-columns">Spalten (JSON)</label><textarea id="definition-columns" name="columns" rows="6"><?= $value('columns') ?></textarea>
<label for="definition-rows">Zeilen (JSON)</label><textarea id="definition-rows" name="rows" rows="6"><?= $value('rows') ?></textarea>
</fieldset>
<button name="action" value="preview-calculator">Vorschau mit Beispieldaten</button>
<button name="action" value="save-calculator">Definition speichern</button>
<?php if (($values['original_id'] ?? '') !== ''): ?>
<button name="action" value="delete-calculator" formnovalidate>Definition endgültig löschen</button>
<?php endif; ?>
</form>
<?php if ($result['preview'] ?? null): ?>
<p role="status">Vorschau: <?= \h((string)$result['preview']['result']) ?> <?= \h($result['preview']['unit']) ?></p>
<?= \HybridCms\Calculator\renderHints($result['preview']['hints']) ?>
<?php endif; ?>
<?= $result['table'] ?? '' ?>
</div></section>
<?php
}
