<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\Common\Entities\MediaItems\AIImageIptcTag;
use RuntimeException;

/**
 * Small pictures for the picture tests: a PNG of a size, with or without the AI mark (IPTC digital source type in XMP);
 * a JPEG of a size; a pixel bomb (a small JPEG whose header claims a huge picture)
 */
class DrivePictureFixtures
{
    /**
     * A PNG of `$width` x `$height` pixels; with `$aiImageKind` (`AIImageKind::GENERATED` / `EDITED`) its XMP carries
     * the AI mark (Core's {@see AIImageIptcTag}: an `iTXt` chunk after IHDR)
     */
    public static function buildPng(int $width, int $height, ?string $aiImageKind = null): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, (int)imagecolorallocate($image, 30, 120, 200));
        ob_start();
        imagepng($image);
        $pngBytes = (string)ob_get_clean();
        if ($pngBytes === '') {
            throw new RuntimeException('GD wrote no PNG.');
        }
        return $aiImageKind === null ? $pngBytes : AIImageIptcTag::buildImageBytesWithTagIfCarryingNeitherC2paNorXmp($pngBytes, $aiImageKind);
    }

    /** A JPEG of `$width` x `$height` pixels (GD, baseline: one SOF0 segment) */
    public static function buildJpeg(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, (int)imagecolorallocate($image, 200, 120, 30));
        ob_start();
        imagejpeg($image, null, 70);
        $jpegBytes = (string)ob_get_clean();
        if ($jpegBytes === '') {
            throw new RuntimeException('GD wrote no JPEG.');
        }
        return $jpegBytes;
    }

    /**
     * A pixel bomb: a 16 x 16 JPEG whose frame header (SOF0) claims `$claimedWidth` x `$claimedHeight` pixels; a few
     * hundred bytes that a decoder without a pixel cap would try to fill with gigabytes
     */
    public static function buildJpegClaimingSize(int $claimedWidth, int $claimedHeight): string
    {
        $jpegBytes = static::buildJpeg(16, 16);
        $frameHeaderOffset = strpos($jpegBytes, "\xFF\xC0");
        if ($frameHeaderOffset === false) {
            throw new RuntimeException('GD wrote no baseline frame header.');
        }
        // marker (2), segment length (2), precision (1), then height and width (2 bytes each, big-endian)
        return substr_replace($jpegBytes, pack('nn', $claimedHeight, $claimedWidth), $frameHeaderOffset + 5, 4);
    }
}
