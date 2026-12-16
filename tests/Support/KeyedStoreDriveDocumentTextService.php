<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Services\Server\DriveDocumentTextService;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** The stored-text reads' HTTP client for a store key the test sets (another tenant, endpoint, bucket or HTTP version) */
#[Exclude]
class KeyedStoreDriveDocumentTextService extends DriveDocumentTextService
{
    public string $storeKey = 'tenant-a@1';

    public function __construct()
    {
    }

    protected function buildTextReadHttpClientKey(): string
    {
        return $this->storeKey;
    }

    public function findTextReadHttpClientForTest(): HttpClientInterface
    {
        return $this->findTextReadHttpClient();
    }
}
