<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit\ContentIndex;

use DDD\Domain\CloudDrive\Entities\Server\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Entities\Server\ContentIndex\DriveContentIndexSettings;
use DDD\Domain\CloudDrive\Services\Server\DriveDocumentTextService;
use DDD\Infrastructure\Services\DocumentTextExtractionService;
use DDD\Tests\CloudDriveServer\Support\CoreOfficeTextDriveDocumentTextService;
use DDD\Tests\CloudDriveServer\Support\FilesystemDriveBlobsService;
use PHPUnit\Framework\TestCase;
use ZipArchive;

/**
 * Where the installed Core has DocumentTextExtractionService, an Office file gets its text for the content index:
 * Word read page by page with the drive's source cap and nothing cached in Core; a ZIP that is no Office file gives no
 * text.
 */
class DriveOfficeTextByCoreTest extends TestCase
{
    protected string $storeDirectory;

    protected function setUp(): void
    {
        if (!class_exists(DriveDocumentTextService::CORE_DOCUMENT_TEXT_EXTRACTION_SERVICE)) {
            self::markTestSkipped('the installed mgamadeus/ddd has no DocumentTextExtractionService (4.5 on)');
        }
        $this->storeDirectory = sys_get_temp_dir() . '/drive-office-text-' . bin2hex(random_bytes(6));
        mkdir($this->storeDirectory, 0700, true);
    }

    protected function tearDown(): void
    {
        if (isset($this->storeDirectory) && is_dir($this->storeDirectory)) {
            foreach (glob($this->storeDirectory . '/*') ?: [] as $storedFile) {
                unlink($storedFile);
            }
            rmdir($this->storeDirectory);
        }
    }

    public function testAWordFileGetsItsTextAndAPlainZipNone(): void
    {
        $driveDocumentTextService = new CoreOfficeTextDriveDocumentTextService(
            new FilesystemDriveBlobsService($this->storeDirectory),
            new DocumentTextExtractionService()
        );

        $wordText = $driveDocumentTextService->extractOfficeTextForTest($this->storeBlob('word', $this->buildZip([
            'word/document.xml' => '<?xml version="1.0" encoding="UTF-8"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'
                . '<w:p><w:r><w:t>Heat pump offer</w:t></w:r></w:p><w:p><w:r><w:t>Delivery in May</w:t></w:r></w:p></w:body></w:document>',
        ]), 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'), 'Offer.docx');
        $zipText = $driveDocumentTextService->extractOfficeTextForTest($this->storeBlob('zip', $this->buildZip(['notes.txt' => 'hello']), 'application/zip'), 'Offer.docx');

        self::assertSame(["Heat pump offer\nDelivery in May"], $wordText->pageTexts);
        self::assertSame([], $zipText->pageTexts);
    }

    public function testCoreGetsTheDriveSourceCapAndKeepsNothingInItsCache(): void
    {
        $driveDocumentTextService = new CoreOfficeTextDriveDocumentTextService(
            new FilesystemDriveBlobsService($this->storeDirectory),
            new DocumentTextExtractionService()
        );

        $documentTextExtractionSettings = $driveDocumentTextService->buildCoreDocumentTextExtractionSettingsForTest();

        self::assertSame(DriveContentIndexSettings::fromConfig()->maxSourceBytes, $documentTextExtractionSettings->maxDocumentBytes);
        self::assertSame(0, $documentTextExtractionSettings->cacheTtlSeconds);
    }

    protected function storeBlob(string $storageKey, string $bytes, string $contentType): DriveBlob
    {
        file_put_contents($this->storeDirectory . '/' . $storageKey, $bytes);
        $driveBlob = new DriveBlob();
        $driveBlob->id = 1;
        $driveBlob->storageKey = $storageKey;
        $driveBlob->contentType = $contentType;
        $driveBlob->sizeBytes = strlen($bytes);
        return $driveBlob;
    }

    /** @param array<string, string> $entriesByName */
    protected function buildZip(array $entriesByName): string
    {
        $zipPath = tempnam(sys_get_temp_dir(), 'zip');
        $zipArchive = new ZipArchive();
        $zipArchive->open($zipPath, ZipArchive::OVERWRITE);
        foreach ($entriesByName as $entryName => $entryBytes) {
            $zipArchive->addFromString($entryName, $entryBytes);
        }
        $zipArchive->close();
        $zipBytes = (string)file_get_contents($zipPath);
        unlink($zipPath);
        return $zipBytes;
    }
}
