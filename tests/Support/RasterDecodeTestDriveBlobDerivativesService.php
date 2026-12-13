<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\CloudDrive\Services\Server\DriveBlobDerivativesService;
use Imagick;

/**
 * The raster decode of {@see DriveBlobDerivativesService} callable from a unit test, with the default kinds and pixel
 * caps (no configuration needed)
 */
class RasterDecodeTestDriveBlobDerivativesService extends DriveBlobDerivativesService
{
    public ?int $maxSourcePixels = null;

    public ?int $maxJpegSourcePixels = null;

    public function decodeRasterFileForTest(string $filePath): Imagick
    {
        return $this->decodeRasterFile($filePath);
    }

    public function getLongEdgeOfKind(string $kind): int
    {
        return self::DEFAULT_KIND_SETTINGS[$kind]['longEdge'];
    }

    public function getMaxSourcePixels(): int
    {
        return $this->maxSourcePixels ?? self::DEFAULT_MAX_SOURCE_PIXELS;
    }

    public function getMaxJpegSourcePixels(): int
    {
        return max($this->getMaxSourcePixels(), $this->maxJpegSourcePixels ?? self::DEFAULT_MAX_JPEG_SOURCE_PIXELS);
    }
}
