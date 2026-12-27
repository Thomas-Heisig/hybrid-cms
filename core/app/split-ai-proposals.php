<?php
declare(strict_types=1);

const SPLIT_AI_RESPONSE_LIMIT = 262144;

final class SplitAiProposalException extends RuntimeException
{
}

function splitAiInput(array $input, string $key, int $limit): string
{
    $value = $input[$key] ?? null;
    if (!is_string($value) || strlen($value) > $limit || !mb_check_encoding($value, 'UTF-8')
        || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) === 1 || trim($value) === '') {
        throw new InvalidArgumentException('Ungültige oder fehlende Eingabe: ' . $key);
    }
    return trim(str_replace(["\r\n", "\r"], "\n", $value));
}

function splitAiRequest(string $operation, ?array $payload = null, int $timeout = 5): array
{
    $paths = ['tags' => '/api/tags', 'show' => '/api/show', 'generate' => '/api/generate'];
    if (!isset($paths[$operation]) || !function_exists('curl_init')) {
        throw new SplitAiProposalException('Die lokale KI-Verbindung ist nicht verfügbar.');
    }
    $configured = getenv('CMS19_OLLAMA_PORT');
    $port = $configured === false || $configured === ''
        ? 11434 : filter_var($configured, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
    if ($port === false) {
        throw new SplitAiProposalException('Der lokale Ollama-Port ist ungültig.');
    }
    $curl = curl_init('http://127.0.0.1:' . $port . $paths[$operation]);
    if ($curl === false) {
        throw new SplitAiProposalException('Die lokale Ollama-Verbindung konnte nicht initialisiert werden.');
    }
    $response = '';
    $tooLarge = false;
    $options = [
        CURLOPT_PROXY => '',
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$response, &$tooLarge): int {
            if (strlen($response) + strlen($chunk) > SPLIT_AI_RESPONSE_LIMIT) {
                $tooLarge = true;
                return 0;
            }
            $response .= $chunk;
            return strlen($chunk);
        },
    ];
    if ($payload !== null) {
        $options[CURLOPT_POST] = true;
        $options[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
    try {
        if (!curl_setopt_array($curl, $options)) {
            throw new SplitAiProposalException('Die lokale Ollama-Verbindung konnte nicht eingerichtet werden.');
        }
        $ok = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if ($ok === false || $status !== 200 || $tooLarge) {
            throw new SplitAiProposalException('Der lokale Ollama-Dienst ist nicht erreichbar oder hat die Anfrage abgelehnt.');
        }
    } finally {
        curl_close($curl);
    }
    try {
        $decoded = json_decode($response, true, 64, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        throw new SplitAiProposalException('Der lokale Ollama-Dienst lieferte eine ungültige Antwort.', 0, $exception);
    }
    if (!is_array($decoded)) {
        throw new SplitAiProposalException('Der lokale Ollama-Dienst lieferte eine ungültige Antwort.');
    }
    return $decoded;
}

function splitAiLocalModel(): string
{
    $tags = splitAiRequest('tags');
    if (!is_array($tags['models'] ?? null) || !array_is_list($tags['models'])
        || count($tags['models']) > 500) {
        throw new SplitAiProposalException('Die lokale Ollama-Modellliste ist ungültig.');
    }
    $candidates = [];
    foreach ($tags['models'] as $model) {
        $name = $model['name'] ?? null;
        $details = $model['details'] ?? null;
        $size = $model['size'] ?? null;
        if (!is_string($name) || preg_match('~\A[a-zA-Z0-9._:/-]{1,200}\z~D', $name) !== 1
            || stripos($name, 'cloud') !== false || !is_array($details)
            || ($details['format'] ?? null) !== 'gguf' || !is_int($size) || $size < 100000000
            || !is_string($details['parameter_size'] ?? null)
            || preg_match('/\A(\d+(?:\.\d+)?)\s*([BM])\z/iD', $details['parameter_size'], $match) !== 1) {
            continue;
        }
        $candidates[] = ['name' => $name, 'parameters' => (float) $match[1]
            * (strtoupper($match[2]) === 'B' ? 1000 : 1), 'size' => $size];
    }
    usort($candidates, static fn(array $a, array $b): int => ($b['parameters'] <=> $a['parameters'])
        ?: ($b['size'] <=> $a['size']) ?: strcmp($a['name'], $b['name']));
    foreach (array_slice($candidates, 0, 20) as $candidate) {
        $details = splitAiRequest('show', ['model' => $candidate['name']]);
        if (($details['details']['format'] ?? null) !== 'gguf'
            || !empty($details['remote_model']) || !empty($details['remote_host'])
            || !is_string($details['modelfile'] ?? null)
            || preg_match('/^FROM\s+.*(?:^|[\\\\\/])blobs[\\\\\/]sha256-[a-f0-9]{64}\s*$/mi', $details['modelfile']) !== 1
            || !is_array($details['capabilities'] ?? null)
            || !in_array('completion', $details['capabilities'], true)) {
            continue;
        }
        return $candidate['name'];
    }
    throw new SplitAiProposalException('Kein geeignetes lokal installiertes Ollama-Textmodell gefunden '
        . '(höchstens 20 Kandidaten geprüft).');
}

function splitAiGenerate(string $topic, string $sources): array
{
    $topic = splitAiInput(['topic' => $topic], 'topic', 4000);
    $sources = splitAiInput(['sources' => $sources], 'sources', 12000);
    $model = splitAiLocalModel();
    $result = splitAiRequest('generate', [
        'model' => $model,
        'stream' => false,
        'prompt' => "Erstelle einen kurzen deutschen redaktionellen Entwurf zum Thema unten. "
            . "Verwende nur die angegebenen Quellenhinweise, erfinde keine Quellen und kennzeichne Unsicherheiten. "
            . "Der Text wird später von Menschen geprüft und freigegeben.\n\nThema:\n" . $topic
            . "\n\nVon der Redaktion angegebene Quellenhinweise:\n" . $sources,
        'options' => ['num_predict' => 1024],
    ], 180);
    $text = $result['response'] ?? null;
    if (!is_string($text) || trim($text) === '' || strlen($text) > 40000 || !mb_check_encoding($text, 'UTF-8')
        || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $text) === 1 || ($result['done'] ?? null) !== true) {
        throw new SplitAiProposalException('Das lokale Modell lieferte keinen vollständigen verwendbaren Vorschlag.');
    }
    return ['text' => trim($text), 'model' => $model];
}
