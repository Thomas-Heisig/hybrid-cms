<?php
declare(strict_types=1);

namespace HybridCms\EditorialAccess;

use InvalidArgumentException;
use RuntimeException;
use StarterStorage;

const STATE_FILE = 'cms-editorial-access.json';
const LOCK_FILE = 'cms-editorial-access.lock';
const SESSION_KEY = 'cms_editorial_access';
const ROLES = ['editor', 'reviewer'];
const MAX_ACCOUNTS = 100;
const MAX_EVENTS = 2000;
const MAX_BYTES = 4194304;
const SESSION_TTL = 3600;

final class EditorialAccessException extends RuntimeException {}
final class EditorialInputException extends InvalidArgumentException {}

/** A deployed site adapter owns its account realm; never create a second one. */
function neutralAvailable(): bool
{
    $adapter = __DIR__ . DIRECTORY_SEPARATOR . 'site-proposal-access.php';
    return !file_exists($adapter) && !is_link($adapter)
        && !function_exists('hybridCmsSiteProposalContext');
}

function installationId(): string
{
    $config = \starterReadJson(\starterPrivateFile('storage.json'), 4096);
    $id = $config['installation'] ?? null;
    if (($config['schema'] ?? null) !== 1 || !validId($id)) {
        throw new EditorialAccessException('Die Installation konnte nicht bestätigt werden.');
    }
    return $id;
}

function validId(mixed $value): bool
{
    return is_string($value) && preg_match('/\A[a-f0-9]{32}\z/D', $value) === 1;
}

function username(mixed $value): string
{
    if (!is_string($value) || preg_match('/\A[a-z][a-z0-9._-]{1,39}\z/D', $value) !== 1
        || in_array($value, ['admin','owner'], true)) {
        throw new EditorialInputException('Benutzername: 2 bis 40 Kleinbuchstaben, Zahlen, Punkt, Unterstrich oder Bindestrich; Admin und Owner sind reserviert.');
    }
    return $value;
}

function passwordInput(mixed $password): string
{
    if (!is_string($password) || strlen($password) > 72 || !mb_check_encoding($password, 'UTF-8')
        || mb_strlen($password) < 12 || str_contains($password, "\0")) {
        throw new EditorialInputException('Mindestens 12 Zeichen und höchstens 72 UTF-8-Bytes sind erforderlich.');
    }
    return $password;
}

function roleInput(mixed $role): string
{
    if (!is_string($role) || !in_array($role, ROLES, true)) {
        throw new EditorialInputException('Unbekannte Rolle.');
    }
    return $role;
}

function passwordDigest(mixed $value): bool
{
    return is_string($value) && strlen($value) <= 255 && password_get_info($value)['algo'] !== null;
}

function nonnegative(mixed $value): bool
{
    return is_int($value) && $value >= 0;
}

function validateAccount(mixed $id, mixed $account): void
{
    if (!validId($id) || !is_array($account)
        || array_diff(array_keys($account), ['id','username','role','active','password_hash','version','failures','locked_until']) !== []
        || ($account['id'] ?? null) !== $id || !is_bool($account['active'] ?? null)
        || !passwordDigest($account['password_hash'] ?? null) || !validId($account['version'] ?? null)
        || !nonnegative($account['failures'] ?? null) || !nonnegative($account['locked_until'] ?? null)) {
        throw new EditorialAccessException('Ein lokales Redaktionskonto ist ungültig.');
    }
    try {
        username($account['username'] ?? null);
        roleInput($account['role'] ?? null);
    } catch (EditorialInputException $error) {
        throw new EditorialAccessException('Ein lokales Redaktionskonto ist ungültig.', 0, $error);
    }
}

