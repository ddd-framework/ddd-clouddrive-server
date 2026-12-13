<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Unit;

use DDD\Domain\CloudDrive\Entities\Server\Derivatives\DriveBlobDerivative;
use DDD\Domain\CloudDrive\Services\Server\DriveBlobDerivativesService;
use DDD\Infrastructure\Untrusted\IsolatedProcess;
use DDD\Modules\CloudDriveServer\Exceptions\DriveDerivativeSourceException;
use DDD\Tests\CloudDriveServer\Support\DrivePictureFixtures;
use DDD\Tests\CloudDriveServer\Support\RasterDecodeTestDriveBlobDerivativesService;
use Imagick;
use ImagickPixel;
use PHPUnit\Framework\TestCase;

/**
 * The decode of a picture for its previews ({@see DriveBlobDerivativesService}): the size probed from the header and
 * capped before any decode, a large JPEG shrunk on load (never the `jpeg:size` hint that made ImageMagick 6 decode a
 * 12-megapixel photo at twice its size), the decoded picture scaled once to the largest kind
 */
class DriveBlobRasterDecodeTest extends TestCase
{
    protected ?string $workingDirectory = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->workingDirectory = IsolatedProcess::createWorkingDirectory('raster-decode-test');
    }

    protected function tearDown(): void
    {
        if ($this->workingDirectory !== null) {
            IsolatedProcess::removeWorkingDirectory($this->workingDirectory);
        }
        parent::tearDown();
    }

    public function testTheJpegHintKeepsTheAspectAndNeverAsksForMoreThanHalfThePicture(): void
    {
        $this->assertNull(DriveBlobDerivativesService::buildJpegDecodeSizeHint(4032, 3024, 2048), 'a 12-megapixel photo cannot shrink below 2048: no hint (ImageMagick 6 would upscale it)');
        $this->assertNull(DriveBlobDerivativesService::buildJpegDecodeSizeHint(4095, 1000, 2048));
        $this->assertSame('2048x1536', DriveBlobDerivativesService::buildJpegDecodeSizeHint(8000, 6000, 2048));
        $this->assertSame('682x2048', DriveBlobDerivativesService::buildJpegDecodeSizeHint(3000, 9000, 2048));
        $this->assertSame('2048x1024', DriveBlobDerivativesService::buildJpegDecodeSizeHint(4096, 2048, 2048));
        $this->assertSame('2048x1', DriveBlobDerivativesService::buildJpegDecodeSizeHint(20000, 3, 2048));
        foreach ([[8000, 6000], [12000, 9000], [4097, 3001], [6000, 4000], [30000, 20000]] as [$width, $height]) {
            [$hintWidth, $hintHeight] = array_map('intval', explode('x', (string)DriveBlobDerivativesService::buildJpegDecodeSizeHint($width, $height, 2048)));
            // ImageMagick 6 shrinks by (int)min(width / hintWidth, height / hintHeight): at least 2, and the long edge stays >= 2048
            $scaleDenominator = (int)min($width / $hintWidth, $height / $hintHeight);
            $this->assertGreaterThanOrEqual(2, $scaleDenominator, "{$width}x{$height}");
            $this->assertGreaterThanOrEqual(2048, (int)ceil(max($width, $height) / $scaleDenominator), "{$width}x{$height}");
        }
    }

    public function testAPhotoIsDecodedAtMostAtTheLargestKindAndNeverEnlarged(): void
    {
        $service = new RasterDecodeTestDriveBlobDerivativesService();
        foreach ([[4032, 3024], [8000, 6000], [1200, 900]] as [$width, $height]) {
            $jpegPath = $this->writeJpeg($width, $height);
            $imagick = $service->decodeRasterFileForTest($jpegPath);
            $longEdge = max($imagick->getImageWidth(), $imagick->getImageHeight());
            if (max($width, $height) < 2 * 2048) {
                $this->assertSame(min(2048, max($width, $height)), $longEdge, "{$width}x{$height}: decoded whole, scaled once");
            } else {
                // shrunk on load: ImageMagick 6 keeps the long edge at 2048 or more (then scaled to 2048), ImageMagick 7
                // picks libjpeg's nearest eighth (2000 for 8000)
                $this->assertGreaterThanOrEqual(1900, $longEdge, "{$width}x{$height}");
                $this->assertLessThanOrEqual(2048, $longEdge, "{$width}x{$height}");
            }
            $this->assertEqualsWithDelta($width / $height, $imagick->getImageWidth() / $imagick->getImageHeight(), 0.01);
            $imagick->clear();
        }
    }

    public function testAPictureAboveThePixelCapIsRefusedFromItsHeader(): void
    {
        $service = new RasterDecodeTestDriveBlobDerivativesService();
        $service->maxSourcePixels = 1000 * 1000;
        try {
            $service->decodeRasterFileForTest($this->writeJpeg(1200, 900));
            $this->fail('above the cap');
        } catch (DriveDerivativeSourceException $driveDerivativeSourceException) {
            $this->assertSame(DriveBlobDerivative::FAILURE_TOO_MANY_PIXELS, $driveDerivativeSourceException->failureReasonCode);
            $this->assertStringContainsString('1200 x 900 pixels', $driveDerivativeSourceException->getMessage());
        }
    }

    public function testAJpegShrunkOnLoadHasItsOwnHigherCapOtherPicturesKeepTheirs(): void
    {
        $service = new RasterDecodeTestDriveBlobDerivativesService();
        $service->maxSourcePixels = 1000 * 1000;
        $service->maxJpegSourcePixels = 40 * 1000 * 1000;
        $imagick = $service->decodeRasterFileForTest($this->writeJpeg(5000, 3750));
        $this->assertLessThanOrEqual(2048, max($imagick->getImageWidth(), $imagick->getImageHeight()), '18.75 MP above maxSourcePixels: shrunk on load, under the JPEG cap');
        $imagick->clear();
        foreach ([$this->writeJpeg(1200, 900) => 'a JPEG too small to shrink keeps maxSourcePixels', $this->writePng(1200, 900) => 'another format keeps maxSourcePixels'] as $filePath => $message) {
            $this->assertTooManyPixels($service, $filePath, $message);
        }
        $service->maxJpegSourcePixels = 10 * 1000 * 1000;
        $this->assertTooManyPixels($service, $this->writeJpeg(5000, 3750), 'above the JPEG cap');
        $service->maxJpegSourcePixels = 400 * 1000 * 1000;
        $claimedPath = $this->workingDirectory . '/claimed.jpg';
        file_put_contents($claimedPath, DrivePictureFixtures::buildJpegClaimingSize(20000, 9000));
        $this->assertTooManyPixels($service, $claimedPath, 'an edge above the decoder\'s side limit, refused from the header');
    }

    public function testTheProcessDeathsOfARowAreReadFromItsDetail(): void
    {
        $this->assertSame(0, DriveBlobDerivativesService::countProcessDeathsOfDetail(null));
        $this->assertSame(0, DriveBlobDerivativesService::countProcessDeathsOfDetail('5 jobs ended without a result'), 'a row of an older release counts from 0');
        $this->assertSame(1, DriveBlobDerivativesService::countProcessDeathsOfDetail(DriveBlobDerivativesService::PROCESS_DEATHS_DETAIL_PREFIX . '1'));
        $this->assertSame(0, DriveBlobDerivativesService::countProcessDeathsOfDetail(DriveBlobDerivativesService::PROCESS_DEATHS_DETAIL_PREFIX . '1x'));
    }

    public function testBytesThatAreNoPictureAreUndecodable(): void
    {
        $filePath = $this->workingDirectory . '/no-picture';
        file_put_contents($filePath, str_repeat('not a picture ', 100));
        try {
            (new RasterDecodeTestDriveBlobDerivativesService())->decodeRasterFileForTest($filePath);
            $this->fail('no picture');
        } catch (DriveDerivativeSourceException $driveDerivativeSourceException) {
            $this->assertSame(DriveBlobDerivative::FAILURE_UNDECODABLE, $driveDerivativeSourceException->failureReasonCode);
        }
    }

    protected function assertTooManyPixels(RasterDecodeTestDriveBlobDerivativesService $service, string $filePath, string $message): void
    {
        try {
            $service->decodeRasterFileForTest($filePath)->clear();
            $this->fail($message);
        } catch (DriveDerivativeSourceException $driveDerivativeSourceException) {
            $this->assertSame(DriveBlobDerivative::FAILURE_TOO_MANY_PIXELS, $driveDerivativeSourceException->failureReasonCode, $message);
        }
    }

    protected function writePng(int $width, int $height): string
    {
        $pngPath = $this->workingDirectory . "/picture-{$width}x{$height}.png";
        file_put_contents($pngPath, DrivePictureFixtures::buildPng($width, $height));
        return $pngPath;
    }

    protected function writeJpeg(int $width, int $height): string
    {
        $imagick = new Imagick();
        $imagick->newImage($width, $height, new ImagickPixel('#4080c0'));
        $imagick->setImageFormat('JPEG');
        $imagick->setImageCompressionQuality(70);
        $jpegPath = $this->workingDirectory . "/picture-{$width}x{$height}.jpg";
        file_put_contents($jpegPath, $imagick->getImageBlob());
        $imagick->clear();
        return $jpegPath;
    }
}
