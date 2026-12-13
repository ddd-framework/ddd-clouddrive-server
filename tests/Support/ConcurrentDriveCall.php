<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

/**
 * One JSON call of {@see MultiWorkerTestServer::sendConcurrently()}: what is sent (method, path, body, claims,
 * operation key) and, after the send, the status and body the server answered (0 = no answer).
 */
class ConcurrentDriveCall
{
    public int $statusCode = 0;

    public string $responseBody = '';

    /**
     * @param array<string, mixed> $body
     * @param array<string, mixed> $claims
     */
    public function __construct(
        public string $method,
        public string $path,
        public array $body,
        public array $claims,
        public string $operationKey
    ) {
    }

    /** @return array<string, mixed> the answer as JSON (empty when it is none) */
    public function getResponseJson(): array
    {
        $decoded = json_decode($this->responseBody, true);
        return is_array($decoded) ? $decoded : [];
    }
}