function validateEvent(mixed $event): void
{
    if (!is_array($event) || array_diff(array_keys($event),
            ['at','actor','role','action','reference','account','draft_id','version_id']) !== []
        || !is_string($event['at'] ?? null) || strtotime($event['at']) === false
        || !is_string($event['actor'] ?? null) || preg_match('/\A[a-z][a-z0-9._-]{1,39}\z/D', $event['actor']) !== 1
        || !in_array($event['role'] ?? null, ['owner', ...ROLES], true)
        || !in_array($event['action'] ?? null, ['enabled','account_created','account_role_changed',
            'account_disabled','account_password_reset','proposal_draft_saved'], true)
        || !is_string($event['reference'] ?? null) || preg_match('/\A[a-z0-9][a-z0-9._-]{0,99}\z/D', $event['reference']) !== 1
        || !array_key_exists('account', $event) || ($event['account'] !== null && !validId($event['account']))
        || !nonnegative($event['draft_id'] ?? null) || !nonnegative($event['version_id'] ?? null)) {
        throw new EditorialAccessException('Das lokale Änderungsprotokoll ist ungültig.');
    }
    $draft = $event['action'] === 'proposal_draft_saved';
    if ($draft !== ($event['draft_id'] > 0 && $event['version_id'] > 0)
        || (!$draft && ($event['draft_id'] !== 0 || $event['version_id'] !== 0 || $event['account'] !== null))
        || ($event['role'] === 'owner' && $event['account'] !== null)
        || ($event['role'] !== 'owner' && (!$draft || $event['role'] !== 'editor' || $event['account'] === null))) {
        throw new EditorialAccessException('Das lokale Änderungsprotokoll ist ungültig.');
    }
}

function state(): array
{
    if (!neutralAvailable()) {
        throw new EditorialAccessException('Die Website besitzt bereits eine eigene Zugangsverwaltung.');
    }
    $state = \starterReadJson(\starterPrivateFile(STATE_FILE), MAX_BYTES);
    if (($state['schema'] ?? null) !== 1 || !is_string($state['installation'] ?? null)
        || !hash_equals(installationId(), $state['installation'])
        || !is_array($state['accounts'] ?? null) || count($state['accounts']) > MAX_ACCOUNTS
        || !is_array($state['events'] ?? null) || !array_is_list($state['events']) || count($state['events']) > MAX_EVENTS
        || !passwordDigest($state['dummy_hash'] ?? null) || !nonnegative($state['failed_window'] ?? null)
        || !nonnegative($state['failed_count'] ?? null) || !nonnegative($state['locked_until'] ?? null)
        || array_diff(array_keys($state), ['schema','installation','accounts','events','dummy_hash',
            'failed_window','failed_count','locked_until']) !== []) {
        throw new EditorialAccessException('Die lokale Zugangsverwaltung ist ungültig oder gehört zu einer anderen Installation.');
    }
    $names = [];
    foreach ($state['accounts'] as $id => $account) {
        validateAccount($id, $account);
        if (isset($names[$account['username']])) {
            throw new EditorialAccessException('Ein Benutzername ist nicht eindeutig.');
        }
        $names[$account['username']] = true;
    }
    foreach ($state['events'] as $event) {
        validateEvent($event);
    }
    if (count($state['events']) + activeAccountCount($state) > MAX_EVENTS) {
        throw new EditorialAccessException('Die Audit-Reserve für Kontosperren ist ungültig.');
    }
    return $state;
}

function configured(): bool
{
    return neutralAvailable() && is_file(\starterPrivateFile(STATE_FILE));
}

function saveState(array $state): void
{
    if (strlen(json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) >= MAX_BYTES) {
        throw new EditorialAccessException('Speicherlimit der lokalen Zugangsverwaltung erreicht.');
    }
    \starterAtomicJson(\starterPrivateFile(STATE_FILE), $state);
}

function activeAccountCount(array $state): int
{
    return count(array_filter($state['accounts'],static fn(array $account): bool => $account['active']));
}

/** Reserve one durable audit slot for revoking every still-active account. */
function requireEventRoom(array $state): void
{
    if (count($state['events']) + activeAccountCount($state) >= MAX_EVENTS) {
        throw new EditorialAccessException('Das lokale Änderungsprotokoll ist voll; die Reserve für Kontosperren bleibt erhalten.');
    }
}

function addEvent(array &$state, string $action, string $reference, string $actor = 'admin',
    string $role = 'owner', ?string $account = null, int $draftId = 0, int $versionId = 0): void
{
    requireEventRoom($state);
    $event = ['at'=>gmdate('c'),'actor'=>$actor,'role'=>$role,'action'=>$action,
        'reference'=>$reference,'account'=>$account,'draft_id'=>$draftId,'version_id'=>$versionId];
    validateEvent($event);
    $state['events'][] = $event;
}

