<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-runtime.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-calculators.php';

try {
    $site = splitSiteInstance();
    splitSecurityHeaders();
    $state = splitCalculatorState();
    $id = $_GET['id'] ?? null;
    if (!$state['enabled'] || ($id !== null && (!is_string($id) || strlen($id) > 80))) {
        http_response_code(404);
        exit('Nicht verfügbar.');
    }
    $items = array_values(array_filter($state['definitions'],
        static fn(array $item): bool => $item['status'] === 'published'));
    $selected = null;
    foreach ($items as $item) {
        if ($item['id'] === $id) {
            $selected = $item;
            break;
        }
    }
    if ($id !== null && $selected === null) {
        http_response_code(404);
        exit('Nicht verfügbar.');
    }
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if ($method !== 'GET' && !($method === 'POST' && is_array($selected) && $selected['kind'] === 'calculator')) {
        http_response_code(405);
        header('Allow: ' . (is_array($selected) && $selected['kind'] === 'calculator' ? 'GET, POST' : 'GET'));
        exit;
    }
    $input = [];
    $result = null;
    $error = '';
    if (is_array($selected) && $selected['kind'] === 'calculator') {
        $definition = \HybridCms\Calculator\CalculatorDefinition::fromArray($selected);
        if ($method === 'POST') {
            try {
                $input = $_POST['input'] ?? null;
                if (!is_array($input)) {
                    throw new InvalidArgumentException('Bitte die Eingaben ausfüllen.');
                }
                $result = \HybridCms\Calculator\evaluateCalculator($definition, $input);
            } catch (InvalidArgumentException $exception) {
                http_response_code(422);
                $error = $exception->getMessage();
                if (!is_array($input)) {
                    $input = [];
                }
            }
        }
    }
    splitHtmlStart($site, $selected['title'] ?? 'Rechner und Tabellen');
    if ($selected === null) {
        echo '<h1>Rechner und Tabellen</h1>';
        if ($items === []) {
            echo '<p>Noch keine Rechner oder Tabellen veröffentlicht.</p>';
        }
        echo '<ul>';
        foreach ($items as $item) {
            echo '<li><a href="calculator.php?id=' . rawurlencode($item['id']) . '">'
                . h($item['title']) . '</a></li>';
        }
        echo '</ul>';
    } else {
        echo '<h1>' . h($selected['title']) . '</h1>';
        if ($selected['kind'] === 'table') {
            echo \HybridCms\Calculator\renderTable($selected);
        } else {
            if ($error !== '') {
                echo '<p role="alert">' . h($error) . '</p>';
            }
            echo '<form method="post">' . \HybridCms\Calculator\renderCalculatorForm($definition, $input)
                . '<button>Berechnen</button></form>';
            if ($result !== null) {
                echo '<p role="status">Ergebnis: <output>' . h((string) $result['result']) . ' '
                    . h($result['unit']) . '</output></p>';
            }
            echo \HybridCms\Calculator\renderHints($definition->hints);
        }
        echo '<p><a href="calculator.php">Alle Rechner und Tabellen</a></p>';
    }
    splitHtmlEnd();
} catch (Throwable $error) {
    splitHttpError($error);
}
