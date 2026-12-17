<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\ContentIndex;

use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentSearchHit;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveDocumentText;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexHit;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveIndexPointPayload;
use DDD\Domain\CloudDrive\Entities\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveTextPassageWindow;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveTextPassageWindowRead;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveTextPassageWindowReads;
use DDD\Domain\CloudDrive\Services\Server\ContentIndex\DriveTextChunker;
use DDD\Domain\CloudDrive\Services\Server\DriveContentSearchService;
use PHPUnit\Framework\Attributes\Group;
use DDD\Infrastructure\ObjectStorage\ObjectStorageSettings;
use DDD\Infrastructure\ObjectStorage\S3CompatibleObjectStorage;
use DDD\Tests\CloudDriveServer\Support\GivenHttpClientDriveDocumentTextService;
use DDD\Tests\CloudDriveServer\Support\KeyedStoreDriveDocumentTextService;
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
#[Group('timing')]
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

    /**
     * 3.20.1: twenty window reads against a store whose every read takes 100 ms (an s3 store: presigned path-style
     * URLs) run side by side: the round takes about one read, never twenty
     */
    public function testTwentyWindowReadsOfAStoreRunSideBySide(): void
    {
        $storedTextsTestServer = new StoredTextsTestServer();
        $storedTextsTestServer->workerCount = 24;
        $storedTextsTestServer->start();
        try {
            $objectStorage = S3CompatibleObjectStorage::fromSettings(new ObjectStorageSettings(
                name: 'texts',
                driver: ObjectStorageSettings::DRIVER_S3,
                endpoint: $storedTextsTestServer->baseUrl,
                bucket: 'delayed',
                accessKey: 'test-access-key',
                secretKey: 'test-secret-key',
                pathStyle: true,
            ));
            $service = new GivenHttpClientDriveDocumentTextService(HttpClient::create([], 32));
            $textKeysByReadId = [];
            for ($readNumber = 0; $readNumber < 20; $readNumber++) {
                $textKeysByReadId['w' . $readNumber] = 'blobs/' . $readNumber . '.index-text.json';
            }
            $readIds = array_keys($textKeysByReadId);
            $startedAt = hrtime(true);
            $storedBytesByReadId = $service->readTextObjectRangesWithinDeadlinesForTest($objectStorage, $textKeysByReadId, array_fill_keys($readIds, 82), array_fill_keys($readIds, 14), array_fill_keys($readIds, hrtime(true) + 1_000_000_000));
            $elapsedMilliseconds = (hrtime(true) - $startedAt) / 1e6;
        } finally {
            $storedTextsTestServer->stop();
        }
        $this->assertCount(20, $storedBytesByReadId, 'every window read in time');
        foreach ($storedBytesByReadId as $storedBytes) {
            $this->assertSame('report report ', $storedBytes);
        }
        fwrite(STDERR, sprintf("\n[side by side] 20 reads of 100 ms: %.0f ms\n", $elapsedMilliseconds));
        $this->assertLessThan(1200, $elapsedMilliseconds, sprintf('20 reads of 100 ms side by side took %.0f ms (one after another: 2000 ms)', $elapsedMilliseconds));
    }

    /**
     * 3.20.1: each read of the round ends at its own deadline: the further matches' texts (a 3 s store) are cancelled at
     * theirs while the windows are read; the round ends then, not at the passages' deadline
     */
    public function testEachReadEndsAtItsOwnDeadline(): void
    {
        $storedTextsTestServer = new StoredTextsTestServer();
        $storedTextsTestServer->workerCount = 12;
        $storedTextsTestServer->start();
        try {
            $service = new GivenHttpClientDriveDocumentTextService(HttpClient::create([], 32));
            $urlsByReadId = [];
            $deadlinesByReadId = [];
            $startedAt = hrtime(true);
            for ($readNumber = 0; $readNumber < 8; $readNumber++) {
                $urlsByReadId['w' . $readNumber] = $storedTextsTestServer->baseUrl . '/delayed';
                $deadlinesByReadId['w' . $readNumber] = $startedAt + 2_000_000_000;
            }
            foreach (['t1', 't2'] as $readId) {
                $urlsByReadId[$readId] = $storedTextsTestServer->baseUrl . '/slow';
                $deadlinesByReadId[$readId] = $startedAt + 300_000_000;
            }
            $readIds = array_keys($urlsByReadId);
            $storedBytesByReadId = $service->readUrlByteRangesWithinDeadlinesForTest($urlsByReadId, array_fill_keys($readIds, 82), array_fill_keys($readIds, 14), $deadlinesByReadId);
            $elapsedMilliseconds = (hrtime(true) - $startedAt) / 1e6;
        } finally {
            $storedTextsTestServer->stop();
        }
        for ($readNumber = 0; $readNumber < 8; $readNumber++) {
            $this->assertSame('report report ', $storedBytesByReadId['w' . $readNumber] ?? null);
        }
        $this->assertArrayNotHasKey('t1', $storedBytesByReadId, 'a read past its own deadline is not read in time');
        $this->assertArrayNotHasKey('t2', $storedBytesByReadId);
        fwrite(STDERR, sprintf("\n[own deadlines] round: %.0f ms\n", $elapsedMilliseconds));
        $this->assertGreaterThanOrEqual(280, $elapsedMilliseconds);
        $this->assertLessThan(900, $elapsedMilliseconds, sprintf('the round ends at the texts\' deadline (300 ms), not the windows\' (2 s): %.0f ms', $elapsedMilliseconds));
    }

    /**
     * 3.20.2, the field's 3.20.1 regression modelled: every request costs 300 ms and at most 6 run at once (the
     * client's connection cap and the store's). Twelve windows and twelve further-match texts: the windows go first and
     * all come within the 1 s budget; the texts start only after the last window ended and only in the time left
     */
    public function testWindowsComeFirstOnACostlyStoreWithACappedConnectionCount(): void
    {
        [$driveTextPassageWindowReads, $driveBlobDocumentTexts, $elapsedMilliseconds, $windowTimes, $textTimes] = $this->readTwelveHitsFromACostlyStore(1.6, 1.6);
        foreach ($driveTextPassageWindowReads->getElements() as $driveTextPassageWindowRead) {
            $this->assertTrue($driveTextPassageWindowRead->isReadInTime, 'every window within the budget');
            $this->assertSame('report report ', $driveTextPassageWindowRead->windowText);
        }
        $this->assertCount(12, $windowTimes);
        $this->assertSame(12, $driveBlobDocumentTexts->count() + count($driveBlobDocumentTexts->notReadInTimeBlobIds), 'every text read or named as not read in time');
        if ($textTimes !== []) {
            $this->assertLessThanOrEqual(min(array_column($textTimes, 0)), max(array_column($windowTimes, 1)), 'no further-match text reached the store before the last window ended');
        }
        $this->assertLessThan(2200, $elapsedMilliseconds);

        // more time for the passages, the texts' own deadline earlier: some texts come after the windows, the rest is named
        [$driveTextPassageWindowReads, $driveBlobDocumentTexts, $elapsedMilliseconds, $windowTimes, $textTimes] = $this->readTwelveHitsFromACostlyStore(2.6, 1.1);
        foreach ($driveTextPassageWindowReads->getElements() as $driveTextPassageWindowRead) {
            $this->assertSame('report report ', $driveTextPassageWindowRead->windowText);
        }
        // how many texts fit into the time left depends on the machine's load; the order and the accounting do not
        if ($textTimes !== []) {
            $this->assertLessThanOrEqual(min(array_column($textTimes, 0)), max(array_column($windowTimes, 1)), 'no further-match text reached the store before the last window ended');
        }
        $this->assertSame(12, $driveBlobDocumentTexts->count() + count($driveBlobDocumentTexts->notReadInTimeBlobIds), 'every text read or named as not read in time');
        $this->assertGreaterThan(0, count($driveBlobDocumentTexts->notReadInTimeBlobIds), 'the texts stop at their own deadline');
        $this->assertLessThan(2500, $elapsedMilliseconds, 'the round ends at the texts\' deadline, not the passages\'');
    }

    /**
     * Twelve windows and twelve further-match texts of a store whose every request takes 300 ms, 6 at a time
     *
     * @return array{0: DriveTextPassageWindowReads, 1: \DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveBlobDocumentTexts, 2: float, 3: float[][], 4: float[][]} test-local
     */
    protected function readTwelveHitsFromACostlyStore(float $passagesSeconds, float $furtherMatchesSeconds): array
    {
        $requestLogPath = (string)tempnam(sys_get_temp_dir(), 'stored-texts-requests-');
        putenv('STORED_TEXTS_REQUEST_LOG=' . $requestLogPath);
        $storedTextsTestServer = new StoredTextsTestServer();
        $storedTextsTestServer->workerCount = 6;
        $storedTextsTestServer->start();
        try {
            $service = new GivenHttpClientDriveDocumentTextService(HttpClient::create([], 6));
            $service->storedTextObjectStorage = S3CompatibleObjectStorage::fromSettings(new ObjectStorageSettings(
                name: 'texts',
                driver: ObjectStorageSettings::DRIVER_S3,
                endpoint: $storedTextsTestServer->baseUrl,
                bucket: 'costly',
                accessKey: 'test-access-key',
                secretKey: 'test-secret-key',
                pathStyle: true,
            ));
            $driveTextPassageWindowReads = new DriveTextPassageWindowReads();
            $furtherMatchTextBlobs = [];
            for ($hitNumber = 0; $hitNumber < 12; $hitNumber++) {
                $driveTextPassageWindow = new DriveTextPassageWindow();
                $driveTextPassageWindow->byteStart = 82;
                $driveTextPassageWindow->byteLength = 14;
                $driveTextPassageWindow->sha256 = DriveTextPassageWindow::buildSha256OfStoredBytes('report report ');
                $driveTextPassageWindowRead = DriveTextPassageWindowRead::create($hitNumber + 1, $hitNumber + 1, 'window-' . $hitNumber, $driveTextPassageWindow);
                $driveTextPassageWindowReads->add($driveTextPassageWindowRead);
                $driveBlob = new DriveBlob();
                $driveBlob->id = $hitNumber + 1;
                $driveBlob->storageKey = 'text-' . $hitNumber;
                $furtherMatchTextBlobs[] = $driveBlob;
            }
            $startedAt = hrtime(true);
            $driveBlobDocumentTexts = $service->readPassagesOfPageWithinDeadlines($driveTextPassageWindowReads, [], $furtherMatchTextBlobs, $startedAt + (int)($passagesSeconds * 1e9), $startedAt + (int)($furtherMatchesSeconds * 1e9), 64 * 1024);
            $elapsedMilliseconds = (hrtime(true) - $startedAt) / 1e6;
        } finally {
            $storedTextsTestServer->stop();
            putenv('STORED_TEXTS_REQUEST_LOG');
        }
        $windowTimes = [];
        $textTimes = [];
        foreach (file($requestLogPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            [$path, $requestStartedAt, $requestEndedAt] = explode(' ', $line);
            if (str_contains($path, '/window-')) {
                $windowTimes[] = [(float)$requestStartedAt, (float)$requestEndedAt];
            } elseif (str_contains($path, '/text-')) {
                $textTimes[] = [(float)$requestStartedAt, (float)$requestEndedAt];
            }
        }
        unlink($requestLogPath);
        fwrite(STDERR, sprintf(
            "\n[costly store, 6 at a time, passages %.1f s, texts %.1f s] windows %d of 12, texts read %d, not in time %d, round %.0f ms\n",
            $passagesSeconds,
            $furtherMatchesSeconds,
            count(array_filter($driveTextPassageWindowReads->getElements(), static fn (DriveTextPassageWindowRead $read): bool => $read->windowText !== null)),
            $driveBlobDocumentTexts->count(),
            count($driveBlobDocumentTexts->notReadInTimeBlobIds),
            $elapsedMilliseconds
        ));
        return [$driveTextPassageWindowReads, $driveBlobDocumentTexts, $elapsedMilliseconds, $windowTimes, $textTimes];
    }

    /** 3.20.2: reads that ended are kept when the deadline cancels the rest of the round */
    public function testReadsThatEndedAreKeptWhenTheDeadlineCancelsTheRest(): void
    {
        $storedTextsTestServer = new StoredTextsTestServer();
        $storedTextsTestServer->workerCount = 12;
        $storedTextsTestServer->start();
        try {
            $service = new GivenHttpClientDriveDocumentTextService(HttpClient::create([], 32));
            $urlsByReadId = [];
            for ($readNumber = 0; $readNumber < 8; $readNumber++) {
                $urlsByReadId['w' . $readNumber] = $storedTextsTestServer->baseUrl . '/delayed';
            }
            $urlsByReadId['w8'] = $storedTextsTestServer->baseUrl . '/slow';
            $urlsByReadId['w9'] = $storedTextsTestServer->baseUrl . '/slow';
            $readIds = array_keys($urlsByReadId);
            $startedAt = hrtime(true);
            $storedBytesByReadId = $service->readUrlByteRangesWithinDeadlinesForTest($urlsByReadId, array_fill_keys($readIds, 82), array_fill_keys($readIds, 14), array_fill_keys($readIds, $startedAt + 600_000_000));
            $elapsedMilliseconds = (hrtime(true) - $startedAt) / 1e6;
        } finally {
            $storedTextsTestServer->stop();
        }
        for ($readNumber = 0; $readNumber < 8; $readNumber++) {
            $this->assertSame('report report ', $storedBytesByReadId['w' . $readNumber] ?? null, 'a read that ended stays');
        }
        $this->assertArrayNotHasKey('w8', $storedBytesByReadId);
        $this->assertArrayNotHasKey('w9', $storedBytesByReadId);
        $this->assertLessThan(1200, $elapsedMilliseconds);
    }

    /** 3.20.2: one HTTP client per store, kept between rounds; another tenant or store gets its own */
    public function testOneHttpClientPerStoreIsKeptAndAnotherStoreGetsItsOwn(): void
    {
        $service = new KeyedStoreDriveDocumentTextService();
        $firstClient = $service->findTextReadHttpClientForTest();
        $this->assertSame($firstClient, $service->findTextReadHttpClientForTest(), 'the same store keeps its client and its connections');
        $service->storeKey = 'tenant-b@1';
        $otherTenantClient = $service->findTextReadHttpClientForTest();
        $this->assertNotSame($firstClient, $otherTenantClient, 'another tenant never reads on the first tenant\'s client');
        $service->storeKey = 'tenant-b@2';
        $this->assertNotSame($otherTenantClient, $service->findTextReadHttpClientForTest(), 'a new generation of the tenant gets a new client');
    }
}
