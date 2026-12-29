<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/core/app/split-public-delivery.php';
require_once dirname(__DIR__).'/core/app/split-admin-layout.php';

function splitDeliveryStatus(mixed $value): string {
    return $value===true ? '✓ Verfügbar' : ($value===false ? 'Nicht verfügbar' : 'Nicht separat bestätigt');
}
try {
    splitSecurityHeaders(true); header('Referrer-Policy: no-referrer');
    $site=splitSiteInstance(); $user=splitCurrentUser();
    if ($user===null) redirect('login.php');
    if ($user['role_key']!=='admin') {http_response_code(403);exit('Nur Admins dürfen Betriebs- und Release-Einstellungen verwalten.');}
    $method=$_SERVER['REQUEST_METHOD']??'';
    if (!in_array($method,['GET','POST'],true)) {http_response_code(405);header('Allow: GET, POST');exit;}
    $scan=splitDeliveryHostScan(); $report=null; $error='';
    if ($method==='POST') {
        checkCsrf();
        $action=$_POST['action']??null;
        try {
            if ($action==='scan') { $scan=splitDeliveryHostScan(true); }
            elseif ($action==='release-check') {
                $commit=$_POST['expected_commit']??''; $digest=$_POST['expected_manifest_hash']??'';
                if (!is_string($commit)||!is_string($digest)) throw new InvalidArgumentException('Ungültige SHA-Angabe.');
                $report=splitDeliveryReleaseCheck($commit===''?null:$commit,$digest===''?null:$digest);
            } elseif ($action==='save') {
                $mode=$_POST['mode']??null; $ttl=$_POST['ttl']??null; $enable=$_POST['cache']??'0'; $revision=$_POST['revision']??null;
                $options=['0'=>'dynamic','1'=>'hybrid','2'=>'static'];
                if (!is_string($mode)||!isset($options[$mode])||!is_string($ttl)||preg_match('/\A[0-9]{2,3}\z/D',$ttl)!==1
                    ||!in_array($enable,['0','1'],true)||!is_string($revision)) throw new InvalidArgumentException('Ungültige Betriebsart.');
                $settings=splitDeliveryDefaults(); $settings['mode']=$options[$mode];
                $settings['html_cache']=['enabled'=>$enable==='1','ttl_seconds'=>(int)$ttl];
                splitSaveDeliverySettings($settings,$revision,$user['user_id']);
                redirect('admin-performance.php?saved=1');
            } else throw new InvalidArgumentException('Unbekannte Aktion.');
        } catch (InvalidArgumentException $exception) {http_response_code(400);$error=$exception->getMessage();}
    }
    $state=splitDeliveryState(); $settings=$state['settings'];
    $modes=['dynamic'=>'Dynamisch (0)','hybrid'=>'Hybrid / Live-Cache (1)','static'=>'Statisches Leserelease bevorzugt (2)'];
    $modeNumber=array_search($settings['mode'],['dynamic','hybrid','static'],true);
    splitAdminHtmlStart($site,'Betrieb und Leistung',$user);
    splitWebsiteDiagnosisTabs('host');
    echo '<script src="assets/admin-performance.js" defer></script><h1>Betrieb und Leistung</h1><p>Hosting-Scanner, Ausgabe, Vor-Rendering, Live-Cache und Programmprüfung. Die PHP-Redaktion bleibt in allen Betriebsarten erhalten.</p>';
    if (($_GET['saved']??null)==='1') echo '<p role="status">Betriebseinstellungen gespeichert.</p>';
    if ($error!=='') echo '<p role="alert">'.h($error).'</p>';
    if (!$state['valid']) echo '<p role="alert">Die gespeicherte Konfiguration ist ungültig. Dynamischer Betrieb ohne Cache bleibt aktiv; zum Beheben neu speichern.</p>';
    echo '<section><h2>1. Hosting-Scanner</h2><p>Diese Diagnose prüft die tatsächliche PHP-Umgebung. Sie führt keine externen Programme oder Netzwerkabfragen aus und zeigt keine Zugangsdaten.</p>'
        .'<p><strong>'.(!$scan['sqlite_ready']?'SQLite-Laufzeit noch nicht kompatibel: zuerst die PHP-Umgebung beim Hosting korrigieren.':($scan['cache_ready']?'Dieser Host unterstützt den optionalen Live-Cache grundsätzlich. Erst messen, dann aktivieren.':'Für diesen Host bleibt der dynamische Betrieb empfohlen; die technischen Voraussetzungen für den Live-Cache sind nicht vollständig.')).'</strong></p><details data-cms-advanced><summary>Alle technischen Ergebnisse</summary><dl><dt>PHP/Schnittstelle</dt><dd>'.h($scan['php']).' / '.h($scan['sapi']).'</dd>';
    $checks=['php_ready'=>'PHP 8.3 oder höher','sqlite'=>'PDO SQLite',
        'sqlite_version_ready'=>'SQLite-Mindestversion','sqlite_json'=>'SQLite JSON (Publikationsschutz)',
        'sqlite_upsert'=>'SQLite UPSERT (Einrichtung und Redaktion)','sqlite_window'=>'SQLite Fensterfunktionen',
        'sqlite_foreign_keys'=>'SQLite Fremdschlüssel','sqlite_ready'=>'SQLite-Laufzeit vollständig geprüft','databases'=>'Inhalts- und CMS-Datenbank','gd'=>'GD-Bildverarbeitung','webp'=>'WebP-Ausgabe','avif'=>'AVIF-Ausgabe','dom'=>'DOM/HTML','mbstring'=>'UTF-8','zip'=>'ZIP','finfo'=>'Dateitypprüfung','zlib'=>'Kompression','file_functions'=>'Dateisperren und Hashfunktionen','write_ready'=>'Private Cache-/Konfigurationsordner beschreibbar','space_ready'=>'Mindestens 64 MiB freier Platz','atomic_probe'=>'Dateisperre, Schreiben, Hash, atomare Umbenennung','cache_code'=>'Live-Cache-Modul installiert','cache_directory_safe'=>'Geschütztes Cache-Verzeichnis','cache_ready'=>'Live-Cache grundsätzlich möglich','static_export_code'=>'Statisches Exportwerkzeug installiert','cli_php'=>'PHP-Kommandozeile in dieser Umgebung'];
    echo '<dt>SQLite-Version dieser PHP-Laufzeit</dt><dd>'.h($scan['sqlite_version']??'Nicht verfügbar')
        .' (mindestens '.h($scan['sqlite_minimum']).')</dd>';
    foreach($checks as $key=>$label) echo '<dt>'.h($label).'</dt><dd>'.h(splitDeliveryStatus($scan[$key])).'</dd>';
    echo '<dt>Freier Speicher</dt><dd>'.h($scan['disk_free_mib']===null?'Unbekannt':$scan['disk_free_mib'].' MiB').'</dd></dl></details>'
        .(!$scan['sqlite_ready']?'<p role="alert">Diese PHP-Laufzeit erfüllt die Voraussetzungen der SQLite-Datenbank nicht. Die Redaktion und öffentliche Ausgabe sind nicht vollständig funktionsfähig. Bitte beim Hosting eine kompatible PHP-/SQLite-Laufzeit wählen.</p>':'')
        .'<p>Die SQLite-Prüfung gilt nur für die oben angezeigte PHP-Schnittstelle. Web-PHP und PHP-Kommandozeile können verschiedene SQLite-Bibliotheken verwenden. Vor Installationen und Hintergrundaufgaben dieselbe Prüfung mit der tatsächlich gewählten Kommandozeile ausführen: <code>php core/bin/check-host-capabilities.php --sqlite-only</code>.</p>'
        .'<p>'.($scan['compatibility_bypass']?'Diese Installation nutzt eine spezielle Kompatibilitätsdarstellung: die Live-HTML-Cache-Stufe bleibt zur Sicherheit deaktiviert.':'').'</p><p>Python und die PHP-Kommandozeile müssen auf dem Bau-Rechner separat bestätigt werden; statischer Webspace braucht diese Laufzeit nicht.</p>'
        .($scan['cli_candidates']!==[]?'<details data-cms-advanced><summary>Vorhandene ausführbare PHP-Kommandozeilen (nicht getestet)</summary><p>Diese bekannten Pfade sind auf dem Host vorhanden. Sie werden vom Web-Scanner niemals ausgeführt; die Verfügbarkeit allein bestätigt keine kompatible Version.</p><ul>'.implode('',array_map(static fn(string $path):string=>'<li><code>'.h($path).' core/bin/check-host-capabilities.php --sqlite-only</code></li>',$scan['cli_candidates'])).'</ul></details>':'')
        .'<form method="post"><input type="hidden" name="csrf" value="'.h(csrfToken()).'"><input type="hidden" name="action" value="scan"><button>Host erneut scannen und Schreibprobe ausführen</button></form></section>';
    echo '<section><h2>2. Betriebsmodus wählen</h2><p>Aktuell: <strong>'.h($modes[$settings['mode']]).'</strong>. '.($settings['html_cache']['enabled']?'Live-Cache ausdrücklich aktiviert.':'Live-Cache ausgeschaltet.').'</p>'
        .'<form method="post"><input type="hidden" name="csrf" value="'.h(csrfToken()).'"><input type="hidden" name="action" value="save"><input type="hidden" name="revision" value="'.h($state['revision']).'">'
        .'<label for="delivery-mode">Ausgabe-Betriebsmodus</label><input id="delivery-mode" name="mode" type="range" min="0" max="2" step="1" value="'.h((string)$modeNumber).'" list="delivery-modes" aria-valuetext="'.h($modes[$settings['mode']]).'" aria-describedby="delivery-mode-help"><output for="delivery-mode" id="delivery-mode-value" aria-live="polite">'.h($modes[$settings['mode']]).'</output>'
        .'<datalist id="delivery-modes"><option value="0" label="Dynamisch"><option value="1" label="Hybrid"><option value="2" label="Statisch"></datalist>'
        .'<ol id="delivery-mode-help" start="0"><li>Dynamisch: PHP verarbeitet jede Anfrage.</li><li>Hybrid: geeignete öffentliche Leseartikel können zwischengespeichert werden; separate Aktivierung erforderlich.</li><li>Statisch: bevorzugter Exportmodus für ein getrenntes Lese-Release. Kein Abschalten dieser Website.</li></ol>'
        .'<label><input type="checkbox" name="cache" id="delivery-cache" data-host-ready="'.($scan['cache_ready']?'1':'0').'" value="1"'.($settings['html_cache']['enabled']?' checked':'').'> Live-HTML-Cache ausdrücklich nutzen (nur Reglerstellung 1)</label>'
        .'<label>Maximale Cache-Dauer in Sekunden (30–900) <input name="ttl" type="number" min="30" max="900" step="1" required value="'.h((string)$settings['html_cache']['ttl_seconds']).'"></label>'
        .'<p>'.($scan['cache_ready']?'Dieser Host erfüllt die grundlegenden Cache-Voraussetzungen.':($scan['sqlite_ready']?'Live-Cache auf diesem Host derzeit nicht bestätigt; dynamische Ausgabe bleibt verfügbar.':'SQLite-Laufzeit nicht bestätigt; zuerst Hosting-Konfiguration prüfen.')).'</p><p>Vorschau, Anmeldung, private Inhalte, dynamische Funktionen und nicht sicher cachebare Routen bleiben dynamisch. Freigabe und Rechte haben Vorrang vor gespeicherter Ausgabe.</p>'
        .'<button>Betriebsmodus speichern</button></form></section>';
    echo '<details open data-cms-advanced><summary>3. Vor-Rendering und statische Veröffentlichung – technische Schritte</summary><p>Beim Live-Cache darf nur die vorhandene freigegebene, geeignete öffentliche Ausgabe vorgewärmt werden. Das Warm-up läuft bewusst als Betreiber-Kommando statt beliebiger PHP-Shellausführung im Browser. Ein vollständiges statisches Leserelease wird außerhalb der Instanz erzeugt.</p>'
        .'<dl><dt>Cache vorwärmen (wenn installiert/aktiviert)</dt><dd><code>php core/bin/warm-public-html-cache.php --all --limit=100</code></dd>'
        .'<dt>Statisches Leserelease erzeugen</dt><dd><code>python3 tools/export-static.py --output /pfad/neues-release --public-base-url https://lesen.example.org/ --cms-base-url https://redaktion.example.org/</code></dd>'
        .'<dt>Host von der Kommandozeile prüfen</dt><dd><code>php core/bin/check-host-capabilities.php</code></dd></dl>'
        .'<p>Kein Build wird automatisch ins Web übertragen. Der separate Host und die Verfügbarkeit des veröffentlichten Ergebnisses müssen nachweislich geprüft werden.</p><p><a href="admin-theme.php">Themes und aktuelle Gestaltung</a></p></details>';
    echo '<details open data-cms-advanced><summary>4. Release-Prüfung mit SHA-256 – technische Prüfung</summary><p>Prüft die auf diesem Host vorhandenen Dateien gegen das installierte Split-Manifest, inklusive Programmidentität und Pflichtdateien. Ein unabhängig erhaltenes erwartetes Manifest-Hash stärkt die Prüfung. Keine Dateien werden geändert.</p>'
        .'<form method="post"><input type="hidden" name="csrf" value="'.h(csrfToken()).'"><input type="hidden" name="action" value="release-check">'
        .'<label>Erwarteter Core-Commit (optional, 40 Hex-Zeichen) <input name="expected_commit" maxlength="40" pattern="[0-9a-f]{40}"></label>'
        .'<label>Extern bestätigter SHA-256 des Programmmanifests (optional) <input name="expected_manifest_hash" maxlength="64" pattern="[0-9a-f]{64}"></label>'
        .'<button>Installiertes Release vollständig prüfen</button></form>';
    if (is_array($report)) {
        echo '<h3 role="status">'.($report['valid']?'✓ Manifest-Prüfung bestanden':'Release-Prüfung nicht bestanden').'</h3><dl>'
            .'<dt>Core-Commit</dt><dd><code>'.h($report['source_commit']??'Unbekannt').'</code></dd><dt>Manifest SHA-256</dt><dd><code>'.h($report['manifest_sha256']??'Unbekannt').'</code></dd>'
            .'<dt>Geprüfte Dateien</dt><dd>'.h((string)$report['checked']).' / '.h((string)$report['total']).'</dd><dt>Zeitpunkt</dt><dd>'.h($report['checked_at']).'</dd>'
            .'<dt>Extern vorgegebener Manifest-Hash</dt><dd>'.($report['trusted_expected_hash']?'Stimmt überein':'Nicht unabhängig bestätigt').'</dd></dl>';
        if($report['issues']!==[]) {echo '<ul>';foreach(array_slice($report['issues'],0,100) as $issue)echo '<li>'.h($issue).'</li>';echo '</ul>';}
        echo '<p>Die lokale Manifest-Prüfung ersetzt weder die unabhängige CI-Freigabe noch einen tatsächlichen Live-HTTP-Test.</p>';
    }
    if (is_file(ROOT . '/public/admin-background-jobs.php') && !is_link(ROOT . '/public/admin-background-jobs.php')) echo '<p><a href="admin-background-jobs.php">Optionale Hintergrundprüfungen, Warteschlange und Wiederanlauf</a> (keine Pflichtdienste)</p>';
    echo '</details><section><h2>5. Optimierungen und To-do</h2><ul><li>Kalte und warme Auslieferung messen, tatsächliche TTFB und Fehlerquote vergleichen.</li><li>Abfrageanzahl, Indizes und Medienvarianten prüfen.</li><li>Cache-Grenzen, Volumen, Rechtewiderruf und automatischen Neu-Build beobachten.</li><li>Vor jeder Veröffentlichung Release-Hashes, Rücknahme und getrennte Site-Daten prüfen.</li></ul>'
        .'<p>Vollständige <a href="https://github.com/Thomas-Heisig/hybrid-cms/blob/main/docs/roadmap/TODO.md" rel="noopener noreferrer" target="_blank">Core-Roadmap</a>.</p></section>';
    splitHtmlEnd('',true);
} catch(Throwable $error) {error_log('Delivery admin: '.get_class($error));http_response_code(503);exit('Betriebsverwaltung nicht verfügbar.');}
