<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\ContentIndex;

use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveDocumentText;
use DDD\Domain\CloudDrive\Services\Server\DriveDocumentTextService;
use DDD\Tests\CloudDriveServer\Support\GivenHttpClientDriveDocumentTextService;
use PHPUnit\Framework\TestCase;
use DDD\Tests\CloudDriveServer\Support\StoredTextsTestServer;
use Symfony\Component\HttpClient\HttpClient;

/**
 * The bounded reads of the passages stage (3.16.1): a stored text read only up to `search.passageTextMaxBytes` still
 * gives its first pages (cut anywhere: inside a page, an escape, a character, between pages), a place past the cut is
 * known as such; the presigned reads of an s3 store run at once and stop at the deadline, a read still running then is
 * absent (not read in time), a missing object is null, a store that ignores the range is cut here.
 */
class DrivePassageTextReadsTest extends TestCase
{
    public function testAStoredTextCutAnywhereGivesItsFirstPages(): void
    {
        $pageTexts = [
            "<html><body><p class=\"lead\">Quarterly report: über Straße \\ path/to\tdone 😀</p>",
            '{"items":[{"k":"report","v":"line two"}]}' . "\n" . str_repeat('ä', 30),
            'last page',
        ];
        $driveDocumentText = DriveDocumentText::forPages($pageTexts);
        $storedJson = $driveDocumentText->toStoredJson();
        $joinedText = $driveDocumentText->getJoinedText();
        $pagesStart = strpos($storedJson, '"pageTexts":[');
        $decodedCuts = 0;
        for ($cutBytes = 1; $cutBytes < strlen($storedJson); $cutBytes++) {
            $cutText = DriveDocumentText::fromStoredJsonPrefix(substr($storedJson, 0, $cutBytes));
            if ($cutBytes <= $pagesStart) {
                $this->assertNull($cutText, 'a cut before the pages is no text: ' . $cutBytes);
                continue;
            }
            if ($cutText === null) {
                // only right after `"pageTexts":[` nothing of a page is there yet
                $this->assertLessThanOrEqual($pagesStart + strlen('"pageTexts":["'), $cutBytes);
                continue;
            }
            $decodedCuts++;
            $this->assertSame($driveDocumentText->textSha256, $cutText->textSha256);
            $this->assertSame(DriveDocumentText::STATE_READY, $cutText->state);
            $this->assertTrue(str_starts_with($joinedText, $cutText->getJoinedText()), 'the pages read are the start of the text: ' . $cutBytes);
            $this->assertLessThanOrEqual(count($pageTexts), count($cutText->pageTexts));
        }
        $this->assertGreaterThan(strlen($storedJson) - $pagesStart - 40, $decodedCuts);
        $wholeText = DriveDocumentText::fromStoredJsonPrefix($storedJson);
        $this->assertFalse($wholeText->isCutByReadCap);
        $this->assertSame($pageTexts, $wholeText->pageTexts);
        $this->assertTrue($wholeText->holdsTextRange(mb_strlen($joinedText) + 100, 50), 'a whole text holds every place');

        $cutText = DriveDocumentText::fromStoredJsonPrefix(substr($storedJson, 0, $pagesStart + 60));
        $this->assertTrue($cutText->isCutByReadCap);
        $this->assertTrue($cutText->holdsTextRange(0, 20));
        $this->assertFalse($cutText->holdsTextRange(40, 600), 'a place past the cut is not held');
        $this->assertNull(DriveDocumentText::fromStoredJsonPrefix('not json'));
    }

    public function testPresignedReadsStopAtTheDeadline(): void
    {
        $storedTextsTestServer = new StoredTextsTestServer();
        $storedTextsTestServer->start();
        try {
            $service = new GivenHttpClientDriveDocumentTextService(HttpClient::create([], 8));
            $startedAt = hrtime(true);
            $storedBytesByKey = $service->readTextObjectsByUrlsWithinDeadlineForTest([
                'fast' => $storedTextsTestServer->baseUrl . '/fast',
                'missing' => $storedTextsTestServer->baseUrl . '/missing',
                'whole' => $storedTextsTestServer->baseUrl . '/whole',
                'slow' => $storedTextsTestServer->baseUrl . '/slow',
            ], hrtime(true) + 800_000_000, 1024);
            $elapsedMilliseconds = (hrtime(true) - $startedAt) / 1e6;
        } finally {
            $storedTextsTestServer->stop();
        }
        $this->assertSame(1024, strlen((string)($storedBytesByKey['fast'] ?? '')), 'a ranged read gives the first bytes');
        $this->assertStringStartsWith('{"state":"READY"', (string)$storedBytesByKey['fast']);
        $this->assertArrayHasKey('missing', $storedBytesByKey);
        $this->assertNull($storedBytesByKey['missing']);
        $this->assertSame(str_repeat('w', 1024), $storedBytesByKey['whole'] ?? null, 'a store that ignores the range is cut at the cap');
        $this->assertArrayNotHasKey('slow', $storedBytesByKey, 'a read running at the deadline is not read in time');
        $this->assertLessThan(2000, $elapsedMilliseconds, 'the reads end at the deadline, not with the slowest object (3 s)');
        $this->assertGreaterThanOrEqual(700, $elapsedMilliseconds, 'the slow read was waited for until the deadline');
    }

    public function testTheStoredTextsAreReadEachOnAConnectionOfItsOwnUnlessTheSettingKeepsTheStoresVersion(): void
    {
        $this->assertSame('1.1', DriveDocumentTextService::findTextReadHttpVersion(null, null), 'default: side by side, not one multiplexed HTTP/2 connection');
        $this->assertSame('1.1', DriveDocumentTextService::findTextReadHttpVersion(null, '2.0'), 'the default wins over the store\'s version');
        $this->assertSame('2.0', DriveDocumentTextService::findTextReadHttpVersion('store', '2.0'));
        $this->assertNull(DriveDocumentTextService::findTextReadHttpVersion('store', null), 'the store sets none: the client\'s choice');
        $this->assertSame('2.0', DriveDocumentTextService::findTextReadHttpVersion('2.0', null));
        $this->assertSame('1.1', DriveDocumentTextService::findTextReadHttpVersion('9', null), 'an unknown version is the default');
    }
}
