<?php
declare(strict_types=1);

namespace HybridCms\EditorialAccess;

use InvalidArgumentException;
use RuntimeException;
use Throwable;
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
            ['at','actor','role','action','reference','account','draft_id','version_id','fingerprint']) !== []
        || !is_string($event['at'] ?? null) || strtotime($event['at']) === false
        || !is_string($event['actor'] ?? null) || preg_match('/\A[a-z][a-z0-9._-]{1,39}\z/D', $event['actor']) !== 1
        || !in_array($event['role'] ?? null, ['owner', ...ROLES], true)
        || !in_array($event['action'] ?? null, ['enabled','account_created','account_role_changed',
            'account_disabled','account_password_reset','proposal_draft_saved','proposal_draft_reconciled',
            'pending_dismissed','login_limits_reset'], true)
        || !is_string($event['reference'] ?? null) || preg_match('/\A[a-z0-9][a-z0-9._-]{0,99}\z/D', $event['reference']) !== 1
        || !array_key_exists('account', $event) || ($event['account'] !== null && !validId($event['account']))
        || !nonnegative($event['draft_id'] ?? null) || !nonnegative($event['version_id'] ?? null)
        || !array_key_exists('fingerprint',$event)) {
        throw new EditorialAccessException('Das lokale Änderungsprotokoll ist ungültig.');
    }
    $draft = in_array($event['action'],['proposal_draft_saved','proposal_draft_reconciled'],true);
    if ($draft !== ($event['draft_id'] > 0 && $event['version_id'] > 0)
        || ($draft ? (!is_string($event['fingerprint']) || preg_match('/\A[a-f0-9]{64}\z/D',$event['fingerprint']) !== 1)
            : $event['fingerprint'] !== null)
        || (!$draft && ($event['draft_id'] !== 0 || $event['version_id'] !== 0 || $event['account'] !== null))
        || ($event['role'] === 'owner' && $event['account'] !== null)
        || ($event['role'] !== 'owner' && (!$draft || $event['role'] !== 'editor' || $event['account'] === null))) {
        throw new EditorialAccessException('Das lokale Änderungsprotokoll ist ungültig.');
    }
}

