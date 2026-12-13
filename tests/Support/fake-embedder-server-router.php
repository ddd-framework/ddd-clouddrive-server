<?php

declare(strict_types=1);

// An OpenAI-compatible `POST <base>/v1/embeddings` for the suite (FakeEmbedderTestServer): the vectors of the fake
// embedder (64 dimensions); a base path `/slow-<milliseconds>` answers only after that wait (a busy CPU embedder),
// `/status-<code>` answers that status at once (an embedder refusing the request).
// FAKE_EMBEDDER_REQUEST_LOG: a file that gets the path of every request (one per line).

use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveFakeTextEmbedder;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$path = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$requestLogPath = (string)getenv('FAKE_EMBEDDER_REQUEST_LOG');
if ($requestLogPath !== '') {
    file_put_contents($requestLogPath, $path . "\n", FILE_APPEND | LOCK_EX);
}
if (preg_match('#^/status-(\d{3})/#', $path, $statusMatch) === 1) {
    http_response_code((int)$statusMatch[1]);
    header('Content-Type: application/json');
    echo json_encode(['error' => ['message' => 'invalid input', 'type' => 'invalid_request_error']]);
    return;
}
if (preg_match('#^/slow-(\d+)/#', $path, $slowMatch) === 1) {
    usleep((int)$slowMatch[1] * 1000);
    $path = substr($path, strlen('/slow-' . $slowMatch[1]));
}
if ($path !== '/v1/embeddings') {
    http_response_code(404);
    return;
}
$request = json_decode((string)file_get_contents('php://input'), true);
$texts = is_array($request['input'] ?? null) ? $request['input'] : [];
$data = [];
foreach ((new DriveFakeTextEmbedder(64))->embedTexts(array_map('strval', $texts), 5.0) as $index => $vector) {
    $data[] = ['object' => 'embedding', 'index' => $index, 'embedding' => $vector];
}
header('Content-Type: application/json');
echo json_encode(['object' => 'list', 'data' => $data, 'model' => (string)($request['model'] ?? '')]);
