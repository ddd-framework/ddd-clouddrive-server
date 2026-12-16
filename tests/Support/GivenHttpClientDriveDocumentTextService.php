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
    /** @var ObjectStorage|null The store of the stored texts in place of the drive's ({@see findStoredTextObjectStorage()}) */
    public ?ObjectStorage $storedTextObjectStorage = null;

    public function __construct(protected HttpClientInterface $givenTextReadHttpClient)
    {
    }

    protected function createTextReadHttpClient(int $readCount): HttpClientInterface
    {
        return $this->givenTextReadHttpClient;
    }

    protected function findStoredTextObjectStorage(): ObjectStorage
    {
        return $this->storedTextObjectStorage ?? parent::findStoredTextObjectStorage();
    }

    protected function buildTextReadHttpClientKey(): string
    {
        return 'given';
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

    /**
     * @param array<string, string> $urlsByReadId
     * @param array<string, int> $byteStartsByReadId
     * @param array<string, int> $byteLengthsByReadId
     * @return array<string, string|null>
     */
    public function readUrlByteRangesWithinDeadlineForTest(array $urlsByReadId, array $byteStartsByReadId, array $byteLengthsByReadId, int $deadlineAtNanoseconds): array
    {
        return $this->readUrlByteRangesWithinDeadline($urlsByReadId, $byteStartsByReadId, $byteLengthsByReadId, $deadlineAtNanoseconds);
    }

    /**
     * @param array<string, string> $textKeysByReadId
     * @param array<string, int> $byteStartsByReadId
     * @param array<string, int> $byteLengthsByReadId
     * @return array<string, string|null>
     */
    public function readTextObjectRangesWithinDeadlineForTest(ObjectStorage $objectStorage, array $textKeysByReadId, array $byteStartsByReadId, array $byteLengthsByReadId, int $deadlineAtNanoseconds): array
    {
        return $this->readTextObjectRangesWithinDeadline($objectStorage, $textKeysByReadId, $byteStartsByReadId, $byteLengthsByReadId, $deadlineAtNanoseconds);
    }

    /**
     * @param array<string, string> $textKeysByReadId
     * @param array<string, int> $byteStartsByReadId
     * @param array<string, int> $byteLengthsByReadId
     * @param array<string, int> $deadlinesByReadId
     * @return array<string, string|null>
     */
    public function readTextObjectRangesWithinDeadlinesForTest(ObjectStorage $objectStorage, array $textKeysByReadId, array $byteStartsByReadId, array $byteLengthsByReadId, array $deadlinesByReadId): array
    {
        return $this->readTextObjectRangesWithinDeadlines($objectStorage, $textKeysByReadId, $byteStartsByReadId, $byteLengthsByReadId, $deadlinesByReadId);
    }

    /**
     * @param array<string, string> $urlsByReadId
     * @param array<string, int> $byteStartsByReadId
     * @param array<string, int> $byteLengthsByReadId
     * @param array<string, int> $deadlinesByReadId
     * @return array<string, string|null>
     */
    public function readUrlByteRangesWithinDeadlinesForTest(array $urlsByReadId, array $byteStartsByReadId, array $byteLengthsByReadId, array $deadlinesByReadId): array
    {
        return $this->readUrlByteRangesWithinDeadlines($urlsByReadId, $byteStartsByReadId, $byteLengthsByReadId, $deadlinesByReadId);
    }
}
