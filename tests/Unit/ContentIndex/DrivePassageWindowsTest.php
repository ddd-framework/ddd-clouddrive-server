<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\ContentIndex;

use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchHit;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveDocumentText;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexHit;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexPointPayload;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveTextPassageWindowRead;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveTextChunker;
use DDD\Domain\CloudDrive\Services\Server\DriveContentSearchService;
use DDD\Tests\CloudDriveServer\Support\GivenHttpClientDriveDocumentTextService;
use DDD\Tests\CloudDriveServer\Support\StoredTextsTestServer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\HttpClient;

/**
 * The passage windows (3.20.0): each chunk's passage lies at known bytes of the stored text object, so a search reads a
 * few KiB per hit instead of the text's start. The window's passage, line and page are those the whole text gives;
 * a text written again since no longer matches its windows; a stored text of another layout gets none (the search
 * reads the text's start as before); the ranged reads take any byte range and cut a store that ignores it.
 */
class DrivePassageWindowsTest extends TestCase
{
    /** @return array<string, array{0: string[]}> */
    public static function texts(): array
    {
        $escapes = "Quotes \"here\", a back\\slash, a/slash, a tab\there, a bell \x07, a form-like ¶ and 😀 über Straße.\n";
        $words = ['alpha', 'Bericht', 'naïve', 'résumé', 'Zürich', '東京', 'quarterly', 'report'];
        $longPage = '';
        for ($index = 0; mb_strlen($longPage) < 9000; $index++) {
            $longPage .= $words[$index % 8] . ($index % 13 === 0 ? "\n" : ' ') . ($index % 97 === 0 ? $escapes : '');
        }
        return [
            'one page with line breaks and escapes' => [[$longPage]],
            'several pages' => [[mb_substr($longPage, 0, 3000), $escapes . mb_substr($longPage, 3000, 2500), 'short last page']],
            'html on one long line' => [['<html><body>' . str_repeat('<span class="c">report "x" &amp; y</span>', 300) . '</body></html>']],
        ];
    }

    #[DataProvider('texts')]
    public function testEachWindowGivesThePassageOfTheWholeText(array $pageTexts): void
    {
        $driveDocumentText = DriveDocumentText::forPages($pageTexts);
        $storedJson = $driveDocumentText->toStoredJson();
        $readText = DriveDocumentText::fromStoredJson($storedJson);
        $readText->rememberStoredJson($storedJson);
        $driveTextChunks = DriveTextChunker::chunkText($readText, 1200, 15, 400);
        $driveTextPassageWindows = $readText->findPassageWindowsOfChunks($driveTextChunks, DriveContentSearchService::PASSAGE_CHARACTERS);
        $this->assertSame($driveTextChunks->count(), $driveTextPassageWindows->count(), 'every chunk has its window');
        $hasPages = count($pageTexts) > 1;
        foreach ($driveTextChunks->getElements() as $driveTextChunk) {
            $driveTextPassageWindow = $driveTextPassageWindows->findWindowOfChunk($driveTextChunk->chunkNumber);
            $this->assertNotNull($driveTextPassageWindow);
            $this->assertLessThan(8 * 1024, $driveTextPassageWindow->byteLength, 'a window is a few KiB');
            $windowText = $driveTextPassageWindow->findWindowTextOfStoredBytes(substr($storedJson, $driveTextPassageWindow->byteStart, $driveTextPassageWindow->byteLength));
            $this->assertIsString($windowText, 'the bytes decode as a JSON string part');
            $this->assertSame(
                $readText->findPassage($driveTextChunk->textStart, $driveTextChunk->textLength, DriveContentSearchService::PASSAGE_CHARACTERS),
                DriveDocumentText::findPassageInWindow($windowText, $driveTextPassageWindow->textStart, $driveTextChunk->textStart, $driveTextChunk->textLength, DriveContentSearchService::PASSAGE_CHARACTERS),
                'chunk ' . $driveTextChunk->chunkNumber
            );
            $this->assertSame($hasPages ? null : $readText->findLineOfOffset($driveTextChunk->textStart), $driveTextPassageWindow->line);
        }
    }

