<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/starter.php';
require_once __DIR__ . '/../app/editorial-access.php';

use function HybridCms\EditorialAccess\attemptLogin;
use function HybridCms\EditorialAccess\currentSession;
use function HybridCms\EditorialAccess\loginSession;
use function HybridCms\EditorialAccess\neutralAvailable;
use function HybridCms\EditorialAccess\reviewEntries;
use function HybridCms\EditorialAccess\reviewSnapshot;
use function HybridCms\EditorialAccess\shellStart;
use function HybridCms\EditorialAccess\shellEnd;

starterHeaders(true);
header('Content-Type: text/html; charset=UTF-8');
header('Referrer-Policy: no-referrer');

function delegatedLoginForm(string $problem): void
{
    ?>
<section class="admin-card"><div class="admin-card-body">
<h1>Redaktionsanmeldung</h1>
<?php if ($problem !== ''): ?><p role="alert"><?= h($problem) ?></p><?php endif; ?>
<form method="post" class="admin-form">
<input type="hidden" name="csrf" value="<?= h(csrfToken()) ?>">
<label class="admin-field"><span>Benutzername</span><input name="username" autocomplete="username" maxlength="40" required></label>
<label class="admin-field"><span>Kennwort</span><input type="password" name="password" autocomplete="current-password" maxlength="72" required></label>
<button type="submit" name="action" value="login" class="admin-button admin-button--primary">Anmelden</button>
</form>
</div></section>
<?php
}

function delegatedWorkspace(StarterStorage $store,array $account): void
{
    ?>
<h1>Redaktionsarbeitsplatz</h1>
<p>Angemeldet: <?= h($account['username']) ?> · <?= $account['role'] === 'editor' ? 'Redaktion' : 'Prüfung (nur lesen)' ?></p>
<form method="post"><input type="hidden" name="csrf" value="<?= h(csrfToken()) ?>"><button class="admin-button" type="submit" name="action" value="logout">Abmelden</button></form>
<?php if ($account['role'] === 'editor'): ?>
<p><a class="admin-button admin-button--primary" href="admin-ai-proposal.php">Neuen privaten Vorschlag vorbereiten</a></p>
<?php endif; ?>
<section class="admin-card"><div class="admin-card-body">
<h2><?= $account['role'] === 'editor' ? 'Eigene übernommene Vorschläge' : 'Übernommene Vorschläge dieser Installation' ?></h2>
<p>Die Ansicht zeigt ausschließlich die zuerst übernommene private Fassung. Sie enthält keine Rechte zur Bearbeitung vorhandener Inhalte, Freigabe oder Veröffentlichung.</p>
<?php
    if (array_key_exists('entwurf',$_GET)) {
        $snapshot = reviewSnapshot($store,$account,$_GET['entwurf']);
        if ($snapshot === null) {
            http_response_code(404);
            echo '<p role="alert">Diese Fassung ist nicht verfügbar.</p>';
        } else {
            ?>
<h3><?= h($snapshot['title']) ?></h3>
<p><?= h($snapshot['excerpt']) ?></p>
<label class="admin-field"><span>Übernommene Erstfassung (nur lesen)</span><textarea rows="16" readonly><?= h($snapshot['body']) ?></textarea></label>
<?php
        }
    }
    echo '<ul>';
    foreach (reviewEntries($store,$account) as $event) {
        echo '<li><a href="editor-access.php?entwurf=' . (int)$event['draft_id'] . '">' . h($event['reference'])
            . '</a> · ' . h($event['actor']) . ' · ' . h($event['at']) . '</li>';
    }
    echo '</ul></div></section>';
}

try {
    session_name('STARTERCMS');
    $owner = starterAuthenticated();
    header('Cache-Control: no-store');
    if ($owner) {
        redirect('admin-roles.php');
    }
    if (!neutralAvailable()) {
        http_response_code(403);
        exit('Dieser Arbeitsbereich steht hier nicht zur Verfügung.');
    }
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($method,['GET','POST'],true)) {
        header('Allow: GET, POST');
        http_response_code(405);
        exit('Methode nicht erlaubt.');
    }
    $store = starterStorage();
    $account = currentSession($store);
    $problem = '';
    if ($method === 'POST') {
        checkCsrf();
        $action = $_POST['action'] ?? null;
        if ($action === 'logout' && $account !== null) {
            endSession();
            redirect('editor-access.php');
        }
        if ($action === 'login' && $account === null) {
            $accepted = attemptLogin($store,$_POST['username'] ?? null,$_POST['password'] ?? null,time());
            if ($accepted !== null) {
                loginSession($store,$accepted);
                redirect('editor-access.php');
            }
            http_response_code(403);
            $problem = 'Anmeldung fehlgeschlagen oder derzeit nicht verfügbar.';
        } else {
            http_response_code(403);
            $problem = 'Aktion nicht erlaubt.';
        }
    }
    // Compute inaccessible detail status before headers/body are emitted.
    if (array_key_exists('entwurf',$_GET)
        && ($account === null || reviewSnapshot($store,$account,$_GET['entwurf']) === null)) {
        http_response_code(404);
    }
    shellStart('Redaktionsarbeitsplatz');
    if ($account === null) {
        delegatedLoginForm($problem);
    } else {
        if ($problem !== '') {
            echo '<p role="alert">' . h($problem) . '</p>';
        }
        delegatedWorkspace($store,$account);
    }
    shellEnd();
} catch (Throwable $error) {
    error_log('Local editor session failed: ' . get_class($error));
    http_response_code(503);
    exit('Der Arbeitsbereich konnte nicht geladen werden.');
}
