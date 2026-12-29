<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/core/app/split-runtime.php';
require_once dirname(__DIR__) . '/core/app/split-image-edit.php';

try {
    splitSecurityHeaders(true);
    $site = splitSiteInstance();
    $user = splitCurrentUser();
    if ($user === null) {
        redirect('login.php');
    }
    if ($user['role_key'] !== 'admin') {
        http_response_code(403);
        exit;
    }
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if (!in_array($method, ['GET','POST'], true)) {
        http_response_code(405);
        header('Allow: GET, POST');
        exit;
    }
    $input = $method === 'POST' ? $_POST : $_GET;
    $defaults = splitImageEditDefaults();
    $keys = $method === 'POST' ? ['csrf','media_id','file','expected_checksum','action','confirm', ...array_keys($defaults)] : ['media_id','file'];
    if (array_diff(array_keys($input), $keys) !== [] || $_FILES !== []
        || !is_string($input['media_id'] ?? null) || !is_string($input['file'] ?? null)) {
        throw new InvalidArgumentException('Ungültige Bildbearbeitungsanfrage.');
    }
    if ($method === 'POST') {
        checkCsrf();
        if ($_GET !== [] || !in_array($input['action'] ?? null, ['preview','save'], true)
            || !is_string($input['expected_checksum'] ?? null)
            || preg_match('/\A[a-f0-9]{64}\z/D', $input['expected_checksum']) !== 1) {
            throw new InvalidArgumentException('Ungültige Bildbearbeitungsanfrage.');
        }
        if ($input['action'] === 'save' && ($input['confirm'] ?? null) !== '1') {
            throw new InvalidArgumentException('Bitte die neue, ungeprüfte Bildkopie ausdrücklich bestätigen.');
        }
    }
    $database = splitContentDatabase();
    $mediaId = $input['media_id'];
    $index = $input['file'];
    $source = splitImageEditSource($database, $site, $mediaId, $index);
    $file = $source['file'];
    if ($method === 'POST') {
        if (!hash_equals($file['sha256'], $input['expected_checksum'])) {
            throw new InvalidArgumentException('Die Originaldatei wurde geändert. Bitte neu laden.');
        }
        $operations = splitImageEditOperations(array_intersect_key($input, $defaults));
        if ($input['action'] === 'save') {
            $derived = splitSaveImageEdit($database, $site, $source, $operations, $user['user_id']);
            // No current content assignment, metadata review or public permission is changed.
            splitHtmlStart($site, 'Bildbearbeitung gespeichert', true);
            echo '<h1>Bildbearbeitung gespeichert</h1><p role="status">Eine neue, ungeprüfte Bildkopie wurde in der Medienbibliothek angelegt. Das Original und seine Veröffentlichungen bleiben unverändert.</p>'
                . '<p><a href="admin-media.php?selected=' . h($derived) . '">Neue Bildkopie prüfen</a> · '
                . '<a href="admin-media.php?asset=' . h($derived) . '&amp;file=0" target="_blank" rel="noopener">Bearbeitete Datei ansehen</a> · '
                . '<a href="admin-media.php?selected=' . h($mediaId) . '">Zurück zum Original</a></p>';
            splitHtmlEnd('', true);
            exit;
        }
        $bytes = splitReadVerifiedMediaFile(splitRuntimeRoot(), $file);
        // Preview alone performs no writes; a browser cannot expose this admin-only no-store image as a public medium.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $result = splitImageEditRender($bytes, $file['mime_type'], $operations);
        header("Content-Security-Policy: default-src 'none'; sandbox");
        header('Referrer-Policy: no-referrer');
        header('Content-Type: ' . $result['mime_type']);
        header('Content-Length: ' . strlen($result['bytes']));
        echo $result['bytes'];
        exit;
    }
    $bytes = splitReadVerifiedMediaFile(splitRuntimeRoot(), $file);
    [$width, $height] = splitImageEditDimensions($bytes, $file['mime_type']);
    unset($bytes);
    $title = (string) ($source['metadata']['title'] ?? basename($file['path']));
    splitHtmlStart($site, 'Bild bearbeiten', true);
    echo '<h1>Bild bearbeiten</h1><p><a href="admin-media.php?selected=' . h($mediaId) . '">Zurück zur Medienbibliothek</a></p>'
        . '<div class="cms-media-dialog-layout"><aside class="cms-media-preview-column"><section class="cms-media-large-preview">'
        . '<h2>Unverändertes Original</h2><img src="' . h('admin-media.php?' . http_build_query(['asset'=>$mediaId,'file'=>$index,'thumbnail'=>'1']))
        . '" alt="' . h((string) ($source['metadata']['alt_text'] ?? '')) . '"><p>' . h($title) . ' · '
        . $width . ' × ' . $height . ' Pixel</p><p><a href="' . h('admin-media.php?' . http_build_query(['asset'=>$mediaId,'file'=>$index]))
        . '" target="_blank" rel="noopener">Original separat ansehen</a></p><p>Urheber: '
        . h((string) ($source['metadata']['creator'] ?? 'unbekannt')) . '<br>Lizenz: '
        . h((string) ($source['metadata']['license'] ?? 'unbekannt')) . '<br>Rechtestatus: '
        . h($source['metadata']['rights_status']) . '</p></section></aside><div class="cms-media-main-column"><section class="admin-card">'
        . '<h2>Nicht-destruktive Bearbeitung</h2><p>Vorschau öffnet die bearbeitete Datei in einem neuen Tab, ohne etwas zu speichern. '
        . 'Eine gespeicherte Bearbeitung ist eine neue, zunächst ungeprüfte Medienkopie. Urheber- und Lizenzangaben werden übernommen. '
        . 'Freigabe und Verwendung müssen separat erfolgen; die Rechte des Originals bleiben maßgeblich.</p>'
        . '<form method="post" action="admin-image-edit.php"><input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
        . '<input type="hidden" name="media_id" value="' . h($mediaId) . '"><input type="hidden" name="file" value="' . h($index) . '">'
        . '<input type="hidden" name="expected_checksum" value="' . h($file['sha256']) . '">'
        . '<fieldset><legend>1. Zuschnitt des Originals</legend><p>Prozentualer Randabzug vor der Drehung, 0 bedeutet kein Zuschnitt.</p>';
    foreach (['crop_left'=>'Links', 'crop_top'=>'Oben', 'crop_right'=>'Rechts', 'crop_bottom'=>'Unten'] as $name=>$label) {
        echo '<label>' . h($label) . ' (%) <input type="number" name="' . h($name) . '" min="0" max="45" step="1" value="0" required></label> ';
    }
    echo '</fieldset><fieldset><legend>2. Drehen und Farbe</legend><label>Drehung im Uhrzeigersinn <select name="rotate">'
        . '<option value="0">Nicht drehen</option><option value="90">90° rechts</option><option value="180">180°</option>'
        . '<option value="270">90° links</option></select></label>';
    foreach (['brightness'=>'Helligkeit', 'contrast'=>'Kontrast'] as $name=>$label) {
        echo '<label>' . h($label) . ' (−50 bis +50) <input type="number" name="' . h($name)
            . '" min="-50" max="50" step="1" value="0" required></label> ';
    }
    echo '</fieldset><fieldset><legend>3. Ausgabegröße</legend><label>Längste Kante <select name="max_edge"><option value="0">Unveränderte Größe</option>';
    foreach ([320,640,1280,1920,2560,4096] as $edge) {
        echo '<option value="' . $edge . '">' . $edge . ' Pixel maximal</option>';
    }
    echo '</select></label><p>Es wird nicht hochskaliert. JPEG bleibt JPEG; PNG und WebP werden als PNG mit Transparenz ausgegeben.</p></fieldset>'
        . '<button type="submit" name="action" value="preview" formtarget="_blank">Private Vorschau öffnen</button>'
        . '<p><label><input type="checkbox" name="confirm" value="1"> Neue ungeprüfte Bildkopie speichern; Original unverändert lassen</label></p>'
        . '<button type="submit" name="action" value="save">Als neue Bildkopie speichern</button></form></section></div></div>';
    splitHtmlEnd('', true);
} catch (InvalidArgumentException $error) {
    http_response_code(400);
    echo '<p role="alert">' . h($error->getMessage()) . '</p><p><a href="admin-media.php">Zurück zur Medienbibliothek</a></p>';
} catch (Throwable $error) {
    splitHttpError($error);
}
