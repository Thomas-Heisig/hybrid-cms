<?php
declare(strict_types=1);
// Only render the verified result of the existing UpdateChecker.
?>
<section aria-labelledby="program-plan-title">
<h3 id="program-plan-title">Geprüfter Mehrdatei-Update-Plan</h3>
<dl class="admin-status-list">
<div><dt>Ausgangscommit</dt><dd><code><?= h($updateResult['base']) ?></code></dd></div>
<div><dt>Zielcommit</dt><dd><code><?= h($updateResult['commit']) ?></code></dd></div>
<div><dt>Datenspeicher</dt><dd><?= h($updateResult['driver']) ?></dd></div>
</dl>
<ul><?php foreach ($updateResult['files'] as $file): ?>
<li><code><?= h($file['path']) ?></code><details><summary>Geprüfte SHA-256-Prüfsummen</summary>
<p>Vorher: <code><?= h($file['before']) ?></code></p>
<p>Nachher: <code><?= h($file['after']) ?></code></p>
</details></li>
<?php endforeach; ?></ul>
<ol>
<li>Vollständige Sicherung und Wiederherstellbarkeit prüfen; Website und Hintergrundprozesse stoppen.</li>
<li>Im Installationsordner als dessen unprivilegierter Inhaber den folgenden Befehl ausführen.</li>
<li>Website wieder starten, Start- und Detailseite prüfen. Bei Fehlern den dokumentierten Rücknahmebefehl verwenden.</li>
</ol>
<pre><code>php bin/program-package.php --apply <?= h($updateResult['fingerprint']) ?> --maintenance-confirmed</code></pre>
<p>Der Wartungsbefehl prüft Quelle, Zielcommit, Dateien und Plan nochmals und schreibt nur nach Übereinstimmung. Eine veränderte Installation erfordert einen neuen Plan. Der Browser startet keine Wartungsprozesse und ersetzt keine Programmdatei.</p>
</section>
