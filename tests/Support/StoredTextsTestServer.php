<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

/**
 * Objects of a store behind `php -S` with {@see $workerCount} workers (8 unless set) on a free port of 127.0.0.1 (`stored-texts-server-router.php`): the
 * presigned reads of the passages stage against real sockets, one object answering after 3 s
 */
class StoredTextsTestServer extends FakeEmbedderTestServer
{
    /** @var resource|null */
    protected $storedTextsProcess = null;

    /** Requests the server answers at once (`PHP_CLI_SERVER_WORKERS`) */
    public int $workerCount = 8;

    public function start(): void
    {
        $environment = array_filter(getenv(), 'is_string');
        $environment['PHP_CLI_SERVER_WORKERS'] = (string)$this->workerCount;
        $command = [PHP_BINARY, '-S', substr($this->baseUrl, strlen('http://')), __DIR__ . '/stored-texts-server-router.php'];
        $this->process = proc_open($command, [1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']], $pipes, __DIR__, $environment);
        $deadline = microtime(true) + 10;
        while (microtime(true) < $deadline) {
            if (@file_get_contents($this->baseUrl . '/ping') === 'pong') {
                return;
            }
            usleep(100000);
        }
        throw new \RuntimeException('the stored texts server did not start');
    }
}
