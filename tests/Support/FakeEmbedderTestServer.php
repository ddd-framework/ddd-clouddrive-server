<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

/**
 * An OpenAI-compatible embedder for the suite behind `php -S` on a free port of 127.0.0.1
 * (`fake-embedder-server-router.php`): the fake embedder's vectors over HTTP, and a slow lane
 * ({@see buildSlowBaseUrl()}) that answers only after a wait, as a CPU embedder busy with an index batch does.
 */
class FakeEmbedderTestServer
{
    /** @var resource|null */
    protected $process = null;

    public readonly string $baseUrl;

    /** The path of every request, one per line */
    public readonly string $requestLogPath;

    public function __construct()
    {
        $this->baseUrl = 'http://127.0.0.1:' . static::findFreePort();
        $this->requestLogPath = sys_get_temp_dir() . '/ddd-clouddrive-server-fake-embedder-' . getmypid() . '-' . bin2hex(random_bytes(3)) . '.log';
    }

    /** @return string[] the paths of the requests so far */
    public function findRequestPaths(): array
    {
        clearstatcache();
        return is_file($this->requestLogPath) ? array_values(array_filter(explode("\n", (string)file_get_contents($this->requestLogPath)))) : [];
    }

    /** Starts the server with 4 workers and waits until it answers (at most 10 s) */
    public function start(): void
    {
        $environment = array_filter(getenv(), 'is_string');
        $environment['PHP_CLI_SERVER_WORKERS'] = '4';
        $environment['FAKE_EMBEDDER_REQUEST_LOG'] = $this->requestLogPath;
        $command = [PHP_BINARY, '-S', substr($this->baseUrl, strlen('http://')), __DIR__ . '/fake-embedder-server-router.php'];
        $this->process = proc_open($command, [1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']], $pipes, __DIR__, $environment);
        $deadline = microtime(true) + 10;
        while (microtime(true) < $deadline) {
            $answer = @file_get_contents($this->baseUrl . '/v1/embeddings', false, stream_context_create(['http' => ['method' => 'POST', 'header' => "Content-Type: application/json\r\n", 'content' => '{"input":["ping"]}', 'timeout' => 1]]));
            if (is_string($answer) && str_contains($answer, 'embedding')) {
                return;
            }
            usleep(100000);
        }
        throw new \RuntimeException('the fake embedder did not start');
    }

    /** A base URL whose calls answer only after `$milliseconds` */
    /** A base URL whose embeddings answer `$statusCode` at once */
    public function buildStatusBaseUrl(int $statusCode): string
    {
        return $this->baseUrl . '/status-' . $statusCode;
    }

    public function buildSlowBaseUrl(int $milliseconds): string
    {
        return $this->baseUrl . '/slow-' . $milliseconds;
    }

    protected static function findFreePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        if ($socket === false) {
            throw new \RuntimeException('No free port: ' . $errorMessage);
        }
        $port = (int)substr((string)strrchr((string)stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        return $port;
    }

    /** Stops the server and its workers (the workers first, then the server; killed after 2 s) */
    public function stop(): void
    {
        if (is_resource($this->process)) {
            $processId = (int)(proc_get_status($this->process)['pid'] ?? 0);
            if ($processId > 0) {
                $killProcess = proc_open(['pkill', '-KILL', '-P', (string)$processId], [1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']], $killPipes);
                if (is_resource($killProcess)) {
                    proc_close($killProcess);
                }
            }
            proc_terminate($this->process, 9);
            proc_close($this->process);
        }
        $this->process = null;
        @unlink($this->requestLogPath);
    }
}
