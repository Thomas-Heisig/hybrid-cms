<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/core/app/split-calculators.php';

function checkCalculator(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$definition = [
    'kind' => 'calculator', 'status' => 'published', 'id' => 'trip', 'title' => 'Ausflug',
    'inputs' => [
        ['key' => 'distance', 'label' => 'Distanz', 'type' => 'number', 'required' => true, 'min' => 0],
        ['key' => 'speed', 'label' => 'Tempo', 'type' => 'number', 'required' => true, 'min' => 0.1],
    ],
    'formula' => 'distance/speed*60', 'hints' => [], 'unit' => 'min',
];
$state = ['schema_version' => 1, 'site_id' => 'test', 'enabled' => true, 'definitions' => []];
checkCalculator(splitPublicCalculatorDefinitions(splitValidateCalculatorState($state, 'test')) === [], 'Leerer aktivierter Rechnerbestand muss verborgen bleiben.');
$state['definitions'] = [
    array_replace($definition, ['id' => 'unpublished', 'status' => 'draft']),
    [
        'kind' => 'table', 'status' => 'published', 'id' => 'empty_table', 'title' => 'Tabelle',
        'columns' => [['key' => 'value', 'label' => 'Wert', 'type' => 'number']],
        'rows' => [],
    ],
];
checkCalculator(splitPublicCalculatorDefinitions(splitValidateCalculatorState($state, 'test')) === [], 'Entwurf und leere Tabelle dürfen nicht öffentlich sein.');
$state['definitions'][] = $definition;
$normalized = splitValidateCalculatorState($state, 'test');
$items = splitPublicCalculatorDefinitions($normalized);
checkCalculator(count($items) === 1 && $items[0]['id'] === 'trip', 'Nur veröffentlichte nutzbare Definition ausgeben.');
$result = \HybridCms\Calculator\evaluateCalculator(\HybridCms\Calculator\CalculatorDefinition::fromArray($items[0]), ['distance' => '8', 'speed' => '4']);
checkCalculator($result['result'] === 120.0, 'Berechnung funktioniert nicht.');
$normalized['enabled'] = false;
checkCalculator(splitPublicCalculatorDefinitions($normalized) === [], 'Deaktivierung muss alle öffentlichen Definitionen verbergen.');

$path = dirname(__DIR__) . '/content-data/site-config/calculators.json';
if (is_file($path)) {
    $projectState = json_decode(file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
    $projectItems = array_column(splitPublicCalculatorDefinitions(splitValidateCalculatorState($projectState, $projectState['site_id'])), null, 'id');
    $cases = [
        ['zeitspanne', ['von' => '860', 'bis' => '1960'], 1100.0],
        ['ausflugszeit', ['distanz' => '8', 'tempo' => '4', 'pause' => '15'], 135.0],
        ['kartenentfernung', ['laenge' => '3', 'massstab' => '25000'], 0.75],
        ['flaechenumrechnung', ['flaeche' => '20000'], 2.0],
    ];
    foreach ($cases as [$id, $values, $expected]) {
        if (isset($projectItems[$id])) {
            $result = \HybridCms\Calculator\evaluateCalculator(\HybridCms\Calculator\CalculatorDefinition::fromArray($projectItems[$id]), $values);
            checkCalculator(abs($result['result'] - $expected) < 0.000001, 'Fehlerhafte Beispielberechnung: ' . $id);
        }
    }
}
echo "Rechner: Verfügbarkeit und echte Berechnungen erfolgreich.\n";
