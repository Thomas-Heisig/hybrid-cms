<?php
declare(strict_types=1);

/** A strictly opt-in, first-ever owner registration. No general account recovery. */
const SPLIT_OWNER_BOOTSTRAP_MAX_SECONDS = 1800;
const SPLIT_OWNER_BOOTSTRAP_MAX_ATTEMPTS = 12;
const SPLIT_OWNER_BOOTSTRAP_ATTEMPT = 'auth.owner_bootstrap_attempt';
const SPLIT_OWNER_BOOTSTRAP_COMPLETE = 'auth.owner_bootstrap_complete';

function splitOwnerBootstrapHttps(): bool
{
    $flag = $_SERVER['HTTPS'] ?? '';
    return is_string($flag) && in_array(strtolower($flag), ['on','1'], true);
}

/** Read only a regular, privately provisioned token-hash document for this installation. */
function splitOwnerBootstrapConfig(string $siteId, int $now): ?array
{
    $root = splitRuntimeRoot();
    $private = $root . DIRECTORY_SEPARATOR . 'private';
    $dir = $private . DIRECTORY_SEPARATOR . 'config';
    $path = $dir . DIRECTORY_SEPARATOR . 'owner-bootstrap.json';
    if (!is_dir($private) || is_link($private) || !is_dir($dir) || is_link($dir)
        || !is_file($path) || is_link($path) || !is_readable($path)) {
        return null;
    }
    $resolved = realpath($path);
    $expected = $root . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'owner-bootstrap.json';
    if ($resolved === false || (PHP_OS_FAMILY === 'Windows' ? strcasecmp($resolved,$expected) !== 0 : $resolved !== $expected)) {
        return null;
    }
    if (PHP_OS_FAMILY !== 'Windows') {
        $mode = fileperms($path);
        $dirMode = fileperms($dir);
        if ($mode === false || ($mode & 0077) !== 0 || $dirMode === false || ($dirMode & 0022) !== 0) {
            return null;
        }
    }
    $raw = file_get_contents($path, false, null, 0, 2049);
    if ($raw === false || strlen($raw) > 2048) return null;
    try { $cfg = json_decode($raw, true, 8, JSON_THROW_ON_ERROR); }
    catch (JsonException) { return null; }
    $keys = ['schema','site_id','provision_id','token_sha256','issued_at','expires_at'];
    if (!is_array($cfg) || array_diff(array_keys($cfg),$keys) !== [] || array_diff($keys,array_keys($cfg)) !== []
        || $cfg['schema'] !== 1 || $cfg['site_id'] !== $siteId
        || !is_string($cfg['provision_id']) || preg_match('/\A[a-f0-9]{32}\z/D',$cfg['provision_id']) !== 1
        || !is_string($cfg['token_sha256']) || preg_match('/\A[a-f0-9]{64}\z/D',$cfg['token_sha256']) !== 1
        || !is_int($cfg['issued_at']) || !is_int($cfg['expires_at']) || $cfg['issued_at'] < 0
        || $cfg['issued_at'] > $now || $cfg['expires_at'] <= $now
        || $cfg['expires_at'] <= $cfg['issued_at'] || $cfg['expires_at'] - $cfg['issued_at'] > SPLIT_OWNER_BOOTSTRAP_MAX_SECONDS) {
        return null;
    }
    return $cfg;
}

/** Never re-enable bootstrap for an instance with an account, role assignment or prior audit history. */
function splitOwnerBootstrapFresh(PDO $db, string $siteId): bool
{
    if ((int)$db->query('SELECT COUNT(*) FROM cms_users')->fetchColumn() !== 0
        || (int)$db->query('SELECT COUNT(*) FROM cms_user_roles')->fetchColumn() !== 0) return false;
    $q = $db->prepare('SELECT COUNT(*) FROM cms_audit_events WHERE site_id <> :site OR action <> :attempt');
    $q->execute(['site'=>$siteId,'attempt'=>SPLIT_OWNER_BOOTSTRAP_ATTEMPT]);
    $count = (int)$q->fetchColumn(); $q->closeCursor();
    if ($count !== 0) return false;
    $q = $db->prepare("SELECT COUNT(*) FROM cms_roles WHERE site_id=:site AND role_key='admin'");
    $q->execute(['site'=>$siteId]);$count=(int)$q->fetchColumn();$q->closeCursor();
    return $count === 1;
}

function splitOwnerBootstrapValidateFields(mixed $token,mixed $login,mixed $name,mixed $password,mixed $confirmation): bool
{
    return is_string($token) && preg_match('/\A[a-f0-9]{64}\z/D',$token) === 1
        && splitOwnerAccountFieldsValid($login,$name,$password,$confirmation);
}

