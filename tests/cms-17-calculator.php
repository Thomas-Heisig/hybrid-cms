<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/calculator.php';

use HybridCms\Calculator\CalculatorDefinition;
use function HybridCms\Calculator\evaluateCalculator;
use function HybridCms\Calculator\normalizeDefinition;
use function HybridCms\Calculator\renderTable;
use function HybridCms\Calculator\saveDefinition;
use function HybridCms\Calculator\definitions;

function checkCalculator(bool $ok, string $message): void
{
    if (!$ok) { throw new LogicException($message); }
}

function calculatorFails(callable $action, string $message): void
{
    try { $action(); } catch (InvalidArgumentException $error) {
        checkCalculator(str_contains($error->getMessage(), $message), 'Unerwartete Fehlermeldung: ' . $error->getMessage());
        return;
    }
    throw new LogicException('Fehlende Validierung: ' . $message);
}

$configuration = [
    'kind'=>'calculator', 'status'=>'published', 'id'=>'area', 'title'=>'Fläche',
    'inputs'=>[
        ['key'=>'width', 'label'=>'Breite', 'unit'=>'m', 'type'=>'number', 'required'=>true, 'min'=>0, 'max'=>100],
        ['key'=>'height', 'label'=>'Höhe', 'unit'=>'m', 'type'=>'number', 'required'=>true, 'min'=>0, 'max'=>100],
    ],
    'formula'=>'width * height', 'unit'=>'m²', 'hints'=>['Nur ein geometrisches Beispiel.'],
];
$def = CalculatorDefinition::fromArray($configuration);
checkCalculator(evaluateCalculator($def, ['width'=>'2.5', 'height'=>4]) === [
    'result'=>10.0, 'unit'=>'m²', 'hints'=>['Nur ein geometrisches Beispiel.'],
], 'Beispieldatensatz oder Rückgabeform falsch.');
calculatorFails(fn() => evaluateCalculator($def, ['height'=>4]), 'Breite');
foreach (['', 'Text', '2,5', [], true, 'NaN', 'INF', '1e999'] as $bad) {
    calculatorFails(fn() => evaluateCalculator($def, ['width'=>$bad, 'height'=>4]), 'Breite');
}
foreach ([-1, 101] as $bad) {
    calculatorFails(fn() => evaluateCalculator($def, ['width'=>$bad, 'height'=>4]), 'Grenzen');
}
checkCalculator(evaluateCalculator($def, ['width'=>0, 'height'=>100])['result'] === 0.0, 'Inklusive Grenzen falsch.');
calculatorFails(fn() => evaluateCalculator($def, ['width'=>1, 'height'=>2, 'secret'=>3]), 'nicht definierte');
$expression = CalculatorDefinition::fromArray(array_replace($configuration, ['formula'=>'-(width + 2) * height / 2 + 1']));
checkCalculator(evaluateCalculator($expression, ['width'=>2, 'height'=>3])['result'] === -5.0, 'Präzedenz, Klammern oder unäres Minus falsch.');
$division = CalculatorDefinition::fromArray(array_replace($configuration, ['formula'=>'width / height']));
calculatorFails(fn() => evaluateCalculator($division, ['width'=>2, 'height'=>0]), 'Division durch null');
$optional = $configuration;
$optional['inputs'][0]['required'] = false;
calculatorFails(fn() => evaluateCalculator(CalculatorDefinition::fromArray($optional), ['height'=>2]), 'benötigt');
$select = $configuration;
$select['inputs'][0]['type'] = 'select';
$select['inputs'][0]['options'] = [['value'=>2, 'label'=>'Zwei'], ['value'=>3, 'label'=>'Drei']];
checkCalculator(evaluateCalculator(CalculatorDefinition::fromArray($select), ['width'=>'2', 'height'=>4])['result'] === 8.0, 'Select falsch.');
calculatorFails(fn() => evaluateCalculator(CalculatorDefinition::fromArray($select), ['width'=>4, 'height'=>4]), 'Option');
foreach (['getenv("PATH")', 'file_get_contents("x")', '$width', 'width; exit', 'unknown + 1', '2 ** 3', '1 +', '(1 + 2', '1 2'] as $bad) {
    try { CalculatorDefinition::fromArray(array_replace($configuration, ['formula'=>$bad])); }
    catch (InvalidArgumentException) { continue; }
    throw new LogicException('Unzulässige Formel akzeptiert: ' . $bad);
}
calculatorFails(fn() => CalculatorDefinition::fromArray(array_replace($configuration, [
    'formula'=>str_repeat('(', 40) . '1' . str_repeat(')', 40),
])), 'verschachtelt');
$table = [
    'kind'=>'table', 'status'=>'published', 'id'=>'measurements', 'title'=>'Messwerte',
    'columns'=>[
        ['key'=>'name', 'label'=>'Name', 'unit'=>'', 'type'=>'text'],
        ['key'=>'length', 'label'=>'Länge', 'unit'=>'m', 'type'=>'number', 'format'=>2],
    ],
    'rows'=>[['name'=>'<script>kein HTML</script>', 'length'=>2.5]],
];
$html = renderTable($table);
checkCalculator(str_contains($html, 'Länge (m)') && str_contains($html, '2,50') &&
    str_contains($html, '&lt;script&gt;') && !str_contains($html, '<script>') && str_contains($html, 'scope="col"'), 'Tabelle falsch.');
checkCalculator(str_contains(renderTable(array_replace($table, ['rows'=>[]])), 'keine Daten'), 'Leere Tabelle ohne Hinweis.');
calculatorFails(fn() => renderTable(array_replace($table, ['rows'=>[['name'=>'Test', 'length'=>'Text']]])), 'Länge');
calculatorFails(fn() => renderTable(array_replace($table, ['columns'=>[]])), 'Tabellenspalte');

if (($argv[1] ?? '') === 'storage') {
    if (getenv('HYBRID_CMS_CALCULATOR_FIXTURE') !== '1') { throw new LogicException('Nur isolierte Testinstallationen.'); }
    $store = starterStorage();
    $before = $store->exportSnapshot();
    $store->migrateCalculators();
    $store->migrateCalculators();
    saveDefinition($store, 0, '', $configuration);
    saveDefinition($store, 1, '', $table);
    saveDefinition($store, 2, '', array_replace($configuration, ['id'=>'private', 'title'=>'PRIVATE_CALCULATOR', 'status'=>'draft']));
    saveDefinition($store, 3, '', array_replace($configuration, ['id'=>'withdrawn', 'title'=>'WITHDRAWN_CALCULATOR', 'status'=>'withdrawn']));
    checkCalculator(count(definitions($store, true)) === 2 && count(definitions($store, false)) === 4, 'Sichtbarkeitsfilter falsch.');
    calculatorFails(fn() => saveDefinition($store, 0, 'area', null), STORAGE_RECORD_REVISION_CONFLICT);
    calculatorFails(fn() => saveDefinition($store, 4, '', $configuration), 'vergeben');
    saveDefinition($store, 4, '', array_replace($configuration, ['id'=>'temporary']));
    saveDefinition($store, 5, 'temporary', null);
    checkCalculator($store->calculatorState()['revision'] === 6 && count(definitions($store, false)) === 4, 'Löschen oder Revision falsch.');
    $after = $store->exportSnapshot();
    unset($before['calculator_state']);
    unset($after['calculator_state']);
    checkCalculator($after === $before, 'CMS-01 bis CMS-08-Speicher durch CMS-17 verändert.');
}
echo "CMS-17: Berechnung, Validierung, Formelgrenzen und Tabellen geprüft.\n";
