<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

/**
 * Small PDFs for the preview tests: a valid one-page PDF of a page size (a filled rectangle on it), and one whose
 * content needs a user password (RC4, made once with Ghostscript's pdfwrite: user password `user`)
 */
class DrivePdfFixtures
{
    /**
     * A one-page PDF of `$widthPoints` x `$heightPoints` with a filled rectangle; `$pageCount` pages of that size
     */
    public static function buildPdf(int $widthPoints = 612, int $heightPoints = 792, int $pageCount = 1): string
    {
        $objects = [];
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $pageObjectNumbers = [];
        for ($pageIndex = 0; $pageIndex < $pageCount; $pageIndex++) {
            $pageObjectNumbers[] = 3 + 2 * $pageIndex;
        }
        $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', array_map(static fn(int $number): string => $number . ' 0 R', $pageObjectNumbers)) . '] /Count ' . $pageCount . ' >>';
        foreach ($pageObjectNumbers as $pageIndex => $pageObjectNumber) {
            $content = sprintf("%.2F %.2F %.2F rg %d %d %d %d re f\n", 0.1 + 0.2 * ($pageIndex % 4), 0.4, 0.8, 36, 36, $widthPoints - 72, $heightPoints - 72);
            $objects[$pageObjectNumber] = sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %d %d] /Contents %d 0 R >>', $widthPoints, $heightPoints, $pageObjectNumber + 1);
            $objects[$pageObjectNumber + 1] = '<< /Length ' . strlen($content) . " >>\nstream\n" . $content . "endstream";
        }
        ksort($objects);
        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $number => $body) {
            $offsets[$number] = strlen($pdf);
            $pdf .= $number . " 0 obj\n" . $body . "\nendobj\n";
        }
        $xrefOffset = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }
        return $pdf . "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n" . $xrefOffset . "\n%%EOF\n";
    }

    /**
     * A scanned PDF: every page is one grey picture of its line of text (GD's built-in font, scaled up), without a
     * text layer (pdftotext reads nothing); an empty line gives a blank page. Pages of `$textPageLines` with a key
     * in `$textLayerPageIndexes` get a real text layer (Helvetica) instead.
     *
     * @param string[] $pageLines one line per page
     * @param int[] $textLayerPageIndexes 0-based pages drawn as text
     */
    public static function buildScannedPdf(array $pageLines, array $textLayerPageIndexes = []): string
    {
        $objects = [];
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';
        $pageObjectNumbers = [];
        $nextObjectNumber = 4;
        foreach (array_values($pageLines) as $pageIndex => $pageLine) {
            $pageObjectNumber = $nextObjectNumber;
            $contentObjectNumber = $nextObjectNumber + 1;
            $imageObjectNumber = $nextObjectNumber + 2;
            $nextObjectNumber += 3;
            $pageObjectNumbers[] = $pageObjectNumber;
            if (in_array($pageIndex, $textLayerPageIndexes, true)) {
                $content = 'BT /F1 18 Tf 72 700 Td (' . addcslashes($pageLine, '()\\') . ") Tj ET\n";
                $objects[$pageObjectNumber] = sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 3 0 R >> >> /Contents %d 0 R >>', $contentObjectNumber);
                $objects[$contentObjectNumber] = '<< /Length ' . strlen($content) . " >>\nstream\n" . $content . 'endstream';
                $objects[$imageObjectNumber] = '<< >>';
                continue;
            }
            [$imageWidth, $imageHeight, $greyPixels] = static::buildGreyTextPicture($pageLine);
            $compressedPixels = (string)gzcompress($greyPixels);
            $content = sprintf("q 540 0 0 %.2F 36 600 cm /Im1 Do Q\n", 540 * $imageHeight / $imageWidth);
            $objects[$pageObjectNumber] = sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /XObject << /Im1 %d 0 R >> >> /Contents %d 0 R >>', $imageObjectNumber, $contentObjectNumber);
            $objects[$contentObjectNumber] = '<< /Length ' . strlen($content) . " >>\nstream\n" . $content . 'endstream';
            $objects[$imageObjectNumber] = sprintf('<< /Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace /DeviceGray /BitsPerComponent 8 /Filter /FlateDecode /Length %d >>', $imageWidth, $imageHeight, strlen($compressedPixels))
                . "\nstream\n" . $compressedPixels . "\nendstream";
        }
        $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', array_map(static fn(int $number): string => $number . ' 0 R', $pageObjectNumbers)) . '] /Count ' . count($pageObjectNumbers) . ' >>';
        ksort($objects);
        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $number => $body) {
            $offsets[$number] = strlen($pdf);
            $pdf .= $number . " 0 obj\n" . $body . "\nendobj\n";
        }
        $xrefOffset = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }
        return $pdf . "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n" . $xrefOffset . "\n%%EOF\n";
    }

    /**
     * One line of black text on white as 8-bit grey pixels (GD's font 5, scaled up four times)
     *
     * @return array{0: int, 1: int, 2: string} width, height, pixels (test fixture tuple)
     */
    protected static function buildGreyTextPicture(string $line): array
    {
        $scale = 4;
        $padding = 8;
        $smallWidth = max(1, imagefontwidth(5) * strlen($line)) + 2 * $padding;
        $smallHeight = imagefontheight(5) + 2 * $padding;
        $smallImage = imagecreatetruecolor($smallWidth, $smallHeight);
        imagefill($smallImage, 0, 0, imagecolorallocate($smallImage, 255, 255, 255));
        if ($line !== '') {
            imagestring($smallImage, 5, $padding, $padding, $line, imagecolorallocate($smallImage, 0, 0, 0));
        }
        $width = $smallWidth * $scale;
        $height = $smallHeight * $scale;
        $image = imagecreatetruecolor($width, $height);
        imagecopyresized($image, $smallImage, 0, 0, 0, 0, $width, $height, $smallWidth, $smallHeight);
        $greyPixels = '';
        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $greyPixels .= chr(imagecolorat($image, $x, $y) & 0xFF);
            }
        }
        return [$width, $height, $greyPixels];
    }

    /** A PDF whose pages need the user password: pdftoppm refuses it without one */
    public static function buildEncryptedPdf(): string
    {
        return (string)base64_decode(self::ENCRYPTED_PDF_BASE64, true);
    }

    /** A PDF header followed by no PDF at all */
    public static function buildBrokenPdf(): string
    {
        return "%PDF-1.7\n" . str_repeat("this is no object\n", 20) . "%%EOF\n";
    }

    /** @var string The encrypted PDF (the page of {@see buildPdf()}, user password `user`, owner password `owner`, 128-bit RC4) */
    public const string ENCRYPTED_PDF_BASE64 = 'JVBERi0xLjcKJcfsj6IKJSVJbnZvY2F0aW9uOiBncyAtcSAtc0RFVklDRT1wZGZ3cml0ZSAtc093bmVyUGFzc3dvcmQ9PyAtc1Vz'
        . 'ZXJQYXNzd29yZD0/IC1kRW5jcnlwdGlvblI9MyAtZEtleUxlbmd0aD0xMjggPyA/ID8KNSAwIG9iago8PC9MZW5ndGggNiAwIFIv'
        . 'RmlsdGVyIC9GbGF0ZURlY29kZT4+CnN0cmVhbQr4eoo46QGcOOwzoQnaBFq5IFyJ6ZFt0HmLL9YRYw5fWY8TZePIUTm7rX9bIrG+'
        . 'bkTJPnsEtf19GTEWvi/3yEVTBjfq/mVuZHN0cmVhbQplbmRvYmoKNCAwIG9iago8PC9UeXBlL1BhZ2UvTWVkaWFCb3ggWzAgMCA2'
        . 'MTIgNzkyXQovUGFyZW50IDMgMCBSCi9SZXNvdXJjZXM8PC9Qcm9jU2V0Wy9QREZdCj4+Ci9Db250ZW50cyA1IDAgUgo+PgplbmRv'
        . 'YmoKMyAwIG9iago8PCAvVHlwZSAvUGFnZXMgL0tpZHMgWwo0IDAgUgpdIC9Db3VudCAxCj4+CmVuZG9iagoxIDAgb2JqCjw8L1R5'
        . 'cGUgL0NhdGFsb2cgL1BhZ2VzIDMgMCBSCi9NZXRhZGF0YSA4IDAgUgo+PgplbmRvYmoKOCAwIG9iago8PC9UeXBlL01ldGFkYXRh'
        . 'Ci9TdWJ0eXBlL1hNTC9MZW5ndGggMTQ1Mz4+c3RyZWFtCjw/eHBhY2tldCBiZWdpbj0n77u/JyBpZD0nVzVNME1wQ2VoaUh6cmVT'
        . 'ek5UY3prYzlkJz8+Cjw/YWRvYmUteGFwLWZpbHRlcnMgZXNjPSJDUkxGIj8+Cjx4OnhtcG1ldGEgeG1sbnM6eD0nYWRvYmU6bnM6'
        . 'bWV0YS8nIHg6eG1wdGs9J1hNUCB0b29sa2l0IDIuOS4xLTEzLCBmcmFtZXdvcmsgMS42Jz4KPHJkZjpSREYgeG1sbnM6cmRmPSdo'
        . 'dHRwOi8vd3d3LnczLm9yZy8xOTk5LzAyLzIyLXJkZi1zeW50YXgtbnMjJyB4bWxuczppWD0naHR0cDovL25zLmFkb2JlLmNvbS9p'
        . 'WC8xLjAvJz4KPHJkZjpEZXNjcmlwdGlvbiByZGY6YWJvdXQ9IiIgeG1sbnM6cGRmPSdodHRwOi8vbnMuYWRvYmUuY29tL3BkZi8x'
        . 'LjMvJyBwZGY6UHJvZHVjZXI9J0dQTCBHaG9zdHNjcmlwdCAxMC4wNS4xJy8+CjxyZGY6RGVzY3JpcHRpb24gcmRmOmFib3V0PSIi'
        . 'IHhtbG5zOnhtcD0naHR0cDovL25zLmFkb2JlLmNvbS94YXAvMS4wLyc+PHhtcDpNb2RpZnlEYXRlPjIwMjYtMTItMTNUMDg6NDk6'
        . 'MzQrMDE6MDA8L3htcDpNb2RpZnlEYXRlPgo8eG1wOkNyZWF0ZURhdGU+MjAyNi0xMi0xM1QwODo0OTozNCswMTowMDwveG1wOkNy'
        . 'ZWF0ZURhdGU+Cjx4bXA6TWV0YWRhdGFEYXRlPjIwMjYtMTItMTNUMDg6NDk6MzQrMDE6MDA8L3htcDpNZXRhZGF0YURhdGU+Cjx4'
        . 'bXA6Q3JlYXRvclRvb2w+VW5rbm93bkFwcGxpY2F0aW9uPC94bXA6Q3JlYXRvclRvb2w+PC9yZGY6RGVzY3JpcHRpb24+CjxyZGY6'
        . 'RGVzY3JpcHRpb24gcmRmOmFib3V0PSIiIHhtbG5zOnhtcE1NPSdodHRwOi8vbnMuYWRvYmUuY29tL3hhcC8xLjAvbW0vJyB4bXBN'
        . 'TTpEb2N1bWVudElEPSd1dWlkOjQ5OWFmNDE5LTJlZTYtMTFmZC0wMDAwLWY1MDVkZjQxMTY5OCcvPgo8cmRmOkRlc2NyaXB0aW9u'
        . 'IHJkZjphYm91dD0iIiB4bWxuczp4bXBNTT0naHR0cDovL25zLmFkb2JlLmNvbS94YXAvMS4wL21tLycgeG1wTU06UmVuZGl0aW9u'
        . 'Q2xhc3M9J2RlZmF1bHQnLz4KPHJkZjpEZXNjcmlwdGlvbiByZGY6YWJvdXQ9IiIgeG1sbnM6eG1wTU09J2h0dHA6Ly9ucy5hZG9i'
        . 'ZS5jb20veGFwLzEuMC9tbS8nIHhtcE1NOlZlcnNpb25JRD0nMScvPgo8cmRmOkRlc2NyaXB0aW9uIHJkZjphYm91dD0iIiB4bWxu'
        . 'czpkYz0naHR0cDovL3B1cmwub3JnL2RjL2VsZW1lbnRzLzEuMS8nIGRjOmZvcm1hdD0nYXBwbGljYXRpb24vcGRmJz48ZGM6dGl0'
        . 'bGU+PHJkZjpBbHQ+PHJkZjpsaSB4bWw6bGFuZz0neC1kZWZhdWx0Jz5VbnRpdGxlZDwvcmRmOmxpPjwvcmRmOkFsdD48L2RjOnRp'
        . 'dGxlPjwvcmRmOkRlc2NyaXB0aW9uPgo8L3JkZjpSREY+CjwveDp4bXBtZXRhPgogICAgICAgICAgICAgICAgICAgICAgICAgICAg'
        . 'ICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAKICAgICAgICAgICAgICAgICAgICAgICAgICAgICAg'
        . 'ICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgCjw/eHBhY2tldCBlbmQ9J3cnPz4KZW5kc3RyZWFtCmVu'
        . 'ZG9iago3IDAgb2JqCjw8L0ZpbHRlci9GbGF0ZURlY29kZQovVHlwZS9PYmpTdG0KL04gMgovRmlyc3QgOC9MZW5ndGggMTAyPj5z'
        . 'dHJlYW0K9fnW2K6Hu+soLr2jqQap25eTbmW9bZJ+/ataQFaYn6YUosKtVYtK1mrgY01wFzWCs7vtbg4AVpIJW1kB7Ovm/DVzdmAS'
        . 'by/OWhTHdG2LUun7EB0WNUc6eT2JuxiZnMoFa5Fxzf8JCmVuZHN0cmVhbQplbmRvYmoKOSAwIG9iago8PC9GaWx0ZXIgL1N0YW5k'
        . 'YXJkIC9WIDIgL0xlbmd0aCAxMjggL1IgMyAvUCAtNCAvTyAoC6ODX4j5A4jnTlRYQSXOFCvg3iTGsNN3RuB1uJF1ZnEpCi9VICjq'
        . 'lx1Swdt0VI6tntruxckJXCi/Tl5OdYpBZABOVv/6AQgpPj4KZW5kb2JqCjEwIDAgb2JqCjw8Ci9UeXBlIC9YUmVmCi9TaXplIDEx'
        . 'Ci9Sb290IDEgMCBSIC9JbmZvIDIgMCBSCi9JRCBbPEE3QTc1M0IzQjVCODM0NkY0OTlGMkFDNDE0MjQxMjA2PjxBN0E3NTNCM0I1'
        . 'QjgzNDZGNDk5RjJBQzQxNDI0MTIwNj5dCi9FbmNyeXB0IDkgMCBSIC9JbmRleCBbMCAxMSBdCi9XIFsxIDIgMl0KL0ZpbHRlciAv'
        . 'RmxhdGVEZWNvZGUvTGVuZ3RoIDUyCj4+CnN0cmVhbQp4nGNgYPj/n5FxKwMDEwM7AyMjYxUDkOQAEgx1EDEGRvZ3ILGvQIJjE5Dg'
        . 'dGBgAADR8gbACmVuZHN0cmVhbQplbmRvYmoKc3RhcnR4cmVmCjIzNjgKJSVFT0YK';
}
