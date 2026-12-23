<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/starter.php';
require_once __DIR__ . '/../app/admin-layout.php';
require_once __DIR__ . '/../app/ai-proposal-review.php';

use HybridCms\ProposalReview\ProposalReviewException;
use HybridCms\EditorialAccess\EditorialInputException;
use const HybridCms\ProposalReview\SESSION_KEY;
use function HybridCms\ProposalReview\accessContext;
use function HybridCms\ProposalReview\currentReview;
use function HybridCms\ProposalReview\draft;
use function HybridCms\ProposalReview\stage;

// An optional fixed local site adapter may authenticate delegated editors.
$siteProposalAdapter = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'site-proposal-access.php';
if (starterRegularLocalFile($siteProposalAdapter)) {
    require_once $siteProposalAdapter;
}
unset($siteProposalAdapter);

starterHeaders(true);
header('Content-Type: text/html; charset=UTF-8');
header('Referrer-Policy: no-referrer');

function proposalRouteMethod(): string
{
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($method, ['GET','POST'], true)) {
        header('Allow: GET, POST');
        http_response_code(405);
        exit('Methode nicht erlaubt.');
    }
    return $method;
}

function proposalDestination(array $context, int $id): string
{
    return (($context['mode'] ?? null) === 'neutral-role' ? 'editor-access.php?entwurf=' : 'admin.php?bearbeiten=') . $id;
}

/** An audit failure cannot undo the native draft write; report its ID without offering a second acceptance. */
function proposalPost(StarterStorage $store, ?array $review, array $context): ?int
{
    checkCsrf();
    $action = $_POST['action'] ?? null;
    if ($action === 'review') {
        unset($_SESSION[SESSION_KEY]);
        $_SESSION[SESSION_KEY] = stage($_POST, $context['credential'], time());
        redirect('admin-ai-proposal.php');
    }
    if ($action === 'discard') {
        unset($_SESSION[SESSION_KEY]);
        redirect('admin-ai-proposal.php');
    }
    if ($action === 'accept' && $review !== null) {
        $input = \HybridCms\ProposalReview\confirmedDraft($review,$_POST['review_token'] ?? null,$_POST['confirm'] ?? null);
        if (($context['mode'] ?? null) === 'neutral-role' || \HybridCms\EditorialAccess\configured()) {
            $result = \HybridCms\EditorialAccess\saveWithAudit($store,$context,$input);
            $id = $result['id'];
            unset($_SESSION[SESSION_KEY]);
            if (!$result['audit_ok']) {
                return $id;
            }
        } else {
            // Existing site adapters retain their established audit contract.
            $id = $store->save(0,1,$input,$context['actor']);
            unset($_SESSION[SESSION_KEY]);
            if (function_exists('hybridCmsSiteProposalAudit')) {
                try {
                    hybridCmsSiteProposalAudit($store,$id,$review['proposal']['slug'],$context['actor']);
                } catch (Throwable $error) {
                    error_log('CMS-19 draft audit failed: ' . get_class($error));
                    return $id;
                }
            }
        }
        redirect(proposalDestination($context,$id));
    }
    throw new ProposalReviewException('Die Aktion ist ungültig oder die Prüfung ist abgelaufen. Bitte erneut vorbereiten.');
}

function proposalFormValues(?array $review, bool $invalidReview): array
{
    $values = $review['proposal'] ?? [
        'title'=>'','slug'=>'','type'=>'post','excerpt'=>'','kind'=>'editorial','origin'=>'','sources'=>'','proposal'=>'',
    ];
    if ($invalidReview) {
        $limits = ['title'=>180,'slug'=>100,'type'=>16,'excerpt'=>1000,'kind'=>16,
            'origin'=>300,'sources'=>12000,'proposal'=>40000];
        foreach ($limits as $key => $limit) {
            $value = $_POST[$key] ?? null;
            if (is_string($value) && strlen($value) <= $limit && mb_check_encoding($value, 'UTF-8')) {
                $values[$key] = $value;
            }
        }
    }
    return $values;
}

