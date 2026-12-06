<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use DDD\Domain\Common\Entities\MediaItems\AIImageIptcTag;
use RuntimeException;

/** Small pictures for the picture facts tests: a PNG of a size, with or without the AI mark (IPTC digital source type in XMP) */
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
}
