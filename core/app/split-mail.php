<?php
declare(strict_types=1);
require_once __DIR__ . '/split-rights-requests.php';

/** The deployment operator configures a local MTA and authorized sender. No credentials enter CMS or Git. */
function splitMailAddress(mixed $value): string
{
    if (!is_string($value) || strlen($value) > 254 || !preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9._+\-]*@[a-zA-Z0-9][a-zA-Z0-9.\-]*\z/D', $value)
        || !filter_var($value, FILTER_VALIDATE_EMAIL)) {
        throw new InvalidArgumentException('Bitte genau eine gültige E-Mail-Adresse ohne Anzeigenamen angeben.');
    }
    return $value;
}
function splitMailConfig(): ?array
{
    $path = splitRuntimeRoot() . '/private/state/mail-config.json';
    if (!file_exists($path) && !is_link($path)) return null;
    if (is_link($path) || !is_file($path) || !is_readable($path) || filesize($path) > 4096) {
        throw new SplitRuntimeException('Die private E-Mail-Konfiguration ist nicht lesbar.');
    }
    $data = json_decode((string) file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
    if (!is_array($data) || array_diff(array_keys($data), ['schema','transport','enabled','verified_delivery','from','test_recipient']) !== []
        || ($data['schema'] ?? null) !== 1 || ($data['transport'] ?? null) !== 'php_mail'
        || !is_bool($data['enabled'] ?? null) || !is_bool($data['verified_delivery'] ?? null)) {
        throw new SplitRuntimeException('Die private E-Mail-Konfiguration ist ungültig.');
    }
    $from = splitMailAddress($data['from'] ?? null);
    $base = splitSiteConfig()['public_base_url'] ?? '';
    $host = strtolower((string) parse_url($base, PHP_URL_HOST));
    if (!is_string($base) || !filter_var($base, FILTER_VALIDATE_URL) || parse_url($base, PHP_URL_SCHEME) !== 'https'
        || parse_url($base, PHP_URL_USER) !== null || parse_url($base, PHP_URL_PASS) !== null
        || parse_url($base, PHP_URL_QUERY) !== null || parse_url($base, PHP_URL_FRAGMENT) !== null
        || !in_array(parse_url($base, PHP_URL_PATH), [null,'','/'], true)
        || strtolower(substr($from, strrpos($from, '@') + 1)) !== preg_replace('/\Awww\./', '', $host)) {
        throw new SplitRuntimeException('Absenderdomain und festgelegte öffentliche HTTPS-Website stimmen nicht überein.');
    }
    return $data + ['base_url'=>rtrim($base,'/')];
}
function splitMailText(mixed $value, int $max, bool $header = false): string
{
    if (!is_string($value) || trim($value) === '' || strlen($value) > $max || !mb_check_encoding($value,'UTF-8')
        || preg_match($header ? '/[\x00-\x1f\x7f]/' : '/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $value)) {
        throw new InvalidArgumentException('Der E-Mail-Text ist ungültig.');
    }
    return str_replace(["\r\n", "\r"], "\n", trim($value));
}
function splitMailDraft(array $config, int $id, string $kind): array
{
    if (!$config['enabled']) throw new InvalidArgumentException('Der E-Mail-Dienst ist deaktiviert.');
    if ($kind === 'test' && $id === 0) {
        $to = splitMailAddress($config['test_recipient'] ?? null);
        $draft = ['key'=>'test:' . hash('sha256',$config['from'] . "\0" . $to), 'id'=>0,'kind'=>$kind,
            'to'=>$to,'subject'=>splitSiteConfig()['site_name'] . ' – Versandtest','body'=>'Dies ist eine Testnachricht aus dem ' . splitSiteConfig()['site_name'] . '-CMS.', 'revision'=>'test'];
    } else {
        $testKey = 'test:' . hash('sha256', $config['from'] . "\0" . splitMailAddress($config['test_recipient'] ?? null));
        if (!$config['verified_delivery'] || (splitMailStatus(splitMailDatabase(false), $testKey)['status'] ?? '') !== 'accepted') {
            throw new InvalidArgumentException('Zuerst die tatsächliche Zustellung der Testmail und Absenderauthentifizierung prüfen.');
        }
        $entry = null;
        foreach ((splitRightsRead()['requests'] ?? []) as $candidate) if ($candidate['id'] === $id) { $entry = $candidate; break; }
        if (!is_array($entry)) throw new InvalidArgumentException('Rechteanfrage nicht gefunden.');
        $to = splitMailAddress($entry['contact_reference'] ?? null);
        $title = splitMailText($entry['subject'], 500, true);
        $siteName = splitMailText(splitSiteConfig()['site_name'], 500, true);
        $url = $config['base_url'] . '/';
        $contentId = $entry['linked_content_id'] ?? '';
        $slug = $entry['article_slug'] ?? '';
        $pages = $contentId !== '' ? splitPublishedPages(contentIds: [$contentId]) : ($slug !== '' ? splitPublishedPages(slug: $slug) : []);
        if (count($pages) === 1 && is_string($pages[0]['slug'] ?? null)) $url .= 'index.php?seite=' . rawurlencode($pages[0]['slug']);
        if ($kind === 'request' && $entry['status'] === 'pending' && ($entry['request_sent_date'] ?? '') === '') {
            $subject = ($entry['request_subject'] ?? '') !== '' ? $entry['request_subject'] : 'Anfrage zur Nutzung: ' . $title;
            $body = splitMailText($entry['request_draft'] ?? '', 16000);
        } elseif ($kind === 'thanks' && $entry['status'] === 'confirmed' && $entry['confirmation'] !== ''
            && $entry['confirmation_date'] !== '' && $entry['scope'] !== '') {
            if (count($pages) !== 1 || !is_string($pages[0]['slug'] ?? null)) {
                throw new InvalidArgumentException('Für die Dankesmail muss der veröffentlichte Beitrag eindeutig zugeordnet sein.');
            }
            $subject = ($entry['thanks_subject'] ?? '') !== '' ? $entry['thanks_subject'] : 'Vielen Dank für Ihre Freigabe: ' . $title;
            $body = "Guten Tag,\n\nherzlichen Dank für Ihre Erlaubnis zur Nutzung von „" . $title . "“. Wir freuen uns sehr über Ihre Unterstützung und berücksichtigen selbstverständlich den vereinbarten Nutzungsumfang und die Quellen- und Urhebernennung.\n\nWebsite: " . $url . "\n\nMit freundlichen Grüßen\nDie Redaktion von " . $siteName;
            if (($entry['thanks_draft'] ?? '') !== '') {
                $body = $entry['thanks_draft'];
                if (preg_match('~(?:\A|\s)' . preg_quote($url, '~') . '(?:\s|\z)~u', $body) !== 1) {
                    throw new InvalidArgumentException('Der gespeicherte Dankesmail-Entwurf muss den aktuellen öffentlichen Beitragslink enthalten.');
                }
            }
        } else throw new InvalidArgumentException('Für diesen Status ist kein Versand vorgesehen.');
        // Each rights request is the grant record. Editing notes, text or email does not reset send protection.
        $draft = ['key'=>'rights:' . $id . ':' . $kind,'id'=>$id,'kind'=>$kind,'to'=>$to,'subject'=>$subject,'body'=>$body,'revision'=>splitRightsRevision($entry)];
    }
    $draft['from'] = splitMailAddress($config['from']);
    $draft['subject'] = splitMailText($draft['subject'], 1000, true);
    $draft['body'] = splitMailText($draft['body'], 20000);
    $draft['review_hash'] = hash('sha256', json_encode($draft, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    return $draft;
}
function splitMailDatabase(bool $create): ?PDO
{
    $path = splitRuntimeRoot() . '/private/state/mail-outbox.sqlite';
    if (is_link($path) || (file_exists($path) && !is_file($path))) throw new SplitRuntimeException('Das private Versandprotokoll ist ungültig.');
    if (!file_exists($path)) {
        // Any historical send audit means the missing outbox cannot safely be recreated.
        $q = splitCmsDatabase()->prepare("SELECT 1 FROM cms_audit_events WHERE site_id=? AND action='mail.send_requested' LIMIT 1");
        $q->execute([splitSiteConfig()['site_id']]);
        if ($q->fetchColumn() !== false) throw new SplitRuntimeException('Versandprotokoll fehlt; Versand gesperrt.');
        if (!$create) return null;
    }
    $mask=umask(0077);
    try {
        $db=new PDO('sqlite:' . $path,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
        $db->exec('PRAGMA busy_timeout=5000');
        if ($create) $db->exec("CREATE TABLE IF NOT EXISTS mail_attempts (site_id TEXT NOT NULL, send_key TEXT NOT NULL, actor_id TEXT NOT NULL, message_hash TEXT NOT NULL, status TEXT NOT NULL CHECK(status IN ('indeterminate','accepted','rejected')), attempted_at TEXT NOT NULL, result_at TEXT, PRIMARY KEY(site_id,send_key)) WITHOUT ROWID");
        return $db;
    } finally { umask($mask); }
}
function splitMailStatus(?PDO $db, string $key): ?array
{
    if ($db === null) return null;
    $q=$db->prepare('SELECT status,attempted_at,result_at FROM mail_attempts WHERE site_id=? AND send_key=?');
    $q->execute([splitSiteConfig()['site_id'],$key]);
    $row=$q->fetch(); return is_array($row)?$row:null;
}
function splitMailTransport(array $draft): bool
{
    $from=splitMailAddress($draft['from']); $to=splitMailAddress($draft['to']);
    $subject=splitMailText($draft['subject'],1000,true);
    $body=splitMailText($draft['body'],20000);
    if (!function_exists('mail')) return false;
    $encoded=mb_encode_mimeheader($subject,'UTF-8','B',"\r\n");
    // Strict sender whitelist excludes shell and header metacharacters. Never use request-supplied headers or parameters.
    return @mail($to,$encoded,chunk_split(base64_encode($body),76,"\r\n"),['From'=>$from,'MIME-Version'=>'1.0','Content-Type'=>'text/plain; charset=UTF-8','Content-Transfer-Encoding'=>'base64'],'-f'.$from);
}
function splitMailSend(int $id,string $kind,string $reviewHash,string $actorId,?callable $transport=null): string
{
    $siteId=splitSiteConfig()['site_id']; $cms=splitCmsDatabase(); splitAssertAdminActor($cms,$siteId,$actorId);
    $config=splitMailConfig(); if ($config===null) throw new InvalidArgumentException('Kein Versand konfiguriert.');
    $draft=splitMailDraft($config,$id,$kind);
    if (!hash_equals($draft['review_hash'],$reviewHash)) throw new InvalidArgumentException('Die Vorschau hat sich geändert. Bitte nochmals prüfen.');
    $db=splitMailDatabase(true); if ($db===null) throw new SplitRuntimeException('Versandprotokoll fehlt.');
    $db->exec('BEGIN IMMEDIATE');
    try {
        if (splitMailStatus($db,$draft['key'])!==null) throw new InvalidArgumentException('Dieser Versand wurde bereits versucht; kein erneuter Versand.');
        $now=gmdate('Y-m-d\TH:i:s\Z');
        $db->prepare("INSERT INTO mail_attempts VALUES (?,?,?,?,'indeterminate',?,NULL)")->execute([$siteId,$draft['key'],$actorId,$reviewHash,$now]);
        splitRecordAudit($cms,$siteId,$actorId,'mail.send_requested','rights_request',(string)$id,['kind'=>$kind],$now);
        $db->exec('COMMIT');
    } catch(Throwable $e){$db->exec('ROLLBACK');throw $e;}
    try { $accepted=($transport ?? 'splitMailTransport')($draft) === true; } catch(Throwable) { return 'indeterminate'; }
    $status=$accepted?'accepted':'rejected'; $now=gmdate('Y-m-d\TH:i:s\Z');
    $db->prepare('UPDATE mail_attempts SET status=?,result_at=? WHERE site_id=? AND send_key=?')->execute([$status,$now,$siteId,$draft['key']]);
    splitRecordAudit($cms,$siteId,$actorId,'mail.send_'.$status,'rights_request',(string)$id,['kind'=>$kind],$now);
    return $status;
}