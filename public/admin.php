<?php
declare(strict_types=1);

require __DIR__ . '/../app/starter.php';
starter_headers(true);

function starter_action(string $action): void
{
    echo '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="action" value="' . h($action) . '">';
}

try {
    $store = starter_storage();
    session_name('STARTERCMS');
    $authenticated = starter_authenticated();
    $error = '';
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        check_csrf();
        $action = $_POST['action'] ?? '';
        if ($action === 'login' && !$authenticated) {
            [$result,$version] = $store->attemptLogin(is_string($_POST['password'] ?? null) ? $_POST['password'] : '');
            if ($result === 'limited') {
                http_response_code(429);
                $error = 'Zu viele Anmeldeversuche. Bitte später erneut versuchen.';
            } elseif ($result === 'unconfigured') {
                $error = 'Die Redaktion muss zunächst eingerichtet werden.';
            } elseif ($result === 'accepted') {
                session_regenerate_id(true);
                $_SESSION = ['admin'=>true,'last_activity'=>time(),'password_version'=>$version];
                redirect('admin.php');
            } else {
                $error = 'Anmeldung fehlgeschlagen.';
            }
        } elseif ($action === 'logout' && $authenticated) {
            $_SESSION = [];
            session_destroy();
            redirect('admin.php');
        } elseif ($action === 'save' && $authenticated) {
            try {
                $title = starter_text($_POST,'title',180);
                $slug = starter_text($_POST,'slug',100);
                $excerpt = starter_text($_POST,'excerpt',1000);
                $body = starter_text($_POST,'body',65536);
                $type = starter_text($_POST,'type',10);
                $status = starter_text($_POST,'status',10);
                $id = filter_var($_POST['id'] ?? null,FILTER_VALIDATE_INT);
                $version = filter_var($_POST['version'] ?? null,FILTER_VALIDATE_INT);
                if ($title === '' || !preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D',$slug) ||
                    !in_array($type,['page','post','project'],true) || !in_array($status,['draft','published'],true) ||
                    $id === false || $id < 0 || $version === false || $version < 1) {
                    throw new InvalidArgumentException('Bitte Titel, Adresse und Inhaltsdaten prüfen.');
                }
                $id = $store->save($id,$version,compact('title','slug','excerpt','body','type','status'));
                redirect('admin.php?bearbeiten=' . $id);
            } catch (InvalidArgumentException $problem) {
                http_response_code(422);
                $error = $problem->getMessage();
            }
        } else {
            http_response_code(403);
            $error = 'Aktion nicht erlaubt.';
        }
    }
    starter_page('Redaktion');
    echo '<h1>Redaktion</h1>';
    if ($error !== '') { echo '<p role="alert">' . h($error) . '</p>'; }
    if (!$authenticated) {
        echo '<form method="post" class="starter-form">';
        starter_action('login');
        echo '<label>Passwort<input type="password" name="password" autocomplete="current-password" maxlength="72" required></label><button>Anmelden</button></form>';
    } else {
        $filter = filter_var($_GET['bearbeiten'] ?? null,FILTER_VALIDATE_INT);
        $item = false;
        if ($filter && $filter > 0) {
            $item = $store->editorPage($filter);
        }
        $item = $item ?: ['id'=>0,'title'=>'','excerpt'=>'','body'=>'','type'=>'page','status'=>'draft','slug'=>'','version'=>1]; ?>
<form method="post" class="starter-form"><?php starter_action('logout'); ?><button>Abmelden</button></form>
<h2>Inhalte bearbeiten</h2>
<p><a href="admin.php">Neuer Entwurf</a></p>
<ul>
<?php foreach ($store->contents(false) as $row): ?>
<li><a href="admin.php?bearbeiten=<?= (int) $row['id'] ?>"><?= h($row['title']) ?></a> (<?= $row['status'] === 'published' ? 'Veröffentlicht' : 'Entwurf' ?>)</li>
<?php endforeach; ?>
</ul>
<h2><?= $item['id'] ? 'Inhalt ändern' : 'Inhalt anlegen' ?></h2>
<form method="post" class="starter-form">
<?php starter_action('save'); ?>
<input type="hidden" name="id" value="<?= (int) $item['id'] ?>">
<input type="hidden" name="version" value="<?= (int) $item['version'] ?>">
<label>Titel<input name="title" value="<?= h($item['title']) ?>" maxlength="180" required></label>
<label>Adresse (Kleinbuchstaben, Zahlen und Bindestriche)<input name="slug" value="<?= h($item['slug']) ?>" maxlength="100" pattern="[a-z0-9]+(-[a-z0-9]+)*" required <?= $item['id'] ? 'readonly' : '' ?>></label>
<label>Kurztext<textarea name="excerpt" maxlength="1000"><?= h($item['excerpt']) ?></textarea></label>
<label>Text<textarea name="body" rows="12" maxlength="65536"><?= h($item['body']) ?></textarea></label>
<label>Inhaltstyp<select name="type">
<?php foreach (['page'=>'Seite','post'=>'Beitrag','project'=>'Projekt'] as $value=>$label): ?>
<option value="<?= $value ?>" <?= $item['type']===$value ? 'selected' : '' ?>><?= $label ?></option>
<?php endforeach; ?>
</select></label>
<label>Sichtbarkeit<select name="status"><option value="draft" <?= $item['status']==='draft' ? 'selected' : '' ?>>Entwurf</option><option value="published" <?= $item['status']==='published' ? 'selected' : '' ?>>Veröffentlicht</option></select></label>
<button>Speichern</button>
</form>
<?php
    }
    starter_end();
} catch (Throwable $error) {
    starter_error($error);
}
