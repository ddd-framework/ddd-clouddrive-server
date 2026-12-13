<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\ContentIndex;

use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveContentIndexUnavailableException;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveOpenAiCompatibleTextEmbedder;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** No empty input reaches the embedder; a refusal (400) is a failure, never a timeout (no retry in halves) */
class DriveOpenAiCompatibleTextEmbedderInputTest extends TestCase
{
    public function testAnEmptyTextIsNeverSent(): void
    {
        $requestCount = 0;
        $driveOpenAiCompatibleTextEmbedder = new DriveOpenAiCompatibleTextEmbedder('http://embedder.invalid', null, 'model', 4);
        $driveOpenAiCompatibleTextEmbedder->setHttpClient(new MockHttpClient(static function () use (&$requestCount): MockResponse {
            ++$requestCount;
            return new MockResponse('{}');
        }));
        $this->assertSame([], $driveOpenAiCompatibleTextEmbedder->embedTexts([], 1.0), 'no texts: no request');
        foreach ([['a passage', ''], ['   ']] as $texts) {
            try {
                $driveOpenAiCompatibleTextEmbedder->embedTexts($texts, 1.0);
                $this->fail('an empty text is refused');
            } catch (DriveContentIndexUnavailableException $exception) {
                $this->assertFalse($exception->isTimeout);
            }
        }
        $this->assertSame(0, $requestCount);
    }

    public function testARefusalIsAFailureNotATimeout(): void
    {
        $driveOpenAiCompatibleTextEmbedder = new DriveOpenAiCompatibleTextEmbedder('http://embedder.invalid', null, 'model', 4);
        $driveOpenAiCompatibleTextEmbedder->setHttpClient(new MockHttpClient(new MockResponse('{"error":{"message":"invalid input"}}', ['http_code' => 400])));
        try {
            $driveOpenAiCompatibleTextEmbedder->embedTexts(['heat pump'], 1.0);
            $this->fail('a 400 throws');
        } catch (DriveContentIndexUnavailableException $exception) {
            $this->assertFalse($exception->isTimeout);
            $this->assertStringContainsString('400', $exception->getMessage());
        }
    }
}