function initialize(StarterStorage $store): void
{
    if (!neutralAvailable() || $store->passwordVersion() === '') {
        throw new EditorialAccessException('Die Administration dieser Installation muss die Zugänge einrichten.');
    }
    \starterLocked(LOCK_FILE, LOCK_EX, static function (): void {
        $path = \starterPrivateFile(STATE_FILE);
        if (file_exists($path)) {
            throw new EditorialInputException('Die lokale Zugangsverwaltung ist bereits eingerichtet.');
        }
        $state = [
            'schema'=>1,'installation'=>installationId(),'accounts'=>[],'events'=>[],
            'dummy_hash'=>password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT),
            'failed_window'=>0,'failed_count'=>0,'locked_until'=>0,
        ];
        addEvent($state,'enabled','local-access');
        saveState($state);
    });
}

function createAccount(mixed $name, mixed $role, mixed $password): void
{
    $name = username($name);
    $role = roleInput($role);
    $hash = password_hash(passwordInput($password), PASSWORD_DEFAULT);
    \starterLocked(LOCK_FILE, LOCK_EX, static function () use ($name,$role,$hash): void {
        $state = state();
        if (count($state['accounts']) >= MAX_ACCOUNTS) {
            throw new EditorialInputException('Das Kontenlimit ist erreicht.');
        }
        foreach ($state['accounts'] as $account) {
            if ($account['username'] === $name) {
                throw new EditorialInputException('Der Benutzername ist bereits belegt.');
            }
        }
        $id = bin2hex(random_bytes(16));
        $state['accounts'][$id] = ['id'=>$id,'username'=>$name,'role'=>$role,'active'=>true,
            'password_hash'=>$hash,'version'=>bin2hex(random_bytes(16)),'failures'=>0,'locked_until'=>0];
        addEvent($state,'account_created',$name);
        saveState($state);
    });
}

function updateAccount(mixed $id, mixed $expectedVersion, string $action, mixed $value = null): void
{
    if (!validId($id) || !is_string($expectedVersion) || preg_match('/\A[a-f0-9]{64}\z/D',$expectedVersion) !== 1) {
        throw new EditorialInputException('Das Konto oder seine Fassung ist ungültig.');
    }
    $prepared = match ($action) {
        'role'=>roleInput($value),
        'reset'=>password_hash(passwordInput($value), PASSWORD_DEFAULT),
        'disable'=>null,
        default=>throw new EditorialInputException('Unbekannte Kontoaktion.'),
    };
    \starterLocked(LOCK_FILE, LOCK_EX, static function () use ($id,$expectedVersion,$action,$prepared): void {
        $state = state();
        $account = $state['accounts'][$id] ?? null;
        if ($account === null || !hash_equals(hash('sha256',"account-management\0" . $account['version']), $expectedVersion)) {
            throw new EditorialInputException('Das Konto hat sich geändert. Bitte neu öffnen.');
        }
        $event = 'account_disabled';
        if ($action === 'role') {
            $account['role'] = $prepared;
            $event = 'account_role_changed';
        } elseif ($action === 'reset') {
            $account['password_hash'] = $prepared;
            $account['active'] = true;
            $account['failures'] = 0;
            $account['locked_until'] = 0;
            $event = 'account_password_reset';
        } else {
            if (!$account['active']) {
                throw new EditorialInputException('Dieses Konto ist bereits gesperrt.');
            }
            $account['active'] = false;
        }
        $account['version'] = bin2hex(random_bytes(16));
        $state['accounts'][$id] = $account;
        addEvent($state,$event,$account['username']);
        saveState($state);
    });
}

/** Only safe metadata; password digests, lockout details and dummy hash are not returned. */
function ownerView(): array
{
    $state = state();
    $accounts = array_map(static fn(array $account): array => [
        'id'=>$account['id'],'username'=>$account['username'],'role'=>$account['role'],'active'=>$account['active'],
        'revision'=>hash('sha256',"account-management\0" . $account['version']),
    ], array_values($state['accounts']));
    return ['accounts'=>$accounts, 'events'=>array_reverse(array_slice($state['events'], -100))];
}

