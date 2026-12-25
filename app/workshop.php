<?php
declare(strict_types=1);

namespace HybridCms\Workshop;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

const STATE = 'workshop-inbox.json';
const LOCK = 'workshop-inbox.lock';
const MAX_FILE = 10 * 1024 * 1024;
const MAX_BYTES = 512 * 1024 * 1024;
const MAX_ENTRIES = 250;
const STATUSES = ['open'=>'Offen', 'review'=>'In Prüfung', 'done'=>'Erledigt'];
const RIGHTS = ['own'=>'Eigene Aufnahme / eigener Text', 'licensed'=>'Nutzungserlaubnis vorhanden (Nachweis angeben)', 'unknown'=>'Rechte ungeklärt – nicht veröffentlichen'];
const TYPES = ['image/jpeg'=>'jpg', 'image/png'=>'png', 'image/webp'=>'webp', 'application/pdf'=>'pdf', 'text/plain'=>'txt'];

function catalog(): ?array
{
    $file = dirname(__DIR__) . '/config/workshop-tasks.json';
    if (!is_file($file) || is_link($file)) { return null; }
    $data = \starterReadJson($file, 1024 * 1024);
    if (($data['schema'] ?? null) !== 1 || !validKey($data['page_slug'] ?? null)
        || !is_string($data['title'] ?? null) || !is_string($data['intro'] ?? null)
        || !is_array($data['tasks'] ?? null) || count($data['tasks']) > 1000) {
        throw new RuntimeException('Ungültiger Werkstattkatalog.');
    }
    $tasks = [];
    foreach ($data['tasks'] as $task) {
        if (!is_array($task) || !validKey($task['id'] ?? null) || isset($tasks[$task['id']])) {
            throw new RuntimeException('Ungültige Aufgabenkennung.');
        }
        foreach (['title','location','group','kind','source','note'] as $field) {
            if (!is_string($task[$field] ?? null) || strlen($task[$field]) > 4000) {
                throw new RuntimeException('Ungültige Aufgabenbeschreibung.');
            }
        }
        if ($task['source'] !== '' && (!filter_var($task['source'], FILTER_VALIDATE_URL) || parse_url($task['source'], PHP_URL_SCHEME) !== 'https')) {
            throw new RuntimeException('Ungültige Quellenadresse.');
        }
        $tasks[$task['id']] = $task;
    }
    $data['tasks'] = $tasks;
    return $data;
}

function validKey(mixed $value): bool
{
    return is_string($value) && strlen($value) <= 100 && preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $value) === 1;
}

function publicCatalog(): ?array
{
    $data = catalog();
    if ($data === null || \HybridCms\ArticleFeedback\resolve('classic', $data['page_slug']) === null) {
        return null;
    }
    return $data;
}

