<?php

declare(strict_types=1);

/**
 * A fake clamd for tests: answers PING with PONG and every other command with the reply given as the second argument
 * (a compromised scanner's text). Listens on the unix socket of the first argument until killed.
 */
$socketPath = (string)($argv[1] ?? '');
$reply = (string)($argv[2] ?? 'ClamAV 1.0.0');
@unlink($socketPath);
$server = stream_socket_server('unix://' . $socketPath, $errorCode, $errorMessage);
if ($server === false) {
    fwrite(STDERR, $errorMessage . "\n");
    exit(1);
}
while (true) {
    $client = @stream_socket_accept($server, 60);
    if ($client === false) {
        continue;
    }
    $command = (string)fread($client, 1024);
    fwrite($client, (str_contains($command, 'PING') ? 'PONG' : $reply) . "\0");
    fclose($client);
}
