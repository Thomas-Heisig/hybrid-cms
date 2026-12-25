<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/starter.php';
require_once __DIR__ . '/../app/workshop.php';
use HybridCms\Workshop;

starterHeaders();
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');
try {
    $catalog = Workshop\publicCatalog();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($method,['GET','HEAD','POST'],true)) {
        header('Allow: GET, HEAD, POST'); http_response_code(405); exit('Methode nicht erlaubt.');
    }
    $id = $method === 'POST' ? ($_POST['task'] ?? null) : ($_GET['aufgabe'] ?? null);
    if ($catalog === null || ($id !== null && (!is_string($id) || !isset($catalog['tasks'][$id])))) {
        http_response_code(404); starterPage('Aufgabe nicht gefunden'); echo '<h1>Aufgabe nicht gefunden</h1>'; starterEnd(); exit;
    }
    if ($id === null && $method !== 'POST') {
        starterPage($catalog['title']); Workshop\renderIndex($catalog); starterEnd(); exit;
    }
    if ($id === null) { http_response_code(400); exit('Aufgabe fehlt.'); }
    $task = $catalog['tasks'][$id];
    session_name('STARTERWORKSHOP');
    startSession();
    header('Cache-Control: no-store');
    $state = Workshop\state();
    $status = $state['status'][$id] ?? 'open';
    $accept = $state['enabled'] && $status !== 'done';
    $error = '';
    if ($method === 'POST') {
        if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > Workshop\MAX_FILE + 65536 || empty($_POST)) {
            http_response_code(413); exit('Datei oder Anfrage ist zu groß.');
        }
        checkCsrf();
        if (!$accept) { http_response_code(409); exit('Diese Aufgabe nimmt derzeit keine Einsendungen an.'); }
        $recent = array_values(array_filter($_SESSION['workshop_recent'] ?? [], static fn($stamp): bool => is_int($stamp) && $stamp > time()-3600));
        if (count($recent) >= 5) { http_response_code(429); exit('Bitte später erneut versuchen.'); }
        try {
            if (($_POST['website'] ?? '') === '') {
                Workshop\submit($task,$_POST,$_FILES['attachment'] ?? null);
            }
            $_SESSION['workshop_recent'] = [...$recent,time()];
            $_SESSION['workshop_success'] = $id;
            redirect('workshop.php?aufgabe=' . rawurlencode($id) . '&gesendet=1');
        } catch (InvalidArgumentException $problem) {
            http_response_code(422); $error = $problem->getMessage();
        }
    }
    $sent = ($_GET['gesendet'] ?? '') === '1' && ($_SESSION['workshop_success'] ?? null) === $id;
    unset($_SESSION['workshop_success']);
    starterPage($task['title']);
    $back = 'index.php?seite=' . rawurlencode($catalog['page_slug']);
    starterBreadcrumb([['label'=>'Startseite','href'=>'index.php'],['label'=>'Themenwerkstatt','href'=>$back],['label'=>$task['title']]]);
    ?>
<article class="public-contact">
    <p class="eyebrow"><?= h($task['group']) ?> · <?= h($task['kind']) ?></p>
    <h1><?= h($task['title']) ?></h1>
    <p><strong><?= h($task['location']) ?></strong> · <?= h($id) ?> · <?= h(Workshop\STATUSES[$status] ?? Workshop\STATUSES['open']) ?></p>
    <p><?= h($task['note']) ?></p>
    <?php if ($task['source'] !== ''): ?><p><a href="<?= h($task['source']) ?>">Quellverzeichnis / Ausgangspunkt</a></p><?php endif; ?>
    <?php if (\HybridCms\ArticleFeedback\resolve('classic',$id) !== null): ?><p><a href="index.php?seite=<?= h($id) ?>">Vorhandenen CMS-Beitrag zum Objekt ansehen</a></p><?php endif; ?>
    <p><a href="<?= h($back) ?>#themenreise">← Alle Rechercheaufgaben</a></p>
    <?php if ($sent): ?><p role="status">Danke! Deine Einsendung ist im geschützten Redaktionseingang angekommen. Sie wird geprüft und nicht automatisch veröffentlicht.</p><?php endif; ?>
    <?php if ($error !== ''): ?><p role="alert" class="public-empty"><?= h($error) ?></p><?php endif; ?>
    <?php if ($accept): ?>
    <h2>Zu dieser Aufgabe beitragen</h2>
    <form class="public-contact-form" action="workshop.php" method="post" enctype="multipart/form-data">
        <input type="hidden" name="csrf" value="<?= h(csrfToken()) ?>">
        <input type="hidden" name="task" value="<?= h($id) ?>">
        <label for="workshop-message">Hinweise, Beobachtungen, Korrekturen</label>
        <textarea id="workshop-message" name="message" rows="6" maxlength="3000"></textarea>
        <label for="workshop-file">Foto, Scan oder Dokument (freiwillig)</label>
        <input id="workshop-file" name="attachment" type="file" accept="image/jpeg,image/png,image/webp,application/pdf,text/plain" aria-describedby="workshop-file-note">
        <p id="workshop-file-note">JPEG, PNG, WebP, PDF oder TXT bis 10 MiB. Weitere Dateien kannst du einzeln zu derselben Aufgabe einreichen. Bei Bildern bitte keine erkennbaren unbeteiligten Personen, privaten Innenräume oder vertraulichen Unterlagen aufnehmen.</p>
        <label for="workshop-source">Urheber, Aufnahmedatum, Blickrichtung und Herkunft (bei Dateien erforderlich)</label>
        <textarea id="workshop-source" name="source" rows="3" maxlength="500"></textarea>
        <label for="workshop-rights">Rechte / Herkunft der Datei</label>
        <select id="workshop-rights" name="rights">
        <?php foreach (Workshop\RIGHTS as $key=>$label): ?><option value="<?= h($key) ?>" <?= $key === 'unknown' ? 'selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?>
        </select>
        <label for="workshop-name">Name (freiwillig)</label><input id="workshop-name" name="name" maxlength="80" autocomplete="name">
        <label for="workshop-email">E-Mail für Rückfragen (freiwillig)</label><input id="workshop-email" name="email" type="email" maxlength="254" autocomplete="email">
        <div hidden aria-hidden="true"><label for="workshop-website">Website</label><input id="workshop-website" name="website" tabindex="-1" autocomplete="off"></div>
        <label><input type="checkbox" name="consent" value="1" required> Ich habe die Hinweise gelesen und übermittle die Angaben zur privaten redaktionellen Prüfung.</label>
        <p>Nur die Redaktion erhält deine Daten. Ungeklärte Rechte sind kein Veröffentlichungsrecht. Dateien werden zunächst als ungeprüft gespeichert. Keine sensiblen personenbezogenen Daten senden. Ein technisches Sitzungscookie schützt das Formular.</p>
        <?php foreach (starterLegalPages(starterStorage()) as $slug=>$legal): if (in_array($slug,['datenschutzerklaerung','datenschutz','privacy'],true)): ?>
        <p><a href="index.php?seite=<?= h($slug) ?>">Datenschutzerklärung</a></p>
        <?php break; endif; endforeach; ?>
        <button type="submit">Beitrag an die Redaktion senden</button>
    </form>
    <?php else: ?><p>Für diese Aufgabe sind Einsendungen derzeit geschlossen.</p><?php endif; ?>
</article>
<?php
    starterEnd();
} catch (Throwable $problem) {
    error_log('CMS workshop request failed: ' . get_class($problem));
    http_response_code(503); exit('Die Themenwerkstatt ist vorübergehend nicht verfügbar.');
}
