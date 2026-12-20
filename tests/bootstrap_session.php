<?php
declare(strict_types=1);

if (PHP_SAPI === 'cli-server') {
    $case = $_GET['case'] ?? '';
    if ($case === 'https') {
        $_SERVER['HTTPS'] = 'on';
    } elseif ($case === 'remote') {
        $_SERVER['REMOTE_ADDR'] = '192.0.2.1';
    } elseif ($case === 'wildcard') {
        $_SERVER['SERVER_NAME'] = '0.0.0.0';
    }
    require __DIR__ . '/../app/bootstrap.php';
    startSession();
    header('Content-Type: application/json');
    echo json_encode(session_get_cookie_params(), JSON_THROW_ON_ERROR);
    return;
}

function expectSessionTest(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

putenv('SITE_DB_PATH=' . sys_get_temp_dir() . DIRECTORY_SEPARATOR . bin2hex(random_bytes(16)) . '.sqlite');
require __DIR__ . '/../app/bootstrap.php';
try {
    db();
    throw new RuntimeException('Missing database was accepted');
} catch (MissingDatabaseException $error) {
    expectSessionTest($error instanceof RuntimeException, 'Missing database exception changed compatibility');
}

$socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if ($socket === false) {
    throw new RuntimeException("Cannot allocate test port: $error");
}
$address = stream_socket_get_name($socket, false);
fclose($socket);
$null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$process = proc_open([PHP_BINARY, '-S', $address, __FILE__], [
    0 => ['file', $null, 'r'],
    1 => ['file', $null, 'w'],
    2 => ['file', $null, 'w'],
], $pipes);
if (!is_resource($process)) {
    throw new RuntimeException('Cannot start test server');
}

try {
    $context = stream_context_create(['http' => [
        'ignore_errors' => true,
        'timeout' => 2,
        'header' => "Host: attacker.example\r\n",
    ]]);
    $url = 'http://' . $address . '/?case=';
    $response = false;
    for ($attempt = 0; $attempt < 50 && $response === false; $attempt++) {
        $response = @file_get_contents($url . 'local', false, $context);
        if ($response === false) {
            usleep(100000);
        }
    }
    expectSessionTest($response !== false, 'Local test server did not start');
    $local = json_decode($response, true, flags: JSON_THROW_ON_ERROR);
    expectSessionTest($local['secure'] === false && $local['httponly'] === true && $local['samesite'] === 'Strict',
        'Local session cookie settings changed');
    expectSessionTest(str_contains(implode("\n", $http_response_header), 'Set-Cookie:'),
        'Local session cookie is missing');

    $response = file_get_contents($url . 'https', false, $context);
    $secure = json_decode($response, true, flags: JSON_THROW_ON_ERROR);
    expectSessionTest($secure['secure'] === true &&
        preg_match('/^Set-Cookie:.*;\s*secure(?:;|$)/im', implode("\n", $http_response_header)) === 1,
        'HTTPS session cookie is not secure');

    foreach (['remote', 'wildcard'] as $case) {
        $response = file_get_contents($url . $case, false, $context);
        expectSessionTest(str_contains($http_response_header[0], '403') &&
            !str_contains(implode("\n", $http_response_header), 'Set-Cookie:') &&
            $response === 'Die Redaktion benötigt eine HTTPS-Verbindung.',
            'Insecure non-local session was not rejected: ' . $case);
    }
} finally {
    proc_terminate($process);
    proc_close($process);
}

echo "PASS bootstrap session security\n";
