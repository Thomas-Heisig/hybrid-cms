<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/starter.php';
require_once __DIR__ . '/../app/admin-layout.php';
require_once __DIR__ . '/../app/editorial-access.php';

use HybridCms\EditorialAccess\EditorialAccessException;
use HybridCms\EditorialAccess\EditorialInputException;
use function HybridCms\EditorialAccess\configured;
use function HybridCms\EditorialAccess\createAccount;
use function HybridCms\EditorialAccess\initialize;
use function HybridCms\EditorialAccess\neutralAvailable;
use function HybridCms\EditorialAccess\ownerView;
use function HybridCms\EditorialAccess\updateAccount;

starterHeaders(true);
header('Content-Type: text/html; charset=UTF-8');
header('Referrer-Policy: no-referrer');

function rolePasswordConfirmation(): mixed
{
    $password = $_POST['password'] ?? null;
    if (!is_string($password) || $password !== ($_POST['password_confirm'] ?? null)) {
        throw new EditorialInputException('Die Kennwörter stimmen nicht überein.');
    }
    return $password;
}

function rolePost(StarterStorage $store): never
{
    checkCsrf();
    $action = $_POST['action'] ?? null;
    if ($action === 'enable') {
        if (($_POST['confirm'] ?? null) !== '1') {
            throw new EditorialInputException('Bitte die lokale Zugangsverwaltung ausdrücklich aktivieren.');
        }
        initialize($store);
    } elseif ($action === 'create' && configured()) {
        createAccount($_POST['username'] ?? null,$_POST['role'] ?? null,rolePasswordConfirmation());
    } elseif (in_array($action, ['role','reset','disable'], true) && configured()) {
        $value = match ($action) {
            'role'=>$_POST['role'] ?? null,
            'reset'=>rolePasswordConfirmation(),
            default=>null,
        };
        updateAccount($_POST['account'] ?? null,$_POST['revision'] ?? null,$action,$value);
    } else {
        throw new EditorialInputException('Unbekannte oder nicht freigegebene Aktion.');
    }
    redirect('admin-roles.php');
}

function rolePasswordFields(): void
{
    ?>
<label class="admin-field"><span>Neues Kennwort</span><input type="password" name="password" autocomplete="new-password" minlength="12" maxlength="72" required></label>
<label class="admin-field"><span>Kennwort wiederholen</span><input type="password" name="password_confirm" autocomplete="new-password" minlength="12" maxlength="72" required></label>
<?php
}

function roleOptions(string $selected): void
{
    foreach (['editor'=>'Redaktion: neue private Vorschläge','reviewer'=>'Prüfung: angenommene Vorschläge lesen'] as $value=>$label) {
        echo '<option value="' . h($value) . '"' . ($value === $selected ? ' selected' : '') . '>' . h($label) . '</option>';
    }
}

function roleHiddenAccount(array $account): void
{
    ?>
<input type="hidden" name="csrf" value="<?= h(csrfToken()) ?>">
<input type="hidden" name="account" value="<?= h($account['id']) ?>">
<input type="hidden" name="revision" value="<?= h($account['revision']) ?>">
<?php
}

function roleAccountForms(array $account): void
{
    ?>
<details class="admin-details"><summary><?= h($account['username']) ?> · <?= h($account['role']) ?> · <?= $account['active'] ? 'aktiv' : 'gesperrt' ?></summary>
<div class="admin-details-body">
<form method="post" class="admin-form">
<?php roleHiddenAccount($account); ?>
<label class="admin-field"><span>Rolle</span><select name="role"><?php roleOptions($account['role']); ?></select></label>
<button class="admin-button" name="action" value="role" type="submit">Rolle ändern (Anmeldung widerruft)</button>
</form>
<form method="post" class="admin-form">
<?php roleHiddenAccount($account); rolePasswordFields(); ?>
<button class="admin-button" name="action" value="reset" type="submit">Neues Kennwort setzen und aktivieren</button>
</form>
<?php if ($account['active']): ?>
<form method="post">
<?php roleHiddenAccount($account); ?>
<button class="admin-button" name="action" value="disable" type="submit">Konto sperren</button>
</form>
<?php endif; ?>
</div></details>
<?php
}

