<?php
declare(strict_types=1);

// Router fixtures run only inside the disposable loopback test server below.
if (PHP_SAPI === 'cli-server') {
    $case = $_GET['case'] ?? '';
    if (in_array($case, ['https','numeric-https','logout-https'], true)) {
        $_SERVER['HTTPS'] = $case === 'numeric-https' ? '1' : 'on';
    } else {
        $_SERVER['HTTPS'] = '';
    }
    if ($case === 'remote') {
        $_SERVER['REMOTE_ADDR'] = '192.0.2.1';
    } elseif (in_array($case, ['public-bind','forwarded-only','invalid-tls-flag'], true)) {
        $_SERVER['SERVER_NAME'] = '0.0.0.0';
    }
    if ($case === 'invalid-tls-flag') {
        $_SERVER['HTTPS'] = 'invalid';
    }
    require_once __DIR__ . '/../app/bootstrap.php';
    startSession();
    startSession(); // Re-entering bootstrap must leave the existing session unchanged.
    if ($case === 'logout-https') {
        endSession();
        echo 'abgemeldet';
        return;
    }
    header('Content-Type: application/json');
    echo json_encode(session_get_cookie_params(), JSON_THROW_ON_ERROR);
    return;
}

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

function expectSessionTest(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/** @return array{response: string|false, status: string, cookies: list<string>} */
function sessionTestRequest(string $base, string $case): array
{
    $context = stream_context_create(['http' => [
        'ignore_errors' => true,
        'timeout' => 2,
        // Spoofed client values must not turn a non-HTTPS production request into HTTPS.
        'header' => "Host: unrelated.example\r\nForwarded: proto=https\r\nX-Forwarded-Proto: https\r\n",
    ]]);
    $response = @file_get_contents($base . $case, false, $context);
    $headers = $http_response_header ?? [];
    return [
        'response'=>$response,
        'status'=>$headers[0] ?? '',
        'cookies'=>array_values(array_filter($headers, static fn(string $line): bool => str_starts_with(strtolower($line), 'set-cookie:'))),
    ];
}

$socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if ($socket === false) {
    throw new RuntimeException('Cannot allocate a loopback test port.');
}
$address = stream_socket_get_name($socket, false);
fclose($socket);
expectSessionTest(is_string($address) && str_starts_with($address, '127.0.0.1:'), 'Unexpected loopback test address.');
$path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cms-session-fixture-' . bin2hex(random_bytes(12));
expectSessionTest(mkdir($path, 0700), 'Could not create an isolated session storage directory.');
$null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$process = null;
try {
    $process = proc_open([PHP_BINARY, '-d', 'session.auto_start=0', '-d', 'session.save_path=' . $path,
        '-S', $address, __FILE__], [
        0=>['file', $null, 'r'], 1=>['file', $null, 'w'], 2=>['file', $null, 'w'],
    ], $pipes);
    expectSessionTest(is_resource($process), 'Cannot start synthetic loopback PHP server.');
    $base = 'http://' . $address . '/?case=';
    for ($attempt=0; $attempt<50; $attempt++) {
        $local = sessionTestRequest($base, 'local');
        if ($local['response'] !== false) { break; }
        usleep(100000);
    }
    expectSessionTest(is_string($local['response']) && str_contains($local['status'], '200'), 'Loopback development no longer works.');
    $localCookie = json_decode($local['response'], true, flags: JSON_THROW_ON_ERROR);
    expectSessionTest($localCookie['secure'] === false && count($local['cookies']) === 1,
        'Loopback exception did not start a development cookie once.');

    foreach (['https','numeric-https'] as $case) {
        $response = sessionTestRequest($base, $case);
        expectSessionTest(is_string($response['response']) && str_contains($response['status'], '200')
            && count($response['cookies']) === 1, 'Native web-server HTTPS flag was not accepted.');
        $cookie = $response['cookies'][0];
        $params = json_decode($response['response'], true, flags: JSON_THROW_ON_ERROR);
        expectSessionTest($params['secure'] === true && $params['httponly'] === true
            && $params['samesite'] === 'Strict' && $params['path'] === '/'
            && preg_match('/;\s*secure(?:;|$)/i', $cookie) === 1
            && preg_match('/;\s*httponly(?:;|$)/i', $cookie) === 1
            && preg_match('/;\s*samesite=strict(?:;|$)/i', $cookie) === 1,
            'Native HTTPS did not set the expected Secure, HttpOnly, SameSite and path policy.');
    }
    $logout = sessionTestRequest($base, 'logout-https');
    $expired = $logout['cookies'][count($logout['cookies']) - 1] ?? '';
    expectSessionTest($logout['response'] === 'abgemeldet'
        && str_contains(strtolower($expired), 'max-age=0')
        && preg_match('/;\s*secure(?:;|$)/i', $expired) === 1
        && preg_match('/;\s*httponly(?:;|$)/i', $expired) === 1
        && str_contains(strtolower($expired), 'samesite=strict')
        && str_contains(strtolower($expired), 'path=/'),
        'HTTPS logout did not expire the matching secure session cookie.');
    foreach (['remote','public-bind','forwarded-only','invalid-tls-flag'] as $case) {
        $response = sessionTestRequest($base, $case);
        expectSessionTest(str_contains($response['status'], '403') && $response['cookies'] === []
            && $response['response'] === 'Die Redaktion benötigt eine HTTPS-Verbindung.',
            'Non-loopback HTTP was not refused without cookies: ' . $case);
    }
} finally {
    if (is_resource($process)) {
        proc_terminate($process);
        proc_close($process);
    }
    foreach (glob($path . DIRECTORY_SEPARATOR . 'sess_*') ?: [] as $file) {
        unlink($file);
    }
    rmdir($path);
}

echo "PASS actual session cookie headers, loopback and native HTTPS policy\n";