function validatePending(mixed $pending): void
{
    if ($pending === null) {
        return;
    }
    if (!is_array($pending) || array_diff(array_keys($pending),
            ['id','at','actor','role','account','slug','fingerprint','baseline']) !== []
        || !validId($pending['id'] ?? null) || !is_string($pending['at'] ?? null) || strtotime($pending['at']) === false
        || !is_string($pending['actor'] ?? null) || preg_match('/\A[a-z][a-z0-9._-]{1,39}\z/D',$pending['actor']) !== 1
        || !in_array($pending['role'] ?? null,['owner','editor'],true)
        || !array_key_exists('account',$pending)
        || ($pending['role'] === 'owner' ? $pending['account'] !== null : !validId($pending['account']))
        || !is_string($pending['slug'] ?? null) || strlen($pending['slug']) > 100
        || preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D',$pending['slug']) !== 1
        || !is_string($pending['fingerprint'] ?? null) || preg_match('/\A[a-f0-9]{64}\z/D',$pending['fingerprint']) !== 1
        || !nonnegative($pending['baseline'] ?? null)) {
        throw new EditorialAccessException('Ein offener Auditbeleg ist ungültig.');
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
            'failed_window','failed_count','locked_until','pending']) !== [] || !array_key_exists('pending',$state)) {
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
    validatePending($state['pending']);
    if (count($state['events']) + activeAccountCount($state) + ($state['pending'] === null ? 0 : 1) > MAX_EVENTS) {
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
    if (count($state['events']) + activeAccountCount($state) + ($state['pending'] === null ? 0 : 1) >= MAX_EVENTS) {
        throw new EditorialAccessException('Das lokale Änderungsprotokoll ist voll; die Reserve für Kontosperren bleibt erhalten.');
    }
}

function addEvent(array &$state, string $action, string $reference, string $actor = 'admin',
    string $role = 'owner', ?string $account = null, int $draftId = 0, int $versionId = 0, ?string $fingerprint = null): void
{
    requireEventRoom($state);
    $event = ['at'=>gmdate('c'),'actor'=>$actor,'role'=>$role,'action'=>$action,
        'reference'=>$reference,'account'=>$account,'draft_id'=>$draftId,'version_id'=>$versionId,'fingerprint'=>$fingerprint];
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
            'failed_window'=>0,'failed_count'=>0,'locked_until'=>0,'pending'=>null,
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
    return ['accounts'=>$accounts, 'events'=>array_reverse(array_slice($state['events'], -100)),
        'pending'=>$state['pending'] === null ? null : array_intersect_key($state['pending'],
            array_flip(['id','at','actor','role','slug','baseline']))];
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

function updateFailures(array &$state, ?array $account, int $now, bool $countGlobal): void
{
    if ($countGlobal) {
        if ($state['failed_window'] <= $now - 300) {
            $state['failed_window'] = $now;
            $state['failed_count'] = 0;
        }
        $state['failed_count']++;
        if ($state['failed_count'] >= 25) {
            $state['locked_until'] = $now + 300;
        }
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

/** Bound expensive password verification without holding the role-state lock. Unknown traffic has its own single slot. */
function verifyBounded(string $password,string $hash,bool $known): ?bool
{
    $group = $known ? 'known' : 'unknown';
    $slots = $known ? 2 : 1;
    for ($index = 1; $index <= $slots; $index++) {
        $path = \starterPrivateFile('cms-editorial-verify-' . $group . '-' . $index . '.lock');
        $mask = umask(0077);
        try {
            $file = fopen($path,'c+b');
        } finally {
            umask($mask);
        }
        if ($file === false) {
            throw new EditorialAccessException('Die Anmeldeprüfung ist nicht verfügbar.');
        }
        try {
            if (flock($file,LOCK_EX | LOCK_NB)) {
                return password_verify($password,$hash);
            }
        } finally {
            fclose($file);
        }
    }
    return null;
}

function loginCandidate(array $state,string $name,int $now): array
{
    $account = findAccount($state,$name);
    $available = $account !== null && $account['active'] && $account['locked_until'] <= $now;
    return [
        'available'=>$available, 'id'=>$available ? $account['id'] : null,
        'version'=>$available ? $account['version'] : null,
        'hash'=>$available ? $account['password_hash'] : $state['dummy_hash'],
    ];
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
    $candidate = \starterLocked(LOCK_FILE, LOCK_SH, static fn(): array => loginCandidate(state(),$name,$now));
    $verified = verifyBounded($password,$candidate['hash'],$candidate['available']);
    if ($verified === null) {
        // Saturated verification slot: no password check and no failed-attempt write.
        return null;
    }
    return \starterLocked(LOCK_FILE, LOCK_EX, static function () use ($name,$candidate,$verified,$now): ?array {
        $state = state();
        $globalLocked = $state['locked_until'] > $now;
        $account = findAccount($state,$name);
        $available = $account !== null && $account['active'] && $account['locked_until'] <= $now;
        // Password verification returned outside the state lock. Recheck the
        // exact account/version/hash before accepting or changing its counters.
        $same = $candidate['available'] && $available
            && $account['id'] === $candidate['id'] && hash_equals($account['version'],$candidate['version'])
            && hash_equals($account['password_hash'],$candidate['hash']);
        if (!$same || !$verified) {
            // A flood of unknown names cannot deny every valid account indefinitely.
            // Keep individual limits and never extend a global lock from new unknown attempts.
            if (!$globalLocked || $same) {
                updateFailures($state,$same ? $account : null,$now,!$globalLocked);
                saveState($state);
            }
            return null;
        }
        $account['failures'] = 0;
        $account['locked_until'] = 0;
        $state['accounts'][$account['id']] = $account;
        saveState($state);
        return array_intersect_key($account,array_flip(['id','username','role','version']));
    });
}

function resetGlobalLoginLimit(): void
{
    \starterLocked(LOCK_FILE, LOCK_EX, static function (): void {
        $state = state();
        $state['failed_window'] = 0;
        $state['failed_count'] = 0;
        $state['locked_until'] = 0;
        addEvent($state,'login_limits_reset','global-limit');
        saveState($state);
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

function assertAcceptedEditor(StarterStorage $store,array $state,array $context): void
{
    $account = checkedSession($store,$state,time());
    if ($account === null || $account['role'] !== 'editor' || $account['id'] !== ($context['account'] ?? null)
        || $account['username'] !== ($context['actor'] ?? null)
        || !is_string($context['credential'] ?? null)
        || !hash_equals(hash('sha256',"neutral-role\0" . $account['id'] . "\0" . $account['version']),$context['credential'])) {
        throw new EditorialInputException('Die Redaktionsberechtigung ist nicht mehr gültig.');
    }
}

function snapshotFingerprint(array $snapshot): string
{
    return hash('sha256',json_encode(\HybridCms\Versions\normalizeSnapshot($snapshot),
        JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

/** Durable write-ahead intent, with no draft text or credentials, before the native write. Caller holds the account lock. */
function prepareIntent(StarterStorage $store,array &$state,array $snapshot,array $context): void
{
    if (($snapshot['status'] ?? null) !== 'draft' || ($snapshot['body_format'] ?? null) !== 'plain'
        || ($snapshot['withdraw'] ?? false) !== false) {
        throw new EditorialInputException('Nur private klassische Vorschlagsentwürfe sind erlaubt.');
    }
    if ($state['pending'] !== null) {
        throw new EditorialInputException('Ein offener Auditbeleg muss zuerst in der lokalen Administration geprüft werden.');
    }
    requireEventRoom($state);
    $baseline = 0;
    foreach ($store->editorContents() as $row) {
        $baseline = max($baseline,(int)$row['id']);
    }
    $account = ($context['mode'] ?? null) === 'neutral-role' ? $context['account'] : null;
    $state['pending'] = ['id'=>bin2hex(random_bytes(16)),'at'=>gmdate('c'),'actor'=>$context['actor'],
        'role'=>$account === null ? 'owner' : 'editor','account'=>$account,'slug'=>$snapshot['slug'],
        'fingerprint'=>snapshotFingerprint($snapshot),'baseline'=>$baseline];
    validatePending($state['pending']);
    saveState($state);
}

function firstMatchingVersion(StarterStorage $store,array $pending,int $id): ?array
{
    if ($id <= $pending['baseline'] || $store->editorPage($id) === null) {
        return null;
    }
    foreach ($store->listVersions($id) as $version) {
        if ((int)$version['version_number'] !== 1) {
            continue;
        }
        if (($version['updated_by'] ?? null) === $pending['actor']
            && ($version['snapshot']['status'] ?? null) === 'draft'
            && ($version['snapshot']['slug'] ?? null) === $pending['slug']
            && hash_equals($pending['fingerprint'],snapshotFingerprint($version['snapshot']))) {
            return $version;
        }
        return null;
    }
    return null;
}

/** Commit one receipt and clear intent atomically in the audit store; native content is a separate transaction. */
function finishIntent(StarterStorage $store,array &$state,int $id,bool $reconciled): void
{
    $pending = $state['pending'];
    $version = $pending === null ? null : firstMatchingVersion($store,$pending,$id);
    if ($version === null) {
        throw new EditorialInputException('Diese Erstfassung entspricht nicht eindeutig dem offenen Beleg.');
    }
    foreach ($state['events'] as $event) {
        if ($event['draft_id'] === $id) {
            throw new EditorialInputException('Für diesen Entwurf existiert bereits ein Auditbeleg.');
        }
    }
    $state['pending'] = null;
    addEvent($state,$reconciled ? 'proposal_draft_reconciled' : 'proposal_draft_saved',
        $pending['slug'],$pending['actor'],$pending['role'],$pending['account'],$id,(int)$version['id'],$pending['fingerprint']);
    saveState($state);
}

/** Save a single private draft under a durable intent. Unresolved intents block further accepts until owner recovery. */
function saveWithAudit(StarterStorage $store,array $context,array $snapshot): array
{
    return \starterLocked(LOCK_FILE, LOCK_EX, static function () use ($store,$context,$snapshot): array {
        $state = state();
        if (($context['mode'] ?? null) === 'neutral-role') {
            assertAcceptedEditor($store,$state,$context);
        } elseif (!\starterAuthenticated() || ($context['actor'] ?? null) !== 'admin') {
            throw new EditorialInputException('Die Owner-Anmeldung ist nicht mehr gültig.');
        }
        prepareIntent($store,$state,$snapshot,$context);
        try {
            $id = $store->save(0,1,$snapshot,$context['actor']);
        } catch (Throwable $error) {
            // Expected validation failure could not write a draft. An interrupted or
            // uncertain storage exception leaves the durable intent for owner review.
            if ($error instanceof \StorageValidationException) {
                try {
                    $state['pending'] = null;
                    saveState($state);
                } catch (Throwable $cleanupError) {
                    error_log('Local audit intent cleanup failed: ' . get_class($cleanupError));
                }
            }
            throw $error;
        }
        try {
            finishIntent($store,$state,$id,false);
        } catch (Throwable $error) {
            error_log('Local audit receipt pending: ' . get_class($error));
            return ['id'=>$id,'audit_ok'=>false];
        }
        return ['id'=>$id,'audit_ok'=>true];
    });
}

/** Only an explicitly authenticated owner may attest or dismiss an uncertain prior receipt. */
function recoverIntent(StarterStorage $store,mixed $expected,string $action,mixed $draftId): void
{
    if (!validId($expected) || !in_array($action,['reconcile','dismiss'],true)) {
        throw new EditorialInputException('Ungültiger Auditbeleg.');
    }
    \starterLocked(LOCK_FILE, LOCK_EX, static function () use ($store,$expected,$action,$draftId): void {
        $state = state();
        $pending = $state['pending'];
        if ($pending === null || !hash_equals($pending['id'],$expected)) {
            throw new EditorialInputException('Der offene Beleg hat sich geändert. Bitte neu öffnen.');
        }
        if ($action === 'reconcile') {
            $id = filter_var($draftId,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if ($id === false) {
                throw new EditorialInputException('Bitte die native Entwurfskennung angeben.');
            }
            finishIntent($store,$state,$id,true);
        } else {
            // Never fabricate a receipt. The owner may leave any uncertain native draft
            // outside the delegated workspace, with the dismissal visibly audited.
            $state['pending'] = null;
            addEvent($state,'pending_dismissed',$pending['slug']);
            saveState($state);
        }
    });
}

/** The receipt must still match the exact first snapshot, even after native backup/restore. */
function receiptSnapshot(StarterStorage $store,array $event): ?array
{
    $id = $event['draft_id'];
    if ($store->editorPage($id) === null || !is_string($event['fingerprint'] ?? null)) {
        return null;
    }
    $version = $store->getVersion($id,$event['version_id']);
    if ($version === null || (int)($version['id'] ?? 0) !== $event['version_id']
        || (int)($version['content_id'] ?? 0) !== $id || (int)$version['version_number'] !== 1
        || ($version['updated_by'] ?? null) !== $event['actor']
        || ($version['snapshot']['status'] ?? null) !== 'draft'
        || ($version['snapshot']['slug'] ?? null) !== $event['reference']
        || !hash_equals($event['fingerprint'],snapshotFingerprint($version['snapshot']))) {
        return null;
    }
    return $version['snapshot'];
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
        in_array($event['action'],['proposal_draft_saved','proposal_draft_reconciled'],true)
        && ($fresh['role'] === 'reviewer' || $event['account'] === $fresh['id']));
    $recent = array_reverse(array_slice($events,-100));
    return array_values(array_filter($recent,static fn(array $event): bool => receiptSnapshot($store,$event) !== null));
}

function reviewSnapshot(StarterStorage $store, array $account, mixed $id): ?array
{
    $id = filter_var($id,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if ($id === false) {
        return null;
    }
    foreach (reviewEntries($store,$account) as $event) {
        if ($event['draft_id'] === $id) {
            // Revalidate the actual returned bytes, not just the preceding list.
            return receiptSnapshot($store,$event);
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
