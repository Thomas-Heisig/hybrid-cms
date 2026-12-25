<?php
declare(strict_types=1);

require_once __DIR__.'/git-sync-jobs.php';

function renderGitSyncAdmin(): void
{
    try{$status=\HybridCms\GitSync\adminStatus();}
    catch(Throwable){$status=null;error_log('Git sync status unavailable.');}
    ?>
<section class="admin-card admin-mt-1" id="git-sync" aria-labelledby="git-sync-title">
<header class="admin-card-header"><h2 id="git-sync-title">Git-Abgleich der Redaktion</h2></header>
<div class="admin-card-body">
<p>Online-Redaktion als geprüftes, privates natives Datenpaket bereitstellen. Keine Kopie der laufenden Datenbank, keine Zugangsdaten, keine privaten Eingänge. Keine automatische Übernahme nach Git oder auf die Website.</p>
<p class="admin-field-help">Große Sicherungen werden nicht im Browser berechnet. Die Schaltflächen speichern einen Auftrag. Nach einmaliger Einrichtung startet der Betreiber auf dem Host regelmäßig den CLI-Auftrag <code>php bin/git-sync.php work</code>. Solange dieser Dienst nicht läuft, wartet der Auftrag. Rückkehr zu dieser Ansicht zeigt den zuletzt tatsächlich geprüften Stand.</p>
<?php if($status===null): ?>
<p role="alert">Der private Abgleichsstatus konnte nicht sicher gelesen werden. Bitte die CLI-Konfiguration und den privaten Speicher prüfen.</p>
<?php else:
    $baseline=$status['baseline'];$job=$status['job'];$current=$status['current'];
    $busy=in_array($job['status']??null,['pending','running'],true);
    $limit=count($status['generations'])>=\HybridCms\GitSync\MAX_GENERATIONS;
    $newest='';
    foreach($status['generations'] as $entry){if(($entry['created_at']??'')>$newest)$newest=$entry['created_at'];}
?>
<?php if($job!==null): ?>
<div class="admin-alert admin-alert--info" role="status">
<strong>Letzter Auftrag: <?= h(match($job['operation']){'baseline'=>'Baseline bestätigen','export'=>'Export','plan'=>'Vergleichsplan',default=>'Aufbewahrung'}) ?></strong>
<p><?= h(match($job['status']){'pending'=>'Wartet auf den CLI-Dienst.','running'=>'Wird im CLI-Dienst bearbeitet.','ready'=>'Geprüft abgeschlossen.','failed'=>'Nicht abgeschlossen. Datenstand, Baseline, freien Speicher und Freigabeumfang prüfen; bei unterbrochenem Dienst erneut CLI starten.'}) ?></p>
<p class="admin-field-help"><?= h($job['finished_at']??$job['requested_at']) ?></p>
<?php if($job['status']==='ready'&&$job['operation']==='plan'): ?>
<p><strong><?= h(match($job['result']['status']??''){'identical'=>'Angegebene Datenstände identisch.','online_changed_review'=>'Nur Online geändert: private Übernahme zur Prüfung möglich.','git_changed_only'=>'Nur Git geändert: nichts überschreiben.','conflict'=>'Beide geändert: Konflikt, manuelle Zusammenführung erforderlich.',default=>'Kein Ergebnis bestätigt.'}) ?></strong></p>
<p class="admin-field-help">Online-Archiv vollständig geprüft. Der hier eingegebene Git-Stand ist eine Betreiberangabe; unabhängige Git-Objektprüfung erfolgt mit dem privaten FTPS-Vergleich. Kein automatischer Import.</p>
<?php endif; ?>
</div>
<?php endif; ?>
<?php if($baseline!==null): ?>
<p><strong>Bestätigte gemeinsame Datenbasis:</strong> <code><?= h($baseline['commit']) ?></code></p>
<p class="admin-field-help">Geprüft am <?= h($baseline['verified_at']) ?> · Fingerprint <code><?= h($baseline['fingerprint']) ?></code></p>
<?php else: ?>
<p role="status">Noch keine gemeinsame Datenbasis bestätigt. Zuerst muss der tatsächlich installierte Datenstand mit einem privaten Git-Datenpaket übereinstimmen.</p>
<?php endif; ?>
<?php if($current!==null): ?>
<p><strong>Letzter vollständig exportierter nativer Stand:</strong> <?= h($current['created_at']) ?> · <?= (int)$current['media_count'] ?> Mediendateien · <?= number_format($current['archive_size']/1048576,1,',','.') ?> MiB.</p>
<p class="admin-field-help">Fingerprint <code><?= h($current['fingerprint']) ?></code>. Deklarierter installierter Programm-Commit <code><?= h($current['declared_program_commit']) ?></code>; tatsächliche Core-Dateien müssen separat geprüft werden. Der aktuelle Online-Datenstand kann seit dem Export verändert worden sein.</p>
<?php endif; ?>
<?php if($limit): ?><p role="alert">Vier Exportgenerationen sind vorhanden. Es wird nichts automatisch gelöscht; zuerst eine ältere bereits extern übernommene Generation bestätigen und zur Bereinigung anfordern.</p><?php endif; ?>
<details <?= $baseline===null?'open':''?>>
<summary><?= $baseline===null?'1. Gemeinsame Datenbasis bestätigen':'Gemeinsame Datenbasis erneut bestätigen' ?></summary>
<form method="post" class="admin-form">
<?php starter_action('git-sync-baseline'); ?>
<label>Git-Baseline-Commit (40 Hex-Zeichen)<input name="baseline_commit" required pattern="[a-f0-9]{40}" maxlength="40" value="<?= h($baseline['commit']??'') ?>"></label>
<label>Geprüfter nativer Fingerprint (64 Hex-Zeichen)<input name="baseline_fingerprint" required pattern="[a-f0-9]{64}" maxlength="64" value="<?= h($baseline['fingerprint']??'') ?>"></label>
<label>Installierter Programm-Commit (40 Hex-Zeichen)<input name="program_commit" required pattern="[a-f0-9]{40}" maxlength="40" value="<?= h($baseline['program_commit']??'') ?>"></label>
<p class="admin-field-help">Fingerprint aus dem tatsächlichen privaten Git-Datenpaket mittels <code>php bin/git-sync.php fingerprint-native</code>. Die Baseline wird nur gespeichert, wenn die CLI den kompletten aktuellen Online-Snapshot einschließlich Medienbytes als identisch verifiziert.</p>
<label class="admin-checkbox"><input type="checkbox" name="confirmed" value="1" required> Ich habe den Git-Commit und Fingerprint des privaten Pakets geprüft.</label>
<button class="admin-button" <?= ($busy||$limit)?'disabled':''?>>Baseline-Prüfung anfordern</button>
</form>
</details>
<?php if($baseline!==null): ?>
<form method="post" class="admin-form">
<?php starter_action('git-sync-export'); ?>
<label>Installierter Programm-Commit<input name="program_commit" required pattern="[a-f0-9]{40}" maxlength="40" value="<?= h($current['declared_program_commit']??$baseline['program_commit']) ?>"></label>
<label class="admin-checkbox"><input type="checkbox" name="confirmed" value="1" required> Privates vollständiges Datenpaket für Git-Vergleich bereitstellen.</label>
<button class="admin-button admin-button--primary" <?= ($busy||$limit)?'disabled':''?>>Online-Datenexport anfordern</button>
</form>
<?php if($current!==null): ?>
<details>
<summary>Vergleich mit angegebenem Git-Datenstand</summary>
<form method="post" class="admin-form">
<?php starter_action('git-sync-plan'); ?>
<label>Aktueller Git-Commit<input name="git_commit" required pattern="[a-f0-9]{40}" maxlength="40"></label>
<label>Aktueller Git-Fingerprint<input name="git_fingerprint" required pattern="[a-f0-9]{64}" maxlength="64"></label>
<label class="admin-checkbox"><input type="checkbox" name="confirmed" value="1" required> Git-Werte wurden aus dem privaten Paket ermittelt. Nur einen Vergleichsplan erstellen.</label>
<button class="admin-button" <?= $busy?'disabled':''?>>Abgleichsplan anfordern</button>
</form>
</details>
<?php endif; endif; ?>
<?php if($status['generations']!==[]): ?>
<details><summary>Aufbewahrung (<?= count($status['generations']) ?>/<?= \HybridCms\GitSync\MAX_GENERATIONS ?> Generationen)</summary>
<p>Aktuelle, neueste, nicht vollständig bestätigte oder fehlgeschlagene Generationen bleiben erhalten. Nur vollständig geprüfte ältere Exporte mit erfolgreichem Auftragsprotokoll können einzeln entfernt werden, wenn die Redaktion sie nachweislich übernommen und die Sicherung extern aufbewahrt hat.</p>
<ul>
<?php foreach($status['generations'] as $entry): ?>
<li>
<?php if(isset($entry['unconfirmed'])): ?>Nicht bestätigte Generation bleibt erhalten.
<?php else: ?>
<?= h($entry['created_at']) ?> · <?= number_format($entry['size']/1048576,1,',','.') ?> MiB
<?= $entry['current']?' · aktuell':''?>
<?php if(!$entry['current']&&$entry['created_at']<$newest&&$entry['ready_receipt']): ?>
<form method="post" class="admin-form">
<?php starter_action('git-sync-retire'); ?>
<input type="hidden" name="generation" value="<?= h($entry['generation']) ?>">
<input type="hidden" name="manifest_sha256" value="<?= h($entry['manifest_sha256']) ?>">
<label class="admin-checkbox"><input type="checkbox" name="confirmed" value="1" required> Diese exakte Generation ist extern übernommen und gesichert; nur diese alte Kopie entfernen.</label>
<button class="admin-button" <?= $busy?'disabled':''?>>Alte bestätigte Generation prüfen und entfernen</button>
</form>
<?php else: ?> · geschützt<?php endif; endif; ?>
</li>
<?php endforeach; ?>
</ul>
</details>
<?php endif; ?>
<?php endif; ?>
</div>
</section>
<?php
}