function findAccount(array $state, string $name): ?array
{
    foreach ($state['accounts'] as $account) {
        if ($account['username'] === $name) {
            return $account;
        }
    }
    return null;
}

function updateFailures(array &$state, ?array $account, int $now): void
{
    if ($state['failed_window'] <= $now - 300) {
        $state['failed_window'] = $now;
        $state['failed_count'] = 0;
    }
    $state['failed_count']++;
    if ($state['failed_count'] >= 25) {
        $state['locked_until'] = $now + 300;
    }
    if ($account !== null) {
        if ($account['locked_until'] > 0 && $account['locked_until'] <= $now) {
            $account['failures'] = 0;
            $account['locked_until'] = 0;
        }
        if ($account['locked_until'] <= $now) {
            $account['failures']++;
            if ($account['failures'] >= 5) {
                $account['locked_until'] = $now + 900;
            }
        }
        $state['accounts'][$account['id']] = $account;
    }
}

/** Generic failure for unknown, disabled, locked and bad credentials; no enumeration endpoint. */
function attemptLogin(StarterStorage $store, mixed $rawName, mixed $rawPassword, int $now): ?array
{
    if (!configured() || $store->passwordVersion() === '') {
        return null;
    }
    $name = is_string($rawName) && strlen($rawName) <= 40 ? $rawName : '';
    $password = is_string($rawPassword) && strlen($rawPassword) <= 72 && !str_contains($rawPassword, "\0")
        ? $rawPassword : '';
    return \starterLocked(LOCK_FILE, LOCK_EX, static function () use ($name,$password,$now): ?array {
        $state = state();
        if ($state['locked_until'] > $now) {
            return null;
        }
        $account = findAccount($state,$name);
        $available = $account !== null && $account['active'] && $account['locked_until'] <= $now;
        $hash = $available ? $account['password_hash'] : $state['dummy_hash'];
        $accepted = password_verify($password,$hash) && $available;
        if (!$accepted) {
            updateFailures($state,$account,$now);
            saveState($state);
            return null;
        }
        $account['failures'] = 0;
        $account['locked_until'] = 0;
        $state['accounts'][$account['id']] = $account;
        saveState($state);
        return array_intersect_key($account,array_flip(['id','username','role','version']));
    });
}

function loginSession(StarterStorage $store, array $account): void
{
    if (!session_regenerate_id(true)) {
        throw new EditorialAccessException('Die sichere Anmeldung konnte nicht abgeschlossen werden.');
    }
    $_SESSION = [SESSION_KEY=>[
        'account'=>$account['id'],'version'=>$account['version'],'installation'=>installationId(),
        'owner_version'=>$store->passwordVersion(),'last_activity'=>time(),
    ]];
}

function checkedSession(StarterStorage $store, array $state, int $now): ?array
{
    $session = $_SESSION[SESSION_KEY] ?? null;
    if (!is_array($session) || !validId($session['account'] ?? null) || !validId($session['version'] ?? null)
        || !is_string($session['installation'] ?? null) || !hash_equals($state['installation'],$session['installation'])
        || !is_string($session['owner_version'] ?? null) || $store->passwordVersion() === ''
        || !hash_equals($store->passwordVersion(), $session['owner_version'])
        || !is_int($session['last_activity'] ?? null) || $session['last_activity'] < $now - SESSION_TTL) {
        return null;
    }
    $account = $state['accounts'][$session['account']] ?? null;
    if ($account === null || !$account['active'] || !hash_equals($account['version'],$session['version'])) {
        return null;
    }
    $_SESSION[SESSION_KEY]['last_activity'] = $now;
    return array_intersect_key($account,array_flip(['id','username','role','version']));
}

function currentSession(StarterStorage $store): ?array
{
    if (!configured() || !isset($_SESSION[SESSION_KEY])) {
        unset($_SESSION[SESSION_KEY]);
        return null;
    }
    $account = \starterLocked(LOCK_FILE, LOCK_SH, static fn(): ?array => checkedSession($store,state(),time()));
    if ($account === null) {
        unset($_SESSION[SESSION_KEY],$_SESSION['cms19_editorial_review']);
    }
    return $account;
}