    public function testAWindowOfATextWrittenAgainSinceGivesNoText(): void
    {
        $storedJson = DriveDocumentText::forPages(['The yearly report opens here. ' . str_repeat('Lorem ipsum dolor. ', 200)])->toStoredJson();
        $readText = DriveDocumentText::fromStoredJson($storedJson);
        $readText->rememberStoredJson($storedJson);
        $driveTextPassageWindow = $readText->findPassageWindowsOfChunks(DriveTextChunker::chunkText($readText, 1200, 15, 400), 600)->findWindowOfChunk(1);
        $this->assertNotNull($driveTextPassageWindow);
        $rewrittenJson = DriveDocumentText::forPages(['The yearly report opens here. ' . str_repeat('Lorem ipsum dolor! ', 200)])->toStoredJson();
        $this->assertNull($driveTextPassageWindow->findWindowTextOfStoredBytes(substr($rewrittenJson, $driveTextPassageWindow->byteStart, $driveTextPassageWindow->byteLength)));
        $this->assertNull($driveTextPassageWindow->findWindowTextOfStoredBytes(substr($storedJson, $driveTextPassageWindow->byteStart, 10)), 'a short answer is no window');
    }

    public function testAStoredTextOfAnotherLayoutGetsNoWindows(): void
    {
        $driveDocumentText = DriveDocumentText::forPages(['über die Straße report', 'page two']);
        $driveTextChunks = DriveTextChunker::chunkText($driveDocumentText, 1200, 15, 400);
        // never read from a store: nothing to lay out
        $this->assertSame(0, $driveDocumentText->findPassageWindowsOfChunks($driveTextChunks, 600)->count());
        // escaped Unicode (another writer): the pages do not match the stored bytes
        $otherLayoutJson = (string)json_encode(['state' => 'READY', 'reason' => null, 'generatorVersion' => 1, 'textSha256' => $driveDocumentText->textSha256, 'pageTexts' => $driveDocumentText->pageTexts]);
        $readText = DriveDocumentText::fromStoredJson($otherLayoutJson);
        $readText->rememberStoredJson($otherLayoutJson);
        $this->assertSame(0, $readText->findPassageWindowsOfChunks($driveTextChunks, 600)->count());
    }

    public function testALargeTextIsLaidOutInOnePass(): void
    {
        $pageText = str_repeat("Ein Bericht über das Jahr, \"zitiert\" und mit Zeilen\n", 80000);
        $storedJson = DriveDocumentText::forPages([$pageText])->toStoredJson();
        $readText = DriveDocumentText::fromStoredJson($storedJson);
        $readText->rememberStoredJson($storedJson);
        $driveTextChunks = DriveTextChunker::chunkText($readText, 1200, 15, 400);
        $startedAt = hrtime(true);
        $driveTextPassageWindows = $readText->findPassageWindowsOfChunks($driveTextChunks, 600);
        $elapsedMilliseconds = (hrtime(true) - $startedAt) / 1e6;
        $this->assertSame(400, $driveTextPassageWindows->count());
        $this->assertLessThan(2000, $elapsedMilliseconds, sprintf('%.0f ms for %d bytes', $elapsedMilliseconds, strlen($pageText)));
    }

