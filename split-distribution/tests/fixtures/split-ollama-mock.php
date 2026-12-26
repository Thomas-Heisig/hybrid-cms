<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=UTF-8');
$path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'] ?? '';
$model = 'local-test:latest';
if ($path === '/api/tags' && $method === 'GET') {
    echo json_encode(['models' => [['name' => $model, 'size' => 100000000,
        'details' => ['format' => 'gguf', 'parameter_size' => '1B']]]], JSON_THROW_ON_ERROR);
    exit;
}
$input = json_decode((string) file_get_contents('php://input'), true);
if ($method !== 'POST' || !is_array($input) || ($input['model'] ?? null) !== $model) {
    http_response_code(400);
    exit('{}');
}
if ($path === '/api/show') {
    $result = ['details' => ['format' => 'gguf'],
        'modelfile' => 'FROM /tmp/blobs/sha256-' . str_repeat('a', 64),
        'capabilities' => ['completion']];
    $mockRoot = getenv('CMS_AI_MOCK_ROOT');
    if (is_string($mockRoot) && is_file($mockRoot . DIRECTORY_SEPARATOR . 'remote-model')) {
        $result['remote_host'] = 'https://example.invalid';
    }
    echo json_encode($result, JSON_THROW_ON_ERROR);
    exit;
}
if ($path === '/api/generate' && ($input['stream'] ?? null) === false
    && is_string($input['prompt'] ?? null)
    && str_contains($input['prompt'], 'Lokales Testthema')
    && str_contains($input['prompt'], 'Lokale Testquelle')) {
    $mockRoot = getenv('CMS_AI_MOCK_ROOT');
    if (is_string($mockRoot)) {
        file_put_contents($mockRoot . DIRECTORY_SEPARATOR . 'generate-called', '1');
        if (is_file($mockRoot . DIRECTORY_SEPARATOR . 'incomplete-output')) {
            echo json_encode(['response' => 'Unvollständig', 'done' => false], JSON_THROW_ON_ERROR);
            exit;
        }
    }
    echo json_encode(['response' => 'Lokaler Testvorschlag <script>Text</script>', 'done' => true],
        JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}
http_response_code(400);
echo '{}';
