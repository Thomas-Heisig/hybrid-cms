<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-runtime.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-calculators.php';

try {
    splitSecurityHeaders(true);
    $site = splitSiteInstance();
    $user = splitCurrentUser();
    if ($user === null) {
        redirect('login.php');
    }
    if ($user['role_key'] !== 'admin') {
        http_response_code(403);
        exit('Nur Admins dürfen Rechner und Tabellen verwalten.');
    }
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if (!in_array($method, ['GET', 'POST'], true)) {
        http_response_code(405);
        header('Allow: GET, POST');
        exit;
    }
    $state = splitCalculatorState();
    $toolCatalog=splitAuditedCalculatorCatalog();$toolSettings=splitAuditedCalculatorSettings($toolCatalog);
    $revision = splitCalculatorRevision($state);
    $error = '';
    $preview = null;
    $text = '';
    $example = '{}';
    $original = '';
    $prepared = false;
    if ($method === 'POST') {
        checkCsrf();
        try {
            $action = $_POST['action'] ?? null;
            if($action==='audited-tools'){
                $visible=$_POST['visible']??[];$expectedTools=$_POST['tool_revision']??null;
                if(!is_array($visible)||!is_string($expectedTools))throw new InvalidArgumentException('Ungültige Werkzeugauswahl.');
                splitSaveAuditedCalculatorSettings($visible,$expectedTools,$user['user_id']);redirect('admin-calculators.php?tools=saved');
            }
            $expected = $_POST['revision'] ?? null;
            if (!is_string($expected)) {
                throw new InvalidArgumentException('Die Bearbeitungsrevision fehlt.');
            }
            if (preg_match('/\A[a-f0-9]{64}\z/D', $expected) === 1) {
                $revision = $expected;
            }
            if ($action === 'build') {
                $draft = splitCalculatorBuildDraft($_POST['builder'] ?? null, $site['site_id']);
                if (in_array($draft['definition']['id'], array_column($state['definitions'],'id'), true)) throw new InvalidArgumentException('Diese Kennung ist bereits vergeben.');
                $text = json_encode($draft['definition'], JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
                $example = json_encode((object)$draft['example'], JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
                $prepared = true;
            } elseif ($action === 'availability') {
                $enabled = $_POST['enabled'] ?? null;
                if (!in_array($enabled, ['0', '1'], true)
                    || ($enabled === '1' && ($_POST['confirm'] ?? null) !== '1')) {
                    throw new InvalidArgumentException('Bitte die Aktivierung ausdrücklich bestätigen.');
                }
                $state['enabled'] = $enabled === '1';
            } elseif ($action === 'save' || $action === 'preview' || $action === 'delete') {
                $original = $_POST['original_id'] ?? '';
                if (!is_string($original) || strlen($original) > 80) {
                    throw new InvalidArgumentException('Die ursprüngliche Kennung ist ungültig.');
                }
                $items = array_column($state['definitions'], null, 'id');
                if ($original !== '' && !isset($items[$original])) {
                    throw new InvalidArgumentException('Die ursprüngliche Definition wurde nicht gefunden.');
                }
                if ($action === 'delete') {
                    if ($original === '' || ($_POST['confirm'] ?? null) !== '1') {
                        throw new InvalidArgumentException('Bitte das Löschen ausdrücklich bestätigen.');
                    }
                    unset($items[$original]);
                } else {
                    $text = $_POST['definition'] ?? null;
                    $example = $_POST['example'] ?? '{}';
                    if (!is_string($text) || strlen($text) > 60000 || !is_string($example) || strlen($example) > 8192) {
                        throw new InvalidArgumentException('Definition oder Beispieldaten sind ungültig oder zu groß.');
                    }
                    try {
                        $definition = json_decode($text, true, 32, JSON_THROW_ON_ERROR);
                    } catch (JsonException $exception) {
                        throw new InvalidArgumentException('Die Definition enthält ungültiges JSON.', 0, $exception);
                    }
                    $validated = splitValidateCalculatorState([
                        'schema_version' => 1, 'site_id' => $site['site_id'], 'enabled' => false,
                        'definitions' => [$definition],
                    ], $site['site_id'])['definitions'][0];
                    if ($action === 'preview') {
                        if ($validated['kind'] === 'calculator') {
                            try {
                                $inputs = json_decode($example, true, 16, JSON_THROW_ON_ERROR);
                            } catch (JsonException $exception) {
                                throw new InvalidArgumentException('Die Beispieldaten enthalten ungültiges JSON.', 0, $exception);
                            }
                            if (!is_array($inputs) || ($inputs !== [] && array_is_list($inputs))) {
                                throw new InvalidArgumentException('Beispieldaten müssen ein JSON-Objekt sein.');
                            }
                            $preview = \HybridCms\Calculator\evaluateCalculator(
                                \HybridCms\Calculator\CalculatorDefinition::fromArray($validated), $inputs
                            );
                        } else {
                            $preview = ['table' => \HybridCms\Calculator\renderTable($validated)];
                        }
                    } else {
                        if ($validated['status'] === 'published' && ($_POST['confirm'] ?? null) !== '1') {
                            throw new InvalidArgumentException('Bitte die öffentliche Fassung ausdrücklich bestätigen.');
                        }
                        if (isset($items[$validated['id']]) && $validated['id'] !== $original) {
                            throw new InvalidArgumentException('Diese Kennung ist bereits vergeben.');
                        }
                        unset($items[$original]);
                        $items[$validated['id']] = $validated;
                    }
                }
                $state['definitions'] = array_values($items);
            } else {
                throw new InvalidArgumentException('Die Aktion ist ungültig.');
            }
            if (!in_array($action, ['preview','build'], true)) {
                $auditSaved = splitSaveCalculatorState($state, $expected, $user['user_id']);
                redirect('admin-calculators.php?saved=' . ($auditSaved ? '1' : 'audit-fehler'));
            }
        } catch (InvalidArgumentException $exception) {
            http_response_code(400);
            $error = $exception->getMessage();
            $state = splitCalculatorState();
        }
    } elseif (is_string($_GET['id'] ?? null)) {
        foreach ($state['definitions'] as $item) {
            if ($item['id'] === $_GET['id']) {
                $original = $item['id'];
                $text = json_encode($item, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                break;
            }
        }
        if ($original === '') {
            http_response_code(404);
            $error = 'Die Definition wurde nicht gefunden.';
        }
    } elseif (array_key_exists('vorlage', $_GET)) {
        try {
            if (!is_string($_GET['vorlage'])) throw new InvalidArgumentException('Ungültige Rechner-Vorlage.');
            $draft = splitCalculatorPresetDraft($_GET['vorlage'], $state);
            $text = json_encode($draft['definition'], JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
            $example = json_encode((object)$draft['example'], JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
            $prepared = true;
        } catch (InvalidArgumentException $exception) {
            http_response_code(400); $error = $exception->getMessage();
        }
    }
    splitHtmlStart($site, 'Rechner und Tabellen', true);
    $publishedCount = 0;
    $draftCount = 0;
    foreach ($state['definitions'] as $item) {
        if ($item['status'] === 'published') {
            $publishedCount++;
        } elseif ($item['status'] === 'draft') {
            $draftCount++;
        }
    }
    echo '<header class="calculator-page-header"><div><h1>Rechner und Tabellen</h1>'
        . '<p>Standardbausteine nutzen oder individuelle Rechner und Tabellen erstellen. Vor Veröffentlichung mit Beispieldaten prüfen.</p></div>'
        . '<div class="calculator-page-actions"><a class="cms-secondary-action" href="calculator.php">Öffentliche Ansicht</a>'
        . '<a class="cms-secondary-action" href="admin.php">Zur Redaktion</a></div></header>';
    echo '<section class="calculator-stats" aria-label="Rechnerübersicht">'
        . '<article><span>Alle Definitionen</span><strong>' . count($state['definitions']) . '</strong></article>'
        . '<article><span>Veröffentlicht</span><strong>' . $publishedCount . '</strong></article>'
        . '<article><span>Entwürfe</span><strong>' . $draftCount . '</strong></article>'
        . '<article><span>Öffentliche Ausgabe</span><strong>' . ($state['enabled'] ? 'Aktiv' : 'Aus') . '</strong></article>'
        . '</section>';
    if ($error !== '') {
        echo '<div class="calculator-alert calculator-alert--error" role="alert">' . h($error) . '</div>';
    }
    if (($_GET['saved'] ?? null) === '1') {
        echo '<div class="calculator-alert calculator-alert--success" role="status">Die Rechnerkonfiguration wurde gespeichert.</div>';
    } elseif (($_GET['saved'] ?? null) === 'audit-fehler') {
        echo '<div class="calculator-alert calculator-alert--error" role="alert">Die Rechnerkonfiguration wurde gespeichert, '
            . 'aber der Auditabschluss konnte nicht protokolliert werden. Bitte das Server-Log prüfen.</div>';
    }
    if ($prepared) echo '<div class="calculator-alert calculator-alert--success" role="status">Entwurf für den Editor vorbereitet; noch nicht gespeichert oder veröffentlicht.</div>';
    echo '<section><h2>Standard-Vorlagen des CMS</h2><p>Eine Vorlage kopiert sich als neuer privater, anpassbarer Entwurf in den Editor. Bestehende Rechner bleiben unverändert.</p><ul>';
    foreach (splitCalculatorPresets() as $key=>$preset) echo '<li><a href="admin-calculators.php?vorlage='.rawurlencode($key).'#definition">'.h($preset['definition']['title']).'</a></li>';
    echo '</ul></section>';
    $builderInput = is_array($_POST['builder'] ?? null) && ($_POST['action'] ?? null)==='build' ? $_POST['builder'] : [];
    $builderValue = static fn(mixed $value,int $limit=180): string => is_string($value) && mb_check_encoding($value,'UTF-8') ? h(mb_strcut($value,0,$limit,'UTF-8')) : '';
    echo '<section><details'.($builderInput!==[]?' open':'').'><summary>Eigener Rechner – Assistent</summary><p>Definieren Sie Zahlenfelder, eine Formel mit +, −, *, / und Klammern (Minus als Bindestrich eingeben) und auf Wunsch Beispielwerte. Nur angegebene Kennungen sind erlaubt; kein PHP oder JavaScript. Leere Eingabezeilen werden ausgelassen. Komplexere Auswahlfelder und Tabellen bleiben im JSON-Editor verfügbar.</p>'
        .'<form method="post" action="admin-calculators.php#definition"><input type="hidden" name="csrf" value="'.h(csrfToken()).'"><input type="hidden" name="revision" value="'.h($revision).'">'
        .'<label>Kennung <input name="builder[id]" required pattern="[A-Za-z][A-Za-z0-9_]*" maxlength="80" value="'. $builderValue($builderInput['id']??null,80) .'"></label><label>Titel <input name="builder[title]" required maxlength="180" value="'. $builderValue($builderInput['title']??null) .'"></label>'
        .'<label>Formel <input name="builder[formula]" required maxlength="2048" placeholder="laenge*breite" value="'. $builderValue($builderInput['formula']??null,2048) .'"></label><label>Ergebniseinheit <input name="builder[unit]" maxlength="40" value="'. $builderValue($builderInput['unit']??null,40) .'"></label><label>Hinweise (je Zeile ein Hinweis) <textarea name="builder[hints]" rows="3" maxlength="20000">'. $builderValue($builderInput['hints']??null,20000) .'</textarea></label>';
    for ($i=0;$i<8;$i++) {
        $row = $builderInput['inputs'][$i] ?? []; if (!is_array($row)) $row=[];
        if ($i>1) echo '<details'.(array_filter($row,static fn($value):bool=>is_string($value)&&trim($value)!=='')!==[]?' open':'').'><summary>Weitere Eingabe '.($i+1).'</summary>';
        echo '<fieldset><legend>Eingabe '.($i+1).($i===0?'':' (optional)').'</legend>';
        foreach (['key'=>'Kennung','label'=>'Bezeichnung','unit'=>'Einheit','min'=>'Minimum','max'=>'Maximum','sample'=>'Beispielwert'] as $field=>$label) {
            echo '<label>'.h($label).' <input name="builder[inputs]['.$i.']['.$field.']" maxlength="'.($field==='unit'?40:($field==='key'?80:180)).'"'.($i===0&&in_array($field,['key','label'],true)?' required':'').' value="'.$builderValue($row[$field]??null).'"></label>';
        }
        echo '</fieldset>'; if ($i>1) echo '</details>';
    }
    echo '<button name="action" value="build">Im Editor als Entwurf vorbereiten</button></form></details></section>';
    if($toolCatalog!==[]){
        $publicTools=splitPublicAuditedCalculatorTools($toolCatalog,$toolSettings);
        echo '<section><h2>Geprüfte Projekt-Werkzeuge</h2><p>Diese Rechner und Visualisierungen verwenden geprüfte, gepinnte Originalskripte. Die Anzeige im öffentlichen Rechnerverzeichnis kann unabhängig von ihren bestehenden Seitenlinks geändert werden. Programmcode und Berechnungsregeln sind hier nicht editierbar.</p>';
        if(($_GET['tools']??null)==='saved')echo '<p role="status">Werkzeuganzeige gespeichert.</p>';
        echo '<form method="post"><input type="hidden" name="csrf" value="'.h(csrfToken()).'"><input type="hidden" name="action" value="audited-tools"><input type="hidden" name="tool_revision" value="'.h(splitAuditedCalculatorRevision($toolCatalog,$toolSettings)).'"><ul>';
        foreach($toolCatalog as $id=>$tool){echo '<li><label><input type="checkbox" name="visible[]" value="'.h($id).'"'.(!in_array($id,$toolSettings['hidden'],true)?' checked':'').'> '.h($tool['title']).'</label> <a href="'.h($tool['href']).'">Werkzeug öffnen</a><p>'.h($tool['description']).' – '.(isset($publicTools[$id])?'Im öffentlichen Verzeichnis':'Nicht im öffentlichen Verzeichnis').'</p></li>';}
        echo '</ul><button type="submit">Werkzeuganzeige speichern</button></form></section>';
    }
    echo '<section class="calculator-output"><div><h2>Öffentliche Ausgabe</h2>'
        . '<p>' . ($state['enabled']
            ? 'Veröffentlichten Definitionen sind auf der öffentlichen Seite verfügbar.'
            : 'Die öffentliche Ausgabe ist deaktiviert.') . '</p></div>'
        . '<form method="post">'
        . '<input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
        . '<input type="hidden" name="action" value="availability">'
        . '<input type="hidden" name="revision" value="' . h($revision) . '">'
        . '<input type="hidden" name="enabled" value="' . ($state['enabled'] ? '0' : '1') . '">';
    if (!$state['enabled']) {
        echo '<label><input type="checkbox" name="confirm" value="1" required> '
            . 'Ich möchte veröffentlichte Definitionen öffentlich bereitstellen.</label>';
    }
    echo '<button class="calculator-output-button">' . ($state['enabled'] ? 'Ausgabe deaktivieren' : 'Ausgabe aktivieren')
        . '</button></form></section>'
        . '<section class="calculator-definitions"><div class="calculator-section-heading"><div><h2>Definitionen</h2>'
        . '<p>' . count($state['definitions']) . ' gespeicherte Einträge</p></div></div><div class="calculator-grid">';
    foreach ($state['definitions'] as $item) {
        $status = $item['status'] === 'published' ? 'published' : ($item['status'] === 'draft' ? 'draft' : 'withdrawn');
        echo '<article class="calculator-card"><header><span class="calculator-card-icon" aria-hidden="true">'
            . ($item['kind'] === 'calculator' ? 'fx' : '▦') . '</span><div><h3>' . h($item['title']) . '</h3>'
            . '<code>' . h($item['id']) . '</code></div></header>'
            . '<dl><div><dt>Typ</dt><dd>' . h($item['kind'] === 'calculator' ? 'Rechner' : 'Tabelle') . '</dd></div>'
            . '<div><dt>Status</dt><dd><span class="calculator-status calculator-status--' . $status . '">'
            . h($item['status']) . '</span></dd></div></dl>'
            . '<a class="cms-secondary-action" href="admin-calculators.php?id=' . rawurlencode($item['id']) . '">Definition bearbeiten</a></article>';
    }
    if ($state['definitions'] === []) {
        echo '<div class="calculator-empty"><strong>Noch keine Definitionen vorhanden</strong>'
            . '<p>Erstellen Sie rechts eine neue Rechner- oder Tabellendefinition.</p></div>';
    }
    echo '</div></section><section class="calculator-editor"><div class="calculator-section-heading"><div><h2>'
        . ($original === '' ? 'Neue Definition' : 'Definition bearbeiten') . '</h2>'
        . '<p>JSON mit <code>kind</code>, <code>status</code> und den zugehörigen Feldern eingeben.</p></div></div>'
        . '<div class="calculator-editor-grid"><form method="post"><input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
        . '<input type="hidden" name="revision" value="' . h($revision) . '">'
        . '<input type="hidden" name="original_id" value="' . h($original) . '">'
        . '<label for="definition">Definition als JSON</label><textarea id="definition" name="definition" rows="16" maxlength="60000">'
        . h($text) . '</textarea><label for="example">Beispieldaten als JSON-Objekt</label>'
        . '<textarea id="example" name="example" rows="4" maxlength="8192">' . h($example) . '</textarea>'
        . '<label><input type="checkbox" name="confirm" value="1"> Öffentliche Änderung oder Löschung bestätigen</label>'
        . '<button name="action" value="preview">Nur Vorschau</button> '
        . '<button name="action" value="save">Definition speichern</button>';
    if ($original !== '') {
        echo ' <button name="action" value="delete">Definition löschen</button>';
    }
    echo '</form></div></section>';
    if (is_array($preview)) {
        echo '<section><h2>Ungespeicherte Vorschau</h2>';
        if (isset($preview['table'])) {
            echo $preview['table'];
        } else {
            echo '<p>Ergebnis: <output>' . h((string) $preview['result']) . ' ' . h($preview['unit']) . '</output></p>'
                . \HybridCms\Calculator\renderHints($preview['hints']);
        }
        echo '</section>';
    }
    splitHtmlEnd('', true);
} catch (Throwable $error) {
    splitHttpError($error);
}