function splitOwnerAccountFieldsValid(mixed $login,mixed $name,mixed $password,mixed $confirmation): bool
{
    return is_string($login) && preg_match('/\A[a-zA-Z0-9._-]{1,64}\z/D',$login) === 1
        && is_string($name) && trim($name) !== '' && strlen($name) <= 120 && mb_check_encoding($name,'UTF-8')
        && preg_match('/[\x00-\x1f\x7f]/',$name) !== 1
        && is_string($password) && is_string($confirmation) && hash_equals($password,$confirmation)
        && strlen($password) <= 72 && !str_contains($password,"\0") && mb_check_encoding($password,'UTF-8')
        && mb_strlen($password,'UTF-8') >= 16;
}

/** Caller must hold a fresh, authorized first-owner write transaction. */
function splitOwnerInsertFirstAdmin(PDO $db,string $siteId,string $login,string $name,string $password,string $now): string
{
    if (!splitOwnerAccountFieldsValid($login,$name,$password,$password) || !splitOwnerBootstrapFresh($db,$siteId)) {
        throw new RuntimeException('Eine erste Eigentümer-Einrichtung ist nicht verfügbar.');
    }
    $hash=password_hash($password,PASSWORD_DEFAULT);
    if (!is_string($hash)) throw new RuntimeException('Kennwort konnte nicht gehasht werden.');
    $user=bin2hex(random_bytes(16));
    $insert=$db->prepare('INSERT INTO cms_users (site_id,user_id,login_name,display_name,password_hash,status,created_at,updated_at) VALUES (:site,:id,:login,:name,:hash,\'active\',:created,:updated)');
    $insert->execute(['site'=>$siteId,'id'=>$user,'login'=>$login,'name'=>trim($name),'hash'=>$hash,'created'=>$now,'updated'=>$now]);
    $grant=$db->prepare("INSERT INTO cms_user_roles (site_id,user_id,role_key,granted_by,granted_at) VALUES (:site,:id,'admin',NULL,:created)");
    $grant->execute(['site'=>$siteId,'id'=>$user,'created'=>$now]);
    return $user;
}

/** The one-use ledger and admin/role are committed in the same SQLite write transaction.
 * No token/hash/password/IP is recorded in audit. No automatic login is established. */
function splitOwnerBootstrapConsume(PDO $db,string $siteId,string $expectedProvision,string $token,string $login,string $name,string $password,string $confirmation): string
{
    // Defense in depth: no other caller may turn this helper into a reset/account-creation path.
    if (!splitOwnerBootstrapHttps() || !splitOwnerBootstrapValidateFields($token,$login,$name,$password,$confirmation)) return 'denied';
    $db->exec('BEGIN IMMEDIATE');
    try {
        $cfg = splitOwnerBootstrapConfig($siteId,time());
        if ($cfg === null || !hash_equals($cfg['provision_id'],$expectedProvision) || !splitOwnerBootstrapFresh($db,$siteId)) {
            $db->exec('ROLLBACK'); return 'unavailable';
        }
        $q = $db->prepare('SELECT COUNT(*) FROM cms_audit_events WHERE site_id=:site AND action=:action AND object_id=:provision');
        $q->execute(['site'=>$siteId,'action'=>SPLIT_OWNER_BOOTSTRAP_ATTEMPT,'provision'=>$cfg['provision_id']]);
        $attempts=(int)$q->fetchColumn();$q->closeCursor();
        if ($attempts >= SPLIT_OWNER_BOOTSTRAP_MAX_ATTEMPTS) {
            $db->exec('ROLLBACK'); return 'limited';
        }
        $now = gmdate('Y-m-d\TH:i:s\Z');
        splitRecordAudit($db,$siteId,null,SPLIT_OWNER_BOOTSTRAP_ATTEMPT,'bootstrap',$cfg['provision_id'],[],$now);
        if (!hash_equals($cfg['token_sha256'],hash('sha256',$token))) {
            $db->exec('COMMIT'); return 'denied';
        }
        $user=splitOwnerInsertFirstAdmin($db,$siteId,$login,$name,$password,$now);
        splitRecordAudit($db,$siteId,$user,SPLIT_OWNER_BOOTSTRAP_COMPLETE,'user',$user,[],$now);
        $db->exec('COMMIT'); return 'created';
    } catch (Throwable $error) {
        try {$db->exec('ROLLBACK');} catch (Throwable) {}
        throw $error;
    }
}
