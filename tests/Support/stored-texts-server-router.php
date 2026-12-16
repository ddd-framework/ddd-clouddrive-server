<?php

declare(strict_types=1);

// The router of StoredTextsTestServer: objects of a store over HTTP. /fast answers at once (honouring a Range from any byte), /whole
// ignores the Range (200, 5000 bytes), /missing answers 404, /slow answers after 3 s,
// /delayed… answers as /fast after 100 ms (any path below it, e.g. a presigned path-style URL of the bucket "delayed"),
// /costly… after 300 ms.
$path = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
// the requests in the order they reached the store (STORED_TEXTS_REQUEST_LOG: one line per request, "<path> <start> <end>")
$requestLogPath = (string)getenv('STORED_TEXTS_REQUEST_LOG');
$requestStartedAt = microtime(true);
if ($requestLogPath !== '' && $path !== '/ping') {
    register_shutdown_function(static function () use ($requestLogPath, $path, $requestStartedAt): void {
        file_put_contents($requestLogPath, $path . ' ' . $requestStartedAt . ' ' . microtime(true) . "\n", FILE_APPEND | LOCK_EX);
    });
}
if ($path === '/ping') {
    echo 'pong';
    return true;
}
if ($path === '/missing') {
    http_response_code(404);
    echo '<Error><Code>NoSuchKey</Code></Error>';
    return true;
}
if ($path === '/whole') {
    echo str_repeat('w', 5000);
    return true;
}
if (str_starts_with($path, '/delayed')) {
    // a store answering every read after 100 ms (its first byte), the object as /fast
    usleep(100000);
}
if (str_starts_with($path, '/costly')) {
    // a store where every request costs 300 ms (the field's connection set-up and first byte), the object as /fast
    usleep(300000);
}
if ($path === '/slow') {
    sleep(3);
    echo '{"state":"READY"}';
    return true;
}
$body = '{"state":"READY","reason":null,"generatorVersion":1,"textSha256":"","pageTexts":["' . str_repeat('report ', 400) . '"]}';
if (preg_match('/^bytes=(\d+)-(\d+)$/', (string)($_SERVER['HTTP_RANGE'] ?? ''), $rangeMatches) === 1 && (int)$rangeMatches[1] < strlen($body)
    && ((int)$rangeMatches[1] > 0 || (int)$rangeMatches[2] + 1 < strlen($body))) {
    $rangeEnd = min((int)$rangeMatches[2], strlen($body) - 1);
    http_response_code(206);
    header('Content-Range: bytes ' . $rangeMatches[1] . '-' . $rangeEnd . '/' . strlen($body));
    echo substr($body, (int)$rangeMatches[1], $rangeEnd - (int)$rangeMatches[1] + 1);
    return true;
}
echo $body;
return true;