function proposalRenderForm(array $values): void
{
    ?>
    <section class="admin-card" aria-labelledby="proposal-prepare-title">
    <div class="admin-card-body">
    <h2 id="proposal-prepare-title">1. Vorschlag vorbereiten</h2>
    <p>Text und Quellen hier einfügen. Diese Seite sendet keine Daten an KI-Dienste, ruft keine Quellen ab und prüft keine Aussage automatisch.</p>
    <form method="post" action="admin-ai-proposal.php" class="admin-form">
    <input type="hidden" name="csrf" value="<?= h(csrfToken()) ?>">
    <label class="admin-field"><span>Titel</span><input name="title" maxlength="180" required value="<?= h($values['title']) ?>"></label>
    <label class="admin-field"><span>Adresse (Slug)</span><input name="slug" maxlength="100" pattern="[a-z0-9]+(-[a-z0-9]+)*" required value="<?= h($values['slug']) ?>"></label>
    <label class="admin-field"><span>Inhaltstyp</span><select name="type">
    <?php foreach (['page'=>'Seite','post'=>'Beitrag','project'=>'Projekt'] as $type => $name): ?>
        <option value="<?= h($type) ?>"<?= $values['type'] === $type ? ' selected' : '' ?>><?= h($name) ?></option>
    <?php endforeach; ?>
    </select></label>
    <label class="admin-field"><span>Kurztext (optional)</span><textarea name="excerpt" rows="2" maxlength="1000"><?= h($values['excerpt']) ?></textarea></label>
    <label class="admin-field"><span>Art des Vorschlags</span><select name="kind">
        <option value="editorial"<?= $values['kind'] === 'editorial' ? ' selected' : '' ?>>Redaktionell</option>
        <option value="ai"<?= $values['kind'] === 'ai' ? ' selected' : '' ?>>KI-unterstützt</option>
    </select></label>
    <label class="admin-field"><span>Herkunft (Autor, Modell oder Arbeitsweise)</span><input name="origin" maxlength="300" required value="<?= h($values['origin']) ?>"></label>
    <label class="admin-field"><span>Quellenhinweise (Titel, URL oder Archivsignatur, Zuordnung zur Aussage)</span><textarea name="sources" rows="5" maxlength="12000" required><?= h($values['sources']) ?></textarea></label>
    <label class="admin-field"><span>Vorschlagstext</span><textarea name="proposal" rows="14" maxlength="40000" required><?= h($values['proposal']) ?></textarea></label>
    <button class="admin-button admin-button--primary" type="submit" name="action" value="review">Zur privaten Prüfung</button>
    </form>
    </div>
    </section>
    <?php
}

function proposalRenderReview(array $review): void
{
    $snapshot = draft($review['proposal']);
    ?>
    <section class="admin-card" aria-labelledby="proposal-review-title">
    <div class="admin-card-body">
    <h2 id="proposal-review-title">2. Vorschlag prüfen</h2>
    <p>Noch nicht gespeichert. Bitte Inhalt, Herkunft und Quellen selbst prüfen. Die Übernahme erstellt nur eine neue Arbeitsfassung; sie ist keine Veröffentlichung.</p>
    <dl><dt>Titel</dt><dd><?= h($snapshot['title']) ?></dd>
    <dt>Adresse</dt><dd><?= h($snapshot['slug']) ?></dd>
    <dt>Typ</dt><dd><?= h($snapshot['type']) ?></dd>
    <dt>Kurztext</dt><dd><?= h($snapshot['excerpt']) ?></dd></dl>
    <label class="admin-field"><span>Zu übernehmender Text einschließlich Herkunft und Quellen</span>
    <textarea id="proposal-review-body" rows="16" readonly><?= h($snapshot['body']) ?></textarea></label>
    <form method="post" action="admin-ai-proposal.php" class="admin-form">
    <input type="hidden" name="csrf" value="<?= h(csrfToken()) ?>">
    <input type="hidden" name="review_token" value="<?= h($review['token']) ?>">
    <label><input type="checkbox" name="confirm" value="1" required> Ich möchte genau diesen Vorschlag in einen neuen privaten Entwurf übernehmen.</label>
    <button class="admin-button admin-button--primary" type="submit" name="action" value="accept">Als neuen Entwurf übernehmen</button>
    </form>
    <form method="post" action="admin-ai-proposal.php">
    <input type="hidden" name="csrf" value="<?= h(csrfToken()) ?>">
    <button class="admin-button" type="submit" name="action" value="discard">Vorschlag verwerfen</button>
    </form>
    </div>
    </section>
    <?php
}

