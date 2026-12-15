<?php

declare(strict_types=1);

// The router of StoredTextsTestServer: objects of a store over HTTP. /fast answers at once (honouring a Range), /whole
// ignores the Range (200, 5000 bytes), /missing answers 404, /slow answers after 3 s.
$path = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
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
if ($path === '/slow') {
    sleep(3);
    echo '{"state":"READY"}';
    return true;
}
$body = '{"state":"READY","reason":null,"generatorVersion":1,"textSha256":"","pageTexts":["' . str_repeat('report ', 400) . '"]}';
if (preg_match('/^bytes=0-(\d+)$/', (string)($_SERVER['HTTP_RANGE'] ?? ''), $rangeMatches) === 1 && (int)$rangeMatches[1] + 1 < strlen($body)) {
    http_response_code(206);
    header('Content-Range: bytes 0-' . $rangeMatches[1] . '/' . strlen($body));
    echo substr($body, 0, (int)$rangeMatches[1] + 1);
    return true;
}
echo $body;
return true;