/** Never store untrusted data inside the document root, including a misconfigured hosting root. */
function privatePath(string $file): string
{
    $private = \starterPrivate();
    if (PHP_SAPI !== 'cli') {
        $root = realpath((string)($_SERVER['DOCUMENT_ROOT'] ?? ''));
        if ($root === false || $private === $root || str_starts_with($private, rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('Privater Speicher liegt im Webverzeichnis.');
        }
    }
    return \starterPrivateFile($file);
}

function state(): array
{
    $path = privatePath(STATE);
    if (!is_file($path)) { return ['schema'=>1,'enabled'=>true,'status'=>[],'entries'=>[],'recent'=>[]]; }
    $state = \starterReadJson($path, 8 * 1024 * 1024);
    if (($state['schema'] ?? null) !== 1 || !is_bool($state['enabled'] ?? null)
        || !is_array($state['status'] ?? null) || !is_array($state['entries'] ?? null)
        || !is_array($state['recent'] ?? null) || count($state['entries']) > MAX_ENTRIES) {
        throw new RuntimeException('Werkstatteingang ist ungültig.');
    }
    return $state;
}

function clean(mixed $value, int $max): string
{
    if (!is_string($value) || strlen($value) > $max || !mb_check_encoding($value,'UTF-8')
        || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/u', $value)) {
        throw new InvalidArgumentException('Bitte die vorgesehenen Felder ausfüllen.');
    }
    return trim($value);
}

function upload(mixed $file): ?array
{
    if ($file === null || (is_array($file) && ($file['error'] ?? null) === UPLOAD_ERR_NO_FILE)) { return null; }
    if (!is_array($file) || ($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null)
        || !is_uploaded_file($file['tmp_name'])) {
        throw new InvalidArgumentException('Datei konnte nicht vollständig hochgeladen werden.');
    }
    $path = $file['tmp_name'];
    $size = filesize($path);
    if (!is_int($size) || $size < 1 || $size > MAX_FILE) {
        throw new InvalidArgumentException('Erlaubt sind Dateien bis 10 MiB.');
    }
    $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
    if (!is_string($mime) || !isset(TYPES[$mime])) {
        throw new InvalidArgumentException('Erlaubt sind JPEG, PNG, WebP, PDF und Textdateien.');
    }
    if (str_starts_with($mime, 'image/')) {
        $image = @getimagesize($path);
        if (!is_array($image) || ($image['mime'] ?? null) !== $mime || $image[0] < 1 || $image[1] < 1
            || $image[0] > 16000 || $image[1] > 16000 || $image[0] * $image[1] > 80000000) {
            throw new InvalidArgumentException('Bildformat oder Abmessungen sind ungültig.');
        }
    }
    $name = clean($file['name'] ?? '', 512);
    $name = basename(str_replace('\\', '/', $name));
    return ['path'=>$path,'name'=>$name,'size'=>$size,'mime'=>$mime,'sha256'=>hash_file('sha256',$path)];
}

function submit(array $task, array $post, mixed $file): string
{
    if (($post['consent'] ?? '') !== '1') { throw new InvalidArgumentException('Bitte die Hinweise zur Übermittlung bestätigen.'); }
    $message = clean($post['message'] ?? '', 12000);
    $name = clean($post['name'] ?? '', 320);
    $email = clean($post['email'] ?? '', 254);
    $source = clean($post['source'] ?? '', 2000);
    $rights = $post['rights'] ?? 'unknown';
    if (!is_string($rights) || !isset(RIGHTS[$rights]) || ($email !== '' && !filter_var($email,FILTER_VALIDATE_EMAIL))) {
        throw new InvalidArgumentException('E-Mail oder Rechteangabe ist ungültig.');
    }
    $attachment = upload($file);
    if ($message === '' && $attachment === null) { throw new InvalidArgumentException('Bitte einen Hinweis oder eine Datei beifügen.'); }
    if ($attachment !== null && $source === '') { throw new InvalidArgumentException('Bitte Fotograf / Urheber, Datum oder Herkunft angeben; Unbekanntes als solches kennzeichnen.'); }
    $id = bin2hex(random_bytes(16));
    privatePath(LOCK);
    return \starterLocked(LOCK, LOCK_EX, static function () use ($id,$task,$message,$name,$email,$source,$rights,$attachment): string {
        $state = state();
        $now = time();
        $recent = array_values(array_filter($state['recent'], static fn($stamp): bool => is_int($stamp) && $stamp > $now-3600 && $stamp <= $now));
        $bytes = 0;
        foreach ($state['entries'] as $entry) { $bytes += (int)($entry['file']['size'] ?? 0); }
        if (!$state['enabled'] || ($state['status'][$task['id']] ?? 'open') === 'done') {
            throw new InvalidArgumentException('Diese Aufgabe nimmt derzeit keine Einsendungen an.');
        }
        if (count($recent) >= 30 || count($state['entries']) >= MAX_ENTRIES || $bytes + ($attachment['size'] ?? 0) > MAX_BYTES) {
            throw new InvalidArgumentException('Der Werkstatteingang ist ausgelastet. Bitte später erneut versuchen.');
        }
        $entry = ['id'=>$id,'received_at'=>gmdate('c',$now),'task'=>$task,'name'=>$name,'email'=>$email,'message'=>$message,'source'=>$source,'rights'=>$rights,'processed'=>false,'file'=>null];
        $destination = null;
        if ($attachment !== null) {
            $destination = privatePath('workshop-' . $id . '.upload');
            if (file_exists($destination) || !move_uploaded_file($attachment['path'],$destination)) {
                throw new RuntimeException('Datei konnte nicht gespeichert werden.');
            }
            if (!chmod($destination,0600)) { @unlink($destination); throw new RuntimeException('Datei konnte nicht geschützt werden.'); }
            unset($attachment['path']);
            $entry['file'] = $attachment;
        }
        try {
            $state['entries'][] = $entry;
            $state['recent'] = [...$recent,$now];
            \starterAtomicJson(privatePath(STATE),$state);
        } catch (Throwable $problem) {
            if ($destination !== null) { @unlink($destination); }
            throw $problem;
        }
        return $id;
    });
}

function requireOwner(): void
{
    if (!\starterAuthenticated()) { http_response_code(403); exit('Bitte zuerst als Hauptadministrator anmelden.'); }
}

function change(array $catalog, array $post): void
{
    requireOwner();
    privatePath(LOCK);
    \starterLocked(LOCK, LOCK_EX, static function () use ($catalog,$post): void {
        $state = state();
        $action = $post['action'] ?? '';
        $staged = null;
        $path = null;
        if ($action === 'settings') {
            $state['enabled'] = ($post['enabled'] ?? '') === '1';
        } elseif ($action === 'status') {
            $id = $post['task'] ?? '';
            $status = $post['status'] ?? '';
            if (!is_string($id) || !isset($catalog['tasks'][$id]) || !is_string($status) || !isset(STATUSES[$status])) {
                throw new InvalidArgumentException('Aufgabe oder Status ungültig.');
            }
            $state['status'][$id] = $status;
        } elseif ($action === 'processed' || $action === 'delete') {
            $id = $post['id'] ?? '';
            $index = entryIndex($state,$id);
            if ($action === 'processed') {
                $state['entries'][$index]['processed'] = ($post['processed'] ?? '') === '1';
            } else {
                if (($post['confirm'] ?? '') !== '1') { throw new InvalidArgumentException('Löschung bitte ausdrücklich bestätigen.'); }
                $file = $state['entries'][$index]['file'];
                $path = $file === null ? null : privatePath('workshop-' . $id . '.upload');
                if ($path !== null && is_file($path)) {
                    $staged = privatePath('workshop-delete-' . $id . '.upload');
                    if (file_exists($staged) || !rename($path,$staged)) { throw new RuntimeException('Datei konnte nicht zur Löschung vorbereitet werden.'); }
                }
                array_splice($state['entries'],$index,1);
            }
        } else {
            throw new InvalidArgumentException('Aktion ungültig.');
        }
        try { \starterAtomicJson(privatePath(STATE),$state); }
        catch (Throwable $problem) {
            if ($staged !== null && $path !== null) { rename($staged,$path); }
            throw $problem;
        }
        if ($staged !== null && !unlink($staged)) { throw new RuntimeException('Private Löschdatei konnte nicht entfernt werden.'); }
    });
}

function entryIndex(array $state, mixed $id): int
{
    if (!is_string($id) || !preg_match('/\A[a-f0-9]{32}\z/D',$id)) { throw new InvalidArgumentException('Kennung ungültig.'); }
    foreach ($state['entries'] as $index=>$entry) {
        if (($entry['id'] ?? null) === $id) { return $index; }
    }
    throw new InvalidArgumentException('Einsendung nicht gefunden.');
}

function download(string $id, string $kind): never
{
    requireOwner();
    privatePath(LOCK);
    \starterLocked(LOCK, LOCK_SH, static function () use ($id,$kind): void {
        $state = state();
        $entry = $state['entries'][entryIndex($state,$id)];
        $json = json_encode($entry, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
        $file = $entry['file'];
        $name = 'einsendung-' . $id;
        $path = null;
        if ($file !== null) {
            $path = privatePath('workshop-' . $id . '.upload');
            if (!is_file($path) || !hash_equals($file['sha256'], (string)hash_file('sha256',$path)) || !isset(TYPES[$file['mime']])) {
                throw new RuntimeException('Datei fehlt oder Prüfsumme stimmt nicht.');
            }
        }
        if ($kind === 'json') {
            header('Content-Type: application/json');
            header('Content-Disposition: attachment; filename="'.$name.'.json"');
            echo $json;
        } elseif ($kind === 'file' && $path !== null) {
            header('Content-Type: application/octet-stream');
            header('Content-Disposition: attachment; filename="'.$name.'.quarantaene"');
            readfile($path);
        } elseif ($kind === 'zip' && class_exists(\ZipArchive::class)) {
            $tmp = tempnam(\starterPrivate(),'workshop-export-');
            if ($tmp === false) { throw new RuntimeException('Export nicht verfügbar.'); }
            try {
                if (!chmod($tmp,0600)) { throw new RuntimeException('Export konnte nicht geschützt werden.'); }
                $zip = new \ZipArchive();
                if ($zip->open($tmp,\ZipArchive::OVERWRITE) !== true) { throw new RuntimeException('ZIP nicht verfügbar.'); }
                if (!$zip->addFromString('einsendung.json',$json)
                    || ($path !== null && !$zip->addFile($path,'original.' . TYPES[$file['mime']] . '.quarantaene'))
                    || !$zip->close()) { throw new RuntimeException('ZIP konnte nicht erstellt werden.'); }
                header('Content-Type: application/zip');
                header('Content-Disposition: attachment; filename="'.$name.'.zip"');
                readfile($tmp);
            } finally { @unlink($tmp); }
        } else { throw new InvalidArgumentException('Download nicht verfügbar.'); }
    });
    exit;
}

function renderIndex(array $catalog): void
{
    $state = state();
    $tasks = $catalog['tasks'];
    $done = count(array_filter($tasks, static fn(array $task): bool => ($state['status'][$task['id']] ?? 'open') === 'done'));
    echo '<section id="themenreise" class="article-body"><h2>' . \h($catalog['title']) . '</h2><p>' . \h($catalog['intro']) . '</p>';
    echo '<p><strong>' . count($tasks) . ' Aufgaben · ' . $done . ' geprüft und erledigt</strong></p>';
    $groups = [];
    foreach ($tasks as $task) { $groups[$task['group']][] = $task; }
    foreach ($groups as $group=>$items) {
        echo '<details><summary><strong>' . \h($group) . ' (' . count($items) . ')</strong></summary>';
        if (is_string($catalog['groups'][$group] ?? null)) { echo '<p>' . \h($catalog['groups'][$group]) . '</p>'; }
        echo '<ul class="public-card-grid">';
        foreach ($items as $task) {
            $status = $state['status'][$task['id']] ?? 'open';
            echo '<li><a href="workshop.php?aufgabe=' . \h($task['id']) . '"><span class="public-card-title">' . \h($task['title']) . '</span><p>' . \h($task['location']) . '</p><small>' . \h($task['id']) . ' · ' . \h(STATUSES[$status] ?? STATUSES['open']) . '</small><p>Aufgabe öffnen →</p></a></li>';
        }
        echo '</ul></details>';
    }
    echo '</section>';
}

/** Optional enhancement: a damaged intake must never make the page (or other routes) unavailable. */
function renderForPage(string $slug): void
{
    try {
        $catalog = catalog();
        if ($catalog !== null && $catalog['page_slug'] === $slug) { renderIndex($catalog); }
    } catch (Throwable $problem) {
        error_log('CMS workshop index unavailable: ' . get_class($problem));
        echo '<p class="public-empty">Die Rechercheaufgaben sind vorübergehend nicht verfügbar.</p>';
    }
}
