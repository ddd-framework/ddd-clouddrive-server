<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use RuntimeException;

/**
 * The reference kernel behind `php -S` with several worker processes (`PHP_CLI_SERVER_WORKERS`), on a free port of
 * 127.0.0.1, with the environment of the suite (its database, credentials, context key and compiled container): calls
 * of the suite's process run side by side in separate PHP processes and database sessions, as behind php-fpm. The
 * suite's own process keeps its in-process kernel for set-up and checks. Its log: {@see $logPath}.
 */
class MultiWorkerTestServer
{
    /** @var resource|null */
    protected $process = null;

    public readonly string $baseUrl;

    public readonly string $logPath;

    public function __construct(public readonly int $workerCount)
    {
        $this->baseUrl = 'http://127.0.0.1:' . static::findFreePort();
        $this->logPath = sys_get_temp_dir() . '/ddd-clouddrive-server-multi-worker-' . getmypid() . '.log';
    }

    /** Starts the server and waits until `/healthz` answers 200 (at most 20 s) */
    public function start(): void
    {
        @unlink($this->logPath);
        $environment = array_filter(getenv() + $_ENV, 'is_string');
        foreach (['APP_CACHE_DIR', 'APP_LOG_DIR'] as $directoryVariableName) {
            if (is_string($_SERVER[$directoryVariableName] ?? null)) {
                $environment[$directoryVariableName] = $_SERVER[$directoryVariableName];
            }
        }
        $environment['PHP_CLI_SERVER_WORKERS'] = (string)$this->workerCount;
        // libpq's look for a Kerberos credential crashes a forked worker on some hosts (the test database needs none)
        $environment['PGGSSENCMODE'] = 'disable';
        $command = [PHP_BINARY, '-d', 'memory_limit=1G', '-d', 'variables_order=EGPCS', '-S', (string)parse_url($this->baseUrl, PHP_URL_HOST) . ':' . parse_url($this->baseUrl, PHP_URL_PORT), __DIR__ . '/multi-worker-server-router.php'];
        $this->process = proc_open($command, [1 => ['file', $this->logPath, 'a'], 2 => ['file', $this->logPath, 'a']], $pipes, dirname(__DIR__, 2) . '/app/public', $environment);
        if (!is_resource($this->process)) {
            throw new RuntimeException('Could not start the multi-worker test server.');
        }
        $deadline = microtime(true) + 20;
        while (microtime(true) < $deadline) {
            $curlHandle = curl_init($this->baseUrl . '/healthz');
            curl_setopt_array($curlHandle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 2]);
            curl_exec($curlHandle);
            if ((int)curl_getinfo($curlHandle, CURLINFO_RESPONSE_CODE) === 200) {
                return;
            }
            usleep(200_000);
        }
        $this->stop();
        throw new RuntimeException('The multi-worker test server did not come up: ' . $this->readLogTail());
    }

    /**
     * Sends every call at the same moment (one connection each) and fills in each call's status and body
     *
     * @param ConcurrentDriveCall[] $concurrentDriveCalls
     */
    public function sendConcurrently(array $concurrentDriveCalls): void
    {
        $multiHandle = curl_multi_init();
        $curlHandles = [];
        foreach ($concurrentDriveCalls as $callIndex => $concurrentDriveCall) {
            $curlHandle = curl_init($this->baseUrl . $concurrentDriveCall->path);
            curl_setopt_array($curlHandle, [
                CURLOPT_CUSTOMREQUEST => $concurrentDriveCall->method,
                CURLOPT_POSTFIELDS => (string)json_encode($concurrentDriveCall->body),
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 60,
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/json',
                    'Accept: application/json',
                    'Authorization: Bearer ' . ServerTestEnvironment::NORMAL_CREDENTIAL,
                    'X-Drive-Context: ' . ServerApiTestCase::signContext($concurrentDriveCall->method, (string)parse_url($concurrentDriveCall->path, PHP_URL_PATH), $concurrentDriveCall->claims),
                    'X-Drive-Operation-Key: ' . $concurrentDriveCall->operationKey,
                ],
            ]);
            curl_multi_add_handle($multiHandle, $curlHandle);
            $curlHandles[$callIndex] = $curlHandle;
        }
        $transferErrors = [];
        do {
            $status = curl_multi_exec($multiHandle, $stillRunning);
            while (($transferInfo = curl_multi_info_read($multiHandle)) !== false) {
                if ($transferInfo['result'] !== CURLE_OK) {
                    $transferErrors[spl_object_id($transferInfo['handle'])] = curl_strerror($transferInfo['result']);
                }
            }
            if ($stillRunning > 0) {
                curl_multi_select($multiHandle, 1.0);
            }
        } while ($stillRunning > 0 && $status === CURLM_OK);
        foreach ($curlHandles as $callIndex => $curlHandle) {
            $concurrentDriveCalls[$callIndex]->statusCode = (int)curl_getinfo($curlHandle, CURLINFO_RESPONSE_CODE);
            $concurrentDriveCalls[$callIndex]->responseBody = $concurrentDriveCalls[$callIndex]->statusCode === 0
                ? 'no answer: ' . ($transferErrors[spl_object_id($curlHandle)] ?? 'curl status ' . $status) : (string)curl_multi_getcontent($curlHandle);
            curl_multi_remove_handle($multiHandle, $curlHandle);
        }
        curl_multi_close($multiHandle);
    }

    public function readLogTail(int $byteCount = 4000): string
    {
        $log = is_file($this->logPath) ? (string)file_get_contents($this->logPath) : '';
        return substr($log, -$byteCount);
    }

    public function stop(): void
    {
        if (is_resource($this->process)) {
            $processId = (int)(proc_get_status($this->process)['pid'] ?? 0);
            if ($processId > 0) {
                // the workers are children of the server process and outlive it: they are ended first
                $workerKillProcess = proc_open(['pkill', '-TERM', '-P', (string)$processId], [], $workerKillPipes);
                if (is_resource($workerKillProcess)) {
                    proc_close($workerKillProcess);
                }
            }
            if ($processId > 0 && function_exists('posix_kill')) {
                posix_kill($processId, SIGTERM);
            }
            proc_terminate($this->process);
            proc_close($this->process);
        }
        $this->process = null;
    }

    protected static function findFreePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        if ($socket === false) {
            throw new RuntimeException('No free port: ' . $errorMessage);
        }
        $port = (int)substr((string)strrchr((string)stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        return $port;
    }
}
