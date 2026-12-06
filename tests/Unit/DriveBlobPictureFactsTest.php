<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit;

use DDD\Domain\CloudDrive\Entities\Server\Blobs\DriveBlob;
use DDD\Domain\CloudDrive\Services\Server\DriveBlobsService;
use DDD\Domain\Common\Entities\MediaItems\AIImageKind;
use DDD\Tests\CloudDriveServer\Support\DrivePictureFixtures;
use PHPUnit\Framework\TestCase;

/** `DriveBlobsService::measurePictureOfFile()`: width, height and AI mark of a raster picture, null for anything else */
class DriveBlobPictureFactsTest extends TestCase
{
    /** @var string[] */
    protected array $temporaryFilePaths = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryFilePaths as $temporaryFilePath) {
            @unlink($temporaryFilePath);
        }
        parent::tearDown();
    }

    public function testAMarkedPictureGetsItsSizeAndItsAIMark(): void
    {
        $driveBlob = new DriveBlob();
        DriveBlobsService::measurePictureOfFile($driveBlob, $this->writeFile(DrivePictureFixtures::buildPng(7, 3, AIImageKind::GENERATED)));
        $this->assertSame(7, $driveBlob->imageWidth);
        $this->assertSame(3, $driveBlob->imageHeight);
        $this->assertSame(AIImageKind::GENERATED, $driveBlob->aiImageKind);

        DriveBlobsService::measurePictureOfFile($driveBlob, $this->writeFile(DrivePictureFixtures::buildPng(4, 9, AIImageKind::EDITED)));
        $this->assertSame([4, 9, AIImageKind::EDITED], [$driveBlob->imageWidth, $driveBlob->imageHeight, $driveBlob->aiImageKind]);
    }

    public function testAnUnmarkedPictureHasNoAIMark(): void
    {
        $driveBlob = new DriveBlob();
        DriveBlobsService::measurePictureOfFile($driveBlob, $this->writeFile(DrivePictureFixtures::buildPng(5, 2)));
        $this->assertSame([5, 2, null], [$driveBlob->imageWidth, $driveBlob->imageHeight, $driveBlob->aiImageKind], 'no mark is unknown, never NOT_AI');
    }

    public function testOtherFilesAndBrokenPicturesLeaveTheFactsNull(): void
    {
        $driveBlob = new DriveBlob();
        $driveBlob->imageWidth = 99;
        $driveBlob->imageHeight = 99;
        $driveBlob->aiImageKind = AIImageKind::EDITED;
        DriveBlobsService::measurePictureOfFile($driveBlob, $this->writeFile('%!PS-Adobe-3.0 a PostScript program, never decoded'));
        $this->assertSame([null, null, null], [$driveBlob->imageWidth, $driveBlob->imageHeight, $driveBlob->aiImageKind], 'earlier values are cleared');

        // PNG magic bytes, then garbage: the decoder refuses the header, nothing is thrown
        DriveBlobsService::measurePictureOfFile($driveBlob, $this->writeFile("\x89PNG\r\n\x1a\n" . str_repeat("\x00", 64)));
        $this->assertSame([null, null, null], [$driveBlob->imageWidth, $driveBlob->imageHeight, $driveBlob->aiImageKind]);
    }

    public function testAPictureAboveTheMarkLimitKeepsItsSizeButNoMark(): void
    {
        $markedPng = DrivePictureFixtures::buildPng(6, 4, AIImageKind::GENERATED);
        // bytes after IEND: still a PNG whose header pings, now larger than the limit of the AI mark
        $largePicturePath = $this->writeFile($markedPng . str_repeat("\x00", DriveBlobsService::PICTURE_AI_MARK_MAX_BYTES));
        $driveBlob = new DriveBlob();
        DriveBlobsService::measurePictureOfFile($driveBlob, $largePicturePath);
        $this->assertSame([6, 4, null], [$driveBlob->imageWidth, $driveBlob->imageHeight, $driveBlob->aiImageKind]);
    }

    public function testOnlyTheFirstBytesGiveTheSizeWithoutAMark(): void
    {
        // the first half of a marked picture (the streaming ingest of a picture above the mark's limit holds its first bytes only)
        $markedPng = DrivePictureFixtures::buildPng(800, 600, AIImageKind::GENERATED);
        $driveBlob = new DriveBlob();
        DriveBlobsService::measurePictureOfFile($driveBlob, $this->writeFile(substr($markedPng, 0, intdiv(strlen($markedPng), 2))), false);
        $this->assertSame([800, 600, null], [$driveBlob->imageWidth, $driveBlob->imageHeight, $driveBlob->aiImageKind], 'a head-only file never answers the mark');
    }

    public function testClearedFactsAreNull(): void
    {
        $driveBlob = new DriveBlob();
        $driveBlob->imageWidth = 1;
        $driveBlob->imageHeight = 1;
        $driveBlob->aiImageKind = AIImageKind::GENERATED;
        DriveBlobsService::clearPictureFacts($driveBlob);
        $this->assertSame([null, null, null], [$driveBlob->imageWidth, $driveBlob->imageHeight, $driveBlob->aiImageKind]);
    }

    protected function writeFile(string $bytes): string
    {
        $filePath = (string)tempnam(sys_get_temp_dir(), 'drive-picture-test-');
        file_put_contents($filePath, $bytes);
        $this->temporaryFilePaths[] = $filePath;
        return $filePath;
    }
}