function roleRenderEnabled(array $view): void
{
    ?>
<section class="admin-card"><div class="admin-card-body"><h2>Redaktionskonten</h2>
<p>Rollen gelten nur in diesem Redaktionsarbeitsplatz. Redaktion erstellt neue private Vorschläge, Prüfung liest die übernommenen Erstfassungen. Beide Rollen können weder veröffentlichen noch vorhandene Inhalte ändern oder allgemeine Administration nutzen.</p>
<p><a href="editor-access.php">Anmeldung für Redaktionskonten</a> (in einer separaten Sitzung ohne Owner-Anmeldung).</p>
<?php foreach ($view['accounts'] as $account): roleAccountForms($account); endforeach; ?>
<h3>Neues Konto</h3>
<form method="post" class="admin-form">
<input type="hidden" name="csrf" value="<?= h(csrfToken()) ?>">
<label class="admin-field"><span>Benutzername</span><input name="username" pattern="[a-z][a-z0-9._-]{1,39}" maxlength="40" required autocomplete="off"></label>
<label class="admin-field"><span>Rolle</span><select name="role"><?php roleOptions('editor'); ?></select></label>
<?php rolePasswordFields(); ?>
<button type="submit" class="admin-button admin-button--primary" name="action" value="create">Konto anlegen</button>
</form>
</div></section>
<section class="admin-card"><div class="admin-card-body"><h2>Änderungsprotokoll (letzte 100 Ereignisse)</h2>
<p>Nur Kontenaktionen und angenommene CMS-19-Entwürfe. Keine Zugangsdaten, Texte oder Quellen. Normale Publikationsprotokollierung ist noch nicht angebunden.</p>
<div class="admin-table-wrap"><table class="admin-table"><thead><tr><th>Zeit (UTC)</th><th>Bearbeiter</th><th>Rolle</th><th>Aktion</th><th>Zuordnung</th></tr></thead><tbody>
<?php foreach ($view['events'] as $event): ?>
<tr><td><?= h($event['at']) ?></td><td><?= h($event['actor']) ?></td><td><?= h($event['role']) ?></td><td><?= h($event['action']) ?></td><td><?= h($event['reference']) ?></td></tr>
<?php endforeach; ?>
</tbody></table></div></div></section>
<?php
}

try {
    session_name('STARTERCMS');
    $authenticated = starterAuthenticated();
    header('Cache-Control: no-store');
    if (!$authenticated || !neutralAvailable()) {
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
    $problem = '';
    if ($method === 'POST') {
        try {
            rolePost($store);
        } catch (EditorialInputException $error) {
            http_response_code(422);
            $problem = $error->getMessage();
        }
    }
    $view = configured() ? ownerView() : null;
    adminShellStart('Lokale Rollen und Audit','cms15',$store->name());
    adminPageHeader('Lokale Rollen und Audit','Begrenzte, ausdrücklich aktivierte Redaktionskonten für diese Installation.');
    if ($problem !== '') {
        adminAlert($problem);
    }
    if ($view !== null) {
        roleRenderEnabled($view);
    } else {
        ?>
<section class="admin-card"><div class="admin-card-body">
<h2>Lokale Zugänge aktivieren</h2>
<p>Die Eigentümer-Anmeldung bleibt unverändert. Die Zusatzkonten erhalten nur die beschriebenen Arbeitsbereiche, keine Veröffentlichungs- oder Administrationsrechte. Websites mit eigenen Rollen behalten ihre vorhandene Zugangsverwaltung.</p>
<form method="post" class="admin-form">
<input type="hidden" name="csrf" value="<?= h(csrfToken()) ?>">
<label><input name="confirm" type="checkbox" value="1" required> Lokale Zusatzzugänge einmalig für diese Installation einrichten.</label>
<button type="submit" class="admin-button admin-button--primary" name="action" value="enable">Aktivieren</button>
</form>
</div></section>
<?php
    }
    adminShellEnd();
} catch (Throwable $error) {
    error_log('Local editorial access request failed: ' . get_class($error));
    http_response_code(503);
    exit('Der Arbeitsbereich konnte nicht geladen werden.');
}
