<?php
declare(strict_types=1);

require __DIR__ . '/../app/starter.php';
require_once __DIR__ . '/../app/calculator.php';
starterHeaders();

try {
    if (!\HybridCms\Calculator\enabled()) {
        http_response_code(404);
        starterPage('Nicht verfügbar');
        echo '<h1>Nicht verfügbar</h1><p>Diese Erweiterung ist nicht aktiviert.</p>';
        starterEnd();
        exit;
    }
    $items = \HybridCms\Calculator\definitions(starterStorage(), true);
    $id = $_GET['id'] ?? null;
    $selected = null;
    foreach ($items as $item) { if ($item['id'] === $id) { $selected = $item; } }
    if ($id !== null && $selected === null) {
        http_response_code(404);
        starterPage('Nicht gefunden');
        echo '<h1>Nicht gefunden</h1><p>Diese Definition ist nicht öffentlich verfügbar.</p>';
    } elseif ($selected === null) {
        starterPage('Rechner und Tabellen');
        echo '<h1>Rechner und Tabellen</h1>';
        if ($items === []) { echo '<p class="public-empty">Noch keine Rechner oder Tabellen veröffentlicht.</p>'; }
        echo '<ul>';
        foreach ($items as $item) {
            echo '<li><a href="calculator.php?id=' . rawurlencode($item['id']) . '">' . h($item['title']) . '</a></li>';
        }
        echo '</ul>';
    } else {
        $error = '';
        $result = null;
        $input = [];
        if ($selected['kind'] === 'calculator') {
            $def = \HybridCms\Calculator\CalculatorDefinition::fromArray($selected);
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
                try {
                    if (!is_array($_POST['input'] ?? null)) {
                        throw new InvalidArgumentException('Bitte die Eingabefelder mit gültigen Zahlen ausfüllen.');
                    }
                    $input = $_POST['input'];
                    $result = \HybridCms\Calculator\evaluateCalculator($def, $input);
                } catch (InvalidArgumentException $problem) {
                    http_response_code(422);
                    $error = $problem->getMessage();
                }
            }
        }
        starterPage($selected['title']);
        echo '<h1>' . h($selected['title']) . '</h1>';
        if ($selected['kind'] === 'table') {
            echo \HybridCms\Calculator\renderTable($selected);
        } else {
            if ($error !== '') { echo '<p class="calculator-error" role="alert">' . h($error) . '</p>'; }
            echo '<form class="calculator-form" method="post">' .
                \HybridCms\Calculator\renderCalculatorForm($def, $input) . '<button type="submit">Berechnen</button></form>';
            if ($result !== null) {
                echo '<p class="calculator-result" role="status">Ergebnis: <output>' . h((string)$result['result']) .
                    ' ' . h($result['unit']) . '</output></p>';
            }
            echo \HybridCms\Calculator\renderHints($def->hints);
        }
        echo '<p><a href="calculator.php">Alle Rechner und Tabellen</a></p>';
    }
    starterEnd();
} catch (Throwable $error) {
    starterError($error);
}