try {
    $method = proposalRouteMethod();
    session_name('STARTERCMS');
    $authenticated = starterAuthenticated();
    // PHP's session cache limiter can replace the earlier cache header.
    header('Cache-Control: no-store');
    $store = starterStorage();
    $context = accessContext($store, $authenticated);
    if ($context === null) {
        unset($_SESSION[SESSION_KEY]);
        http_response_code(403);
        exit('Bitte zuerst in der CMS-Redaktion anmelden.');
    }
    $credential = $context['credential'];
    $review = currentReview($_SESSION[SESSION_KEY] ?? null, $credential, time());
    if ($review === null) {
        unset($_SESSION[SESSION_KEY]);
    }
    $problem = '';
    $auditFailedId = null;
    if ($method === 'POST') {
        try {
            $auditFailedId = proposalPost($store, $review, $context);
            if ($auditFailedId !== null) {
                http_response_code(503);
                $review = null;
                $problem = 'Der private Entwurf wurde gespeichert, aber der zusätzliche Audit-Eintrag konnte nicht geschrieben werden. Bei lokalen Rollen muss die Administration den offenen Beleg zuerst prüfen.';
            }
        } catch (ProposalReviewException | StorageValidationException | EditorialInputException $error) {
            http_response_code(422);
            $problem = $error->getMessage();
            $review = currentReview($_SESSION[SESSION_KEY] ?? null, $credential, time());
        }
    }
    $values = proposalFormValues($review, $problem !== '' && ($_POST['action'] ?? null) === 'review');
    $neutralEditor = ($context['mode'] ?? null) === 'neutral-role';
    if ($neutralEditor) {
        \HybridCms\EditorialAccess\shellStart('KI- und Redaktionsvorschläge');
    } else {
        adminShellStart('KI- und Redaktionsvorschläge', 'ki', $store->name());
    }
    $actions = $neutralEditor ? '<a class="admin-button" href="editor-access.php">Zur Redaktion</a>'
        : '<a class="admin-button" href="admin.php?bereich=inhalte">Zur Redaktion</a>';
    if ($authenticated && \HybridCms\EditorialAccess\neutralAvailable()) {
        $actions .= '<a class="admin-button" href="admin-roles.php">Lokale Zugänge und Audit</a>';
    }
    adminPageHeader('KI- und Redaktionsvorschläge', 'Private Vorschläge mit nachvollziehbarer Herkunft und Quellen.', $actions);
    if ($problem !== '') {
        adminAlert($problem);
    }
    if ($auditFailedId !== null) {
        if ($neutralEditor) {
            echo '<p>Entwurfskennung ' . (int)$auditFailedId . '; die Administration kann die gespeicherte Fassung öffnen. '
                . '<a href="editor-access.php">Zum Redaktionsarbeitsplatz</a></p>';
        } else {
            echo '<p><a href="' . h(proposalDestination($context,$auditFailedId)) . '">Gespeicherten Entwurf öffnen</a></p>';
        }
    } else {
        if ($review !== null) {
            proposalRenderReview($review);
        }
        proposalRenderForm($values);
    }
    if ($neutralEditor) {
        \HybridCms\EditorialAccess\shellEnd();
    } else {
        adminShellEnd();
    }
} catch (Throwable $error) {
    // Never log the input or proposal content.
    error_log('CMS-19 request failed: ' . get_class($error));
    http_response_code(503);
    exit('Der Vorschlag konnte nicht verarbeitet werden.');
}
