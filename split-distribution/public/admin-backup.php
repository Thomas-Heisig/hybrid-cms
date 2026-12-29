<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-runtime.php';

try {
    splitSecurityHeaders(true);
    $site = splitSiteInstance();
    $user = splitCurrentUser();
    if ($user === null) {
        redirect('login.php');
    }
    if ($user['role_key'] !== 'admin') {
        http_response_code(403);
        exit('Nur Admins dürfen die Sicherungsanleitung einsehen.');
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        http_response_code(405);
        header('Allow: GET');
        exit;
    }
    splitHtmlStart($site, 'Sicherung und Wiederherstellung', true);
    splitWebsiteDiagnosisTabs('backup');
    echo '<h1>Sicherung und Wiederherstellung</h1>'
        . '<p>Diese Seite führt durch die vollständige externe Sicherung und Wiederherstellung. Aus Sicherheitsgründen werden die Offline-Werkzeuge nicht über einen Webrequest ausgeführt.</p>'
        . '<p>Der Browser überträgt und prüft das ZIP nur in der Quarantäne. Die Aktivierung erfolgt ausschließlich offline.</p>'
        . '<section class="cms-dashboard-card" data-split-backup-upload data-csrf="' . h(csrfToken()) . '">'
        . '<h2>Lokale Gesamtsicherung hochladen</h2><p>Split-ZIP bis 8 GiB. Upload in 1-MiB-Abschnitten; bei Unterbrechung dieselbe Datei erneut auswählen. '
        . 'Nur verschlüsselt geschützte private Ablage verwenden. Eine Quarantäneprüfung aktiviert nichts.</p>'
        . '<label>Sicherungs-ZIP <input type="file" accept=".zip,application/zip"></label> '
        . '<button type="button" data-start>Übertragen / fortsetzen</button> <button type="button" data-cancel>Unvollständigen Upload verwerfen</button>'
        . '<p><progress max="100" value="0" aria-label="Uploadfortschritt"></progress></p><p role="status" aria-live="polite">Uploadstatus wird geladen.</p>'
        . '<p>Versiegeltes ZIP liegt unter <code>private/backups/reception/received.zip</code>. Mit <code>php core/bin/unpack-instance-backup.php</code> offline in ein neues privates Verzeichnis entpacken.</p></section>'
        . '<script src="assets/split-backup-upload.js" defer></script>'
        . '<p class="admin-process-steps">Schreibprozesse stoppen · extern sichern · Kopie prüfen · Wiederherstellung separat testen</p>'
        . '<details class="admin-compact-create" open><summary>Manuelle Gesamtsicherung</summary><div class="admin-compact-body"><ol>'
        . '<li>Webserver und sämtliche anderen Schreibprozesse dieser Instanz stoppen.</li>'
        . '<li>Den gesamten Instanzordner einschließlich Core, Inhaltsdaten, privaten Konfigurationen, '
        . 'Laufzeitdaten und Release-Manifest auf ein externes, verschlüsseltes Ziel kopieren. '
        . 'SQLite-Dateien und gegebenenfalls vorhandene WAL- und SHM-Dateien gehören zusammen.</li>'
        . '<li>Die Kopie auf Vollständigkeit prüfen und das externe Sicherungsziel schützen. '
        . 'Keine Sicherung innerhalb der Instanz oder im Webroot ablegen.</li>'
        . '<li>Die Schreibprozesse erst nach Abschluss des Kopierens wieder starten.</li></ol>'
        . '<p>Das Werkzeug <code>php core/bin/create-instance-backup.php &lt;Instanz-Root&gt; '
        . '&lt;neues-Sicherungsverzeichnis&gt; --confirm-stopped --confirm-encrypted-storage '
        . '--confirm-private-target</code> kopiert in ein neues Ziel und führt anschließend den Vergleich aus. '
        . 'Es stoppt keine Prozesse und prüft keine Verschlüsselung '
        . 'oder Zugriffsrechte. Ein unvollständiges Ziel bei Fehlern bleibt zur gesonderten Prüfung erhalten.</p>'
        . '<p>Ein lesendes CLI-Werkzeug kann die Kopie bei gestoppten Schreibprozessen mit der Instanz '
        . 'vergleichen: <code>php core/bin/verify-instance-backup.php &lt;Instanz-Root&gt; '
        . '&lt;Sicherungskopie&gt; --confirm-stopped --confirm-encrypted-storage</code>. '
        . 'Es prüft weder Verschlüsselung noch Wiederherstellbarkeit; die Bestätigungen und '
        . 'die Wiederherstellungsprüfung bleiben Aufgabe des Betreibers.</p></div></details>'
        . '<details class="admin-compact-create"><summary>Wiederherstellung prüfen</summary><div class="admin-compact-body"><ol>'
        . '<li>Die Sicherung zunächst in ein separates privates Verzeichnis außerhalb des Webroots kopieren.</li>'
        . '<li>Konfiguration, Datenbanken, Mediendateien und Anwendung in dieser isolierten Kopie prüfen.</li>'
        . '<li>Die laufende Instanz nicht ungeprüft überschreiben; einen Austausch nur nach erfolgreicher Prüfung '
        . 'und bei gestoppten Schreibprozessen durchführen.</li></ol>'
        . '<p>Für die isolierte Offline-Testkopie gibt es die Teilprüfung '
        . '<code>php core/bin/check-restored-instance.php &lt;laufende-Instanz&gt; &lt;isolierte-Testkopie&gt; '
        . '--confirm-isolated-copy --confirm-offline</code>. Sie prüft ausgewählte SQLite-Datenbanken und '
        . 'die Instanzkonfiguration. Für Website-Bausteine zählt sie vorhandene, gelöschte und fehlende Inhaltsziele '
        . 'sowie vorhandene und fehlende Kartenmedien. Vorhandensein bedeutet nicht Veröffentlichung oder Rechtefreigabe. '
        . 'Plugin- und Rechnerzustände werden geprüft und gezählt, Plugin-Manifeste dabei aber nicht verglichen. '
        . 'Offene Verweise und ungeprüfte aktive Plugin-Manifeste erscheinen als Warnungen. '
        . 'Sie ersetzt keinen Anwendungstest und keine Prüfung der Mediendateien oder Rechte. '
        . 'Nicht auf der laufenden Instanz oder dem einzigen Backup ausführen.</p>'
        . '<p><strong>Vorbereitung:</strong> <code>php core/bin/restore-instance-backup.php prepare &lt;Instanz&gt; &lt;Sicherung&gt; '
        . '&lt;neue-Testkopie&gt; --confirm-stopped --confirm-encrypted-storage --confirm-private-target</code>. '
        . 'Die Kopie wird dateiweise gegen das Original geprüft; SQLite und Konfigurationsbezug werden separat geprüft, '
        . 'ohne die laufende Instanz anzutasten.</p>'
        . '<p><strong>Bestehende Instanz wiederherstellen (nur nach Anwendungstest):</strong> '
        . '<code>php core/bin/restore-instance-backup.php activate &lt;Instanz&gt; &lt;Sicherung&gt; &lt;neuer-Rollbackpfad&gt; '
        . '--confirm-stopped --confirm-encrypted-storage --confirm-private-target --confirm-application-tested --confirm-full-state</code>. '
        . 'Die Sicherung muss zur selben Website gehören. Der Rollbackpfad liegt neben der Instanz. '
        . 'Die Originalinstanz bleibt vollständig erhalten; es werden keine einzelnen Dateien im laufenden Ordner überschrieben. '
        . 'Offene Prüfwarnungen verhindern die Aktivierung, außer sie wurden nach dem Anwendungstest mit --confirm-reviewed-warnings gesondert bestätigt. Diese Gesamtsicherung stellt auch private Konfiguration, '
        . 'Benutzerzugänge und lokale Statistik wieder her: keine Inhalte aus einer anderen Zielumgebung einspielen. '
        . 'Nach dem Wechsel die Anwendung erneut testen; den Rollbackpfad verschlüsselt schützen.</p></div></details>'
        . '<details class="admin-compact-create"><summary>Zeitgesteuerte Windows-Sicherungen</summary><div class="admin-compact-body">'
        . '<p>Für optionale zeitgesteuerte Windows-Sicherungen steht '
        . '<code>tools/scheduled-instance-backup.ps1</code> bereit. Sie erfordern einen vom Betreiber '
        . 'eingerichteten und getesteten Wartungs-Hook, der alle Schreibprozesse anhält und den '
        . 'Offline-Zustand absichert. Ohne diesen Hook ist kein sicherer Zeitplan möglich; Einzelheiten '
        . 'stehen in der Betriebsanleitung. Ein Austausch geschieht ausschließlich mit bestätigtem Offline-Werkzeug.</p></div></details>';
    splitHtmlEnd('', true);
} catch (Throwable $error) {
    splitHttpError($error);
}
