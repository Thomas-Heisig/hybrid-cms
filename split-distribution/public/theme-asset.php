<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-runtime.php';

try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        http_response_code(405);
        header('Allow: GET');
        exit;
    }
    $name = $_GET['name'] ?? null;
    if (!is_string($name) || ($path = splitThemeSiteAssetPath($name)) === null) {
        http_response_code(404);
        exit;
    }
    $reference = 'siteasset:' . $name;
    $catalog = splitThemeCatalog();
    $selected = false;
    foreach (splitThemeSettings() as $id => $settings) {
        $settings = splitThemeLayeredOverrides($catalog[$id], $settings);
        foreach ($settings as $key => $value) {
            if (($catalog[$id]['config_schema'][$key]['type'] ?? null) === 'media' && $value === $reference) {
                $selected = true;
                break 2;
            }
        }
    }
    if (isset($_GET['theme_profile'], $_GET['theme_preview'])) {
        $preview = splitThemePreview();
        $theme = $catalog[$preview['id']] ?? null;
        $profile = $theme['child_templates'][$preview['profile'] ?? ''] ?? null;
        foreach (($profile['defaults'] ?? []) as $key => $value) {
            if (($theme['config_schema'][$key]['type'] ?? null) === 'media' && $value === $reference) {
                $selected = true;
                break;
            }
        }
    }
    if (!$selected) {
        http_response_code(404);
        exit;
    }
    $bytes = file_get_contents($path, false, null, 0, SPLIT_PUBLIC_MEDIA_LIMIT + 1);
    if ($bytes === false || strlen($bytes) < 1 || strlen($bytes) > SPLIT_PUBLIC_MEDIA_LIMIT) {
        throw new SplitRuntimeException('Die Website-Bilddatei ist nicht lesbar oder zu groß.');
    }
    $info = @getimagesizefromstring($bytes);
    $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
    $allowed = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
    $extension = pathinfo($name, PATHINFO_EXTENSION);
    if (!is_array($info) || $mime !== $allowed[$extension] || ($info['mime'] ?? null) !== $mime
        || ($info[0] ?? 0) < 1 || ($info[1] ?? 0) < 1 || $info[0] > 8000 || $info[1] > 8000
        || $info[0] * $info[1] > 20000000) {
        throw new SplitRuntimeException('Die Website-Bilddatei hat einen ungültigen Typ oder ungültige Abmessungen.');
    }
    $image = @imagecreatefromstring($bytes);
    if (!$image instanceof GdImage) {
        throw new SplitRuntimeException('Die Website-Bilddatei konnte nicht verarbeitet werden.');
    }
    ob_start();
    try {
        if (!imagepng($image, null, 6) || !is_string($output = ob_get_contents())) {
            throw new SplitRuntimeException('Die Website-Bilddatei konnte nicht ausgegeben werden.');
        }
    } finally {
        ob_end_clean();
        imagedestroy($image);
    }
    header("Content-Security-Policy: default-src 'none'; sandbox");
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header('Cache-Control: no-store');
    header('Content-Type: image/png');
    header('Content-Length: ' . strlen($output));
    echo $output;
} catch (Throwable $error) {
    splitHttpError($error);
}