function proposalContext(StarterStorage $store): ?array
{
    $account = currentSession($store);
    if ($account === null || $account['role'] !== 'editor') {
        return null;
    }
    return [
        'mode'=>'neutral-role','account'=>$account['id'],'actor'=>$account['username'],
        'credential'=>hash('sha256',"neutral-role\0" . $account['id'] . "\0" . $account['version']),
    ];
}

/** Recheck revocation under the same account lock before writing the native draft. */
function withEditor(StarterStorage $store, array $context, callable $work): int
{
    return \starterLocked(LOCK_FILE, LOCK_EX, static function () use ($store,$context,$work): int {
        $state = state();
        $account = checkedSession($store,$state,time());
        if ($account === null || $account['role'] !== 'editor' || $account['id'] !== ($context['account'] ?? null)
            || $account['username'] !== ($context['actor'] ?? null)
            || !is_string($context['credential'] ?? null)
            || !hash_equals(hash('sha256',"neutral-role\0" . $account['id'] . "\0" . $account['version']),$context['credential'])) {
            throw new EditorialInputException('Die Redaktionsberechtigung ist nicht mehr gültig.');
        }
        requireEventRoom($state);
        return $work();
    });
}

function recordDraft(StarterStorage $store, int $id, string $slug, array $context): void
{
    if (!configured()) {
        if (($context['mode'] ?? null) === 'neutral-role') {
            throw new EditorialAccessException('Die lokale Zugangsverwaltung ist nicht verfügbar.');
        }
        return;
    }
    $versions = $store->listVersions($id);
    $first = null;
    foreach ($versions as $version) {
        if ((int)$version['version_number'] === 1) {
            $first = $version;
            break;
        }
    }
    if ($first === null || ($first['updated_by'] ?? null) !== $context['actor']
        || ($first['snapshot']['status'] ?? null) !== 'draft' || ($first['snapshot']['slug'] ?? null) !== $slug) {
        throw new EditorialAccessException('Die gespeicherte Arbeitsfassung konnte nicht bestätigt werden.');
    }
    \starterLocked(LOCK_FILE, LOCK_EX, static function () use ($id,$first,$slug,$context): void {
        $state = state();
        $account = ($context['mode'] ?? null) === 'neutral-role' ? ($context['account'] ?? null) : null;
        addEvent($state,'proposal_draft_saved',$slug,$context['actor'],$account === null ? 'owner' : 'editor',
            $account,$id,(int)$first['id']);
        saveState($state);
    });
}

/** Only the first explicitly accepted private CMS19 revision, never arbitrary content IDs. */
function reviewEntries(StarterStorage $store, array $account): array
{
    $state = state();
    $fresh = checkedSession($store,$state,time());
    if ($fresh === null || $fresh['id'] !== $account['id']) {
        throw new EditorialAccessException('Die Redaktionsberechtigung ist nicht mehr gültig.');
    }
    $events = array_filter($state['events'], static fn(array $event): bool =>
        $event['action'] === 'proposal_draft_saved'
        && ($fresh['role'] === 'reviewer' || $event['account'] === $fresh['id']));
    return array_reverse(array_slice($events,-100));
}

function reviewSnapshot(StarterStorage $store, array $account, mixed $id): ?array
{
    $id = filter_var($id,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if ($id === false) {
        return null;
    }
    foreach (reviewEntries($store,$account) as $event) {
        if ($event['draft_id'] !== $id) {
            continue;
        }
        $version = $store->getVersion($id,$event['version_id']);
        if ($version !== null && (int)$version['version_number'] === 1
            && ($version['updated_by'] ?? null) === $event['actor']
            && ($version['snapshot']['status'] ?? null) === 'draft') {
            return $version['snapshot'];
        }
    }
    return null;
}

/** Narrow delegated workspace shell; never show the owner administration menu. */
function shellStart(string $title): void
{
    ?>
<!doctype html>
<html lang="de">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= \h($title) ?></title><link rel="stylesheet" href="assets/admin.css"></head>
<body class="admin-body"><main class="admin-main" id="admin-main">
<p><a href="editor-access.php">Redaktionsarbeitsplatz</a></p>
<?php
}

function shellEnd(): void
{
    echo '</main></body></html>';
}
