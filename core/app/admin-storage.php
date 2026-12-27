<?php
declare(strict_types=1);

function renderStorageSwitchGuide(string $active, array $query): void
{
    $targets = ['sqlite' => 'SQLite', 'json' => 'JSON', 'mysql' => 'MySQL / MariaDB'];
    $target = $query['switch_target'] ?? null;
    $submitted = $target !== null;
    $valid = is_string($target) && isset($targets[$target]) && $target !== $active;
    $confirmed = ($query['switch_backup'] ?? null) === '1'
        && ($query['switch_empty'] ?? null) === '1'
        && ($query['switch_offline'] ?? null) === '1';
    echo '<section class="admin-card" aria-labelledby="storage-switch-title"><header class="admin-card-header">';
    echo '<h2 id="storage-switch-title">Speicherwechsel vorbereiten</h2></header><div class="admin-card-body">';
    echo '<p>Der Wechsel erfolgt ausschließlich offline per Kommandozeile, nicht über diese Seite. ';
    echo 'Vorher eine Sicherung erstellen und Webzugriffe sowie Hintergrundprozesse stoppen.</p>';
    echo '<form method="get" action="admin.php" class="admin-form"><input type="hidden" name="bereich" value="sicherung">';
    echo '<label class="admin-field"><span>Zielspeicher</span><select name="switch_target" required>';
    echo '<option value="">Bitte auswählen</option>';
    foreach ($targets as $value => $label) {
        if ($value === $active) { continue; }
        echo '<option value="' . h($value) . '"' . ($target === $value ? ' selected' : '') . '>' . h($label) . '</option>';
    }
    echo '</select></label><div class="admin-checkbox-list">';
    foreach ([
        'switch_backup' => 'Ich habe eine vollständige Sicherung erstellt.',
        'switch_empty' => 'Der Zielspeicher ist neu und leer.',
        'switch_offline' => 'Ich stoppe Webzugriffe und Hintergrundprozesse vor dem Wechsel.',
    ] as $name => $label) {
        echo '<label class="admin-checkbox"><input type="checkbox" name="' . $name . '" value="1" required'
            . (($query[$name] ?? null) === '1' ? ' checked' : '') . '> ' . h($label) . '</label>';
    }
    echo '</div><div class="admin-form-actions"><button class="admin-button">Offline-Befehl anzeigen</button></div></form>';
    if ($submitted) {
        if (!$valid || !$confirmed) {
            echo '<div class="admin-alert admin-alert--info" role="status"><span>Bitte ein anderes gültiges Ziel und alle Bestätigungen wählen.</span></div>';
        } else {
            $command = 'php bin/switch-storage.php ' . $target
                . ' --confirm-switch --confirm-empty-target --confirm-quiescent-source';
            echo '<p>Nach dem Stoppen der Zugriffe im Installationsverzeichnis ausführen:</p><pre><code>' . h($command) . '</code></pre>';
            echo '<p>Erst nach erfolgreichem Abschluss die Website wieder freigeben. Ein fehlgeschlagenes Ziel wird nicht automatisch gelöscht.</p>';
        }
    }
    echo '</div></section>';
}