    public function testThePayloadCarriesTheWindowAndAnOlderPointNone(): void
    {
        $storedJson = DriveDocumentText::forPages(['first page', 'The yearly report opens here.'])->toStoredJson();
        $readText = DriveDocumentText::fromStoredJson($storedJson);
        $readText->rememberStoredJson($storedJson);
        $driveTextPassageWindow = $readText->findPassageWindowsOfChunks(DriveTextChunker::chunkText($readText, 1200, 15, 400), 600)->findWindowOfChunk(1);
        $payload = new DriveIndexPointPayload();
        $payload->kind = DriveIndexPointPayload::KIND_CONTENT;
        $payload->chunkNumber = 1;
        $payload->page = 2;
        $payload->textStart = mb_strlen('first page') + 1;
        $payload->textLength = mb_strlen('The yearly report opens here.');
        $payload->family = 'PDF';
        $payload->setPassageWindow($driveTextPassageWindow, true);
        $roundTripped = DriveIndexPointPayload::fromEnginePayload($payload->toEnginePayload());
        $this->assertTrue($roundTripped->hasPassageWindow());
        $this->assertEquals($driveTextPassageWindow->toObject(), $roundTripped->findPassageWindow()->toObject());
        $this->assertTrue($roundTripped->isPassageReadByOcr);

        $olderPayload = $payload->toEnginePayload();
        unset($olderPayload['passageWindowByteStart'], $olderPayload['passageWindowByteLength'], $olderPayload['passageWindowTextStart'], $olderPayload['passageWindowSha256'], $olderPayload['passageLine'], $olderPayload['isPassageReadByOcr']);
        $olderPoint = DriveIndexPointPayload::fromEnginePayload($olderPayload);
        $this->assertFalse($olderPoint->hasPassageWindow(), 'a point written before 3.20.0: the search reads the text\'s start');
        $this->assertNull($olderPoint->isPassageReadByOcr);

        // the hit's passage from the window: page and its kind of a text of several pages, the OCR mark of the point
        $driveIndexHit = new DriveIndexHit();
        $driveIndexHit->pointId = 'point-1';
        $driveIndexHit->payload = $roundTripped;
        $driveContentSearchHit = new DriveContentSearchHit();
        $driveTextPassageWindowRead = DriveTextPassageWindowRead::create(7, 3, 'blobs/3', $driveTextPassageWindow);
        $driveTextPassageWindowRead->isReadInTime = true;
        $driveTextPassageWindowRead->windowText = $driveTextPassageWindow->findWindowTextOfStoredBytes(substr($storedJson, $driveTextPassageWindow->byteStart, $driveTextPassageWindow->byteLength));
        DriveContentSearchService::addPassageFromWindowRead($driveContentSearchHit, $driveIndexHit, $driveTextPassageWindowRead);
        $this->assertSame('The yearly report opens here.', $driveContentSearchHit->passage);
        $this->assertSame(2, $driveContentSearchHit->page);
        $this->assertSame(DriveContentSearchHit::PAGE_KIND_PAGE, $driveContentSearchHit->pageKind);
        $this->assertNull($driveContentSearchHit->line);
        $this->assertTrue($driveContentSearchHit->isReadByOcr);
        $this->assertSame('point-1', $driveContentSearchHit->passagePointId);

        $lateHit = new DriveContentSearchHit();
        $driveTextPassageWindowRead->isReadInTime = false;
        DriveContentSearchService::addPassageFromWindowRead($lateHit, $driveIndexHit, $driveTextPassageWindowRead);
        $this->assertNull($lateHit->passage);
        $this->assertSame(DriveContentSearchHit::PASSAGE_OMITTED_REASON_BUDGET, $lateHit->passageOmittedReason);
    }

    public function testRangedReadsTakeAnyRangeAndCutAStoreThatIgnoresIt(): void
    {
        $storedTextsTestServer = new StoredTextsTestServer();
        $storedTextsTestServer->start();
        try {
            $service = new GivenHttpClientDriveDocumentTextService(HttpClient::create([], 8));
            $storedBytesByReadId = $service->readUrlByteRangesWithinDeadlineForTest(
                ['window' => $storedTextsTestServer->baseUrl . '/fast', 'ignored' => $storedTextsTestServer->baseUrl . '/whole', 'missing' => $storedTextsTestServer->baseUrl . '/missing', 'slow' => $storedTextsTestServer->baseUrl . '/slow'],
                ['window' => 82, 'ignored' => 4000, 'missing' => 10, 'slow' => 0],
                ['window' => 14, 'ignored' => 100, 'missing' => 10, 'slow' => 10],
                hrtime(true) + 800_000_000
            );
        } finally {
            $storedTextsTestServer->stop();
        }
        $this->assertSame('report report ', $storedBytesByReadId['window'] ?? null, 'a 206 is the range');
        $this->assertSame(str_repeat('w', 100), $storedBytesByReadId['ignored'] ?? null, 'a 200 is cut to the range');
        $this->assertArrayHasKey('missing', $storedBytesByReadId);
        $this->assertNull($storedBytesByReadId['missing']);
        $this->assertArrayNotHasKey('slow', $storedBytesByReadId);
    }
}
