<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Services\Server\DriveDocumentTextService;
use DDD\Infrastructure\ObjectStorage\ObjectStorage;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The stored-text reads of a search against a given HTTP client (a local test server): the presigned reads of an s3
 * store without a store
 */
#[Exclude]
class GivenHttpClientDriveDocumentTextService extends DriveDocumentTextService
{
    public function __construct(protected HttpClientInterface $textReadHttpClient)
    {
    }

    protected function createTextReadHttpClient(int $readCount): HttpClientInterface
    {
        return $this->textReadHttpClient;
    }

    /**
     * @param array<string, string> $urlsByKey
     * @return array<string, string|null>
     */
    public function readTextObjectsByUrlsWithinDeadlineForTest(array $urlsByKey, int $deadlineAtNanoseconds, int $maxBytes): array
    {
        return $this->readTextObjectsByUrlsWithinDeadline($urlsByKey, $deadlineAtNanoseconds, $maxBytes);
    }

    /**
     * @param string[] $textKeys
     * @return array<string, string|null>
     */
    public function readTextObjectsWithinDeadlineForTest(ObjectStorage $objectStorage, array $textKeys, int $deadlineAtNanoseconds, int $maxBytes): array
    {
        return $this->readTextObjectsWithinDeadline($objectStorage, $textKeys, $deadlineAtNanoseconds, $maxBytes);
    }
}
