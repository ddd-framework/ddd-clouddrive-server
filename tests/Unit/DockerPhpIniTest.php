<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit;

use PHPUnit\Framework\TestCase;

/**
 * The image's php.ini never shows an error to a client: a fatal error answers 500 without a path or HTML, the message
 * goes to stderr only.
 */
class DockerPhpIniTest extends TestCase
{
    protected const string PHP_INI = __DIR__ . '/../../docker/php.ini';

    public function testErrorSettings(): void
    {
        $settings = parse_ini_file(static::PHP_INI, false, INI_SCANNER_RAW);
        $this->assertIsArray($settings);
        $this->assertSame('Off', $settings['display_errors'] ?? null);
        $this->assertSame('Off', $settings['display_startup_errors'] ?? null);
        $this->assertSame('Off', $settings['html_errors'] ?? null);
        $this->assertSame('On', $settings['log_errors'] ?? null);
        $this->assertSame('/proc/self/fd/2', $settings['error_log'] ?? null);
    }

    public function testNoBodyIsReadBeforeTheApplicationAndTheSpoolHasItsOwnDirectory(): void
    {
        $settings = parse_ini_file(dirname(__DIR__, 2) . '/docker/php.ini', false, INI_SCANNER_RAW);
        $this->assertIsArray($settings);
        $this->assertSame('Off', $settings['enable_post_data_reading'] ?? null);
        $this->assertSame('/var/lib/clouddrive/spool', $settings['upload_tmp_dir'] ?? null);
    }

    public function testFatalErrorAnswers500WithoutPathOrHtml(): void
    {
        $documentRoot = sys_get_temp_dir() . '/drive-php-ini-' . bin2hex(random_bytes(4));
        mkdir($documentRoot);
        file_put_contents($documentRoot . '/index.php', "<?php\nundefined_function_of_the_test();\n");
        // the image's error_log is a Linux path; the test logs to a file to keep the output clean
        $errorLogPath = $documentRoot . '/error.log';
        $port = $this->findFreePort();
        $process = proc_open(
            [PHP_BINARY, '-n', '-c', static::PHP_INI, '-d', 'error_log=' . $errorLogPath, '-S', '127.0.0.1:' . $port, '-t', $documentRoot],
            [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            ['PHP_INI_SCAN_DIR' => '']
        );
        $this->assertIsResource($process);
        try {
            [$status, $headers, $body] = $this->fetchWithRetry('http://127.0.0.1:' . $port . '/index.php');
        } finally {
            proc_terminate($process);
            proc_close($process);
        }
        $this->assertSame(500, $status);
        $this->assertStringNotContainsString($documentRoot, $body);
        $this->assertStringNotContainsString('<', $body);
        $this->assertStringNotContainsString('undefined_function_of_the_test', $body);
        $this->assertStringNotContainsStringIgnoringCase('X-Powered-By', $headers);
        $this->assertStringContainsString('undefined_function_of_the_test', (string)@file_get_contents($errorLogPath));
        array_map('unlink', glob($documentRoot . '/*') ?: []);
        rmdir($documentRoot);
    }

    protected function findFreePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertIsResource($socket);
        $name = (string)stream_socket_get_name($socket, false);
        fclose($socket);
        return (int)substr($name, strrpos($name, ':') + 1);
    }

    /**
     * @return array{0: int, 1: string, 2: string}
     */
    protected function fetchWithRetry(string $url): array
    {
        $context = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 5]]);
        for ($attempt = 0; $attempt < 50; $attempt++) {
            $body = @file_get_contents($url, false, $context);
            if ($body !== false) {
                $headers = $http_response_header ?? [];
                preg_match('/^HTTP\/\S+ (\d{3})/', (string)($headers[0] ?? ''), $match);
                return [(int)($match[1] ?? 0), implode("\n", $headers), $body];
            }
            usleep(100000);
        }
        $this->fail('The PHP server did not answer.');
    }
}
