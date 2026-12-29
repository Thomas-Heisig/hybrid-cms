<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/core/app/split-login-identity.php';
function loginIdentityExpect(bool $ok, string $reason): void { if (!$ok) throw new RuntimeException($reason); }
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE cms_users (site_id TEXT, user_id TEXT, login_name TEXT, display_name TEXT, password_hash TEXT, status TEXT, UNIQUE(site_id,login_name))');
$add = $db->prepare('INSERT INTO cms_users VALUES (?,?,?,?,?,?)');
$add->execute(['site','lower','sample.user','Lower','fixture-lower','active']);
$add->execute(['site','mixed','Old.User','Legacy','fixture-mixed','active']);
$add->execute(['site','collision1','Case','Collision Upper','fixture-upper','active']);
$add->execute(['site','collision2','case','Collision Lower','fixture-disabled','disabled']);
$add->execute(['site','disabled','Disabled','Disabled','fixture-disabled','disabled']);
$add->execute(['other','other','Sample.User','Other','fixture-other','active']);
$find = static fn(string $name, string $site='site'): ?array => splitFindLoginUser($db, $site, splitLoginIdentity($name));
foreach (['sample.user','Sample.User','SAMPLE.USER',' sample.user '] as $name) loginIdentityExpect($find($name)['user_id']==='lower','canonical login failed');
foreach (['Old.User','OLD.USER','old.user'] as $name) loginIdentityExpect($find($name)['user_id']==='mixed','legacy name not preserved');
loginIdentityExpect($find('Case')['user_id']==='collision1','exact identity must take precedence');
loginIdentityExpect($find('case')===null && $find('CASE')===null,'inactive exact name / ambiguous fallback must deny');
loginIdentityExpect($find('Disabled')===null && $find('DISABLED')===null,'inactive user not allowed');
loginIdentityExpect($find('Sample.User','other')['user_id']==='other' && $find('Sample.User','third')===null,'site isolation failed');
$add->execute(['site','collision3','Twice','Distinct 1','fixture1','active']);$add->execute(['site','collision4','twice','Distinct 2','fixture2','active']);
loginIdentityExpect($find('TWICE')===null && $find('twice')['user_id']==='collision4' && $find('Twice')['user_id']==='collision3','active duplicate fallback must deny; exact retains identity');
foreach (['','ä','a@b','a b',str_repeat('a',65),['username']] as $invalid) loginIdentityExpect(splitLoginIdentity($invalid)===null,'malformed name accepted');
loginIdentityExpect($db->query('SELECT COUNT(*) FROM cms_users')->fetchColumn()===8,'lookup unexpectedly changed state');
echo "Login identity: existing lower/mixed names, exact/ambiguous/inactive behavior, site isolation and input validation passed.\n";
