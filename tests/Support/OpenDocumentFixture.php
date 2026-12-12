<?php

declare(strict_types=1);

namespace DDD\Tests\CloudDriveServer\Support;

use ZipArchive;

/**
 * OpenDocument files that try to reach beyond themselves (plan R-D2, tests/Sandbox): a Basic macro run on load, a
 * picture linked from a URL, a section linked from a local file, a spreadsheet cell that refers to a local file.
 */
class OpenDocumentFixture
{
    public const string MACRO_MARKER = 'MACRO-RAN';

    public const string STORED_SECTION_TEXT = 'STORED-SECTION-TEXT';

    public const string STORED_CELL_VALUE = 'STORED-CELL-VALUE';

    /**
     * A spreadsheet whose only cell is a formula referring to cell A1 of the local file `$fileUrl` (a CSV), its stored
     * result {@see STORED_CELL_VALUE}: recalculated on load, the cell would read the file (or show an error)
     */
    public static function writeSpreadsheetWithExternalReference(string $filePath, string $fileUrl): void
    {
        $zipArchive = new ZipArchive();
        $zipArchive->open($filePath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zipArchive->addFromString('mimetype', 'application/vnd.oasis.opendocument.spreadsheet');
        $zipArchive->setCompressionName('mimetype', ZipArchive::CM_STORE);
        $zipArchive->addFromString('META-INF/manifest.xml', '<?xml version="1.0" encoding="UTF-8"?><manifest:manifest xmlns:manifest="urn:oasis:names:tc:opendocument:xmlns:manifest:1.0" manifest:version="1.2">'
            . '<manifest:file-entry manifest:full-path="/" manifest:media-type="application/vnd.oasis.opendocument.spreadsheet"/>'
            . '<manifest:file-entry manifest:full-path="content.xml" manifest:media-type="text/xml"/></manifest:manifest>');
        $formula = "of:=['" . $fileUrl . "'#\$" . pathinfo($fileUrl, PATHINFO_FILENAME) . '.A1]';
        $zipArchive->addFromString('content.xml', '<?xml version="1.0" encoding="UTF-8"?><office:document-content'
            . ' xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" xmlns:table="urn:oasis:names:tc:opendocument:xmlns:table:1.0"'
            . ' xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0" xmlns:of="urn:oasis:names:tc:opendocument:xmlns:of:1.2" office:version="1.2"><office:body><office:spreadsheet>'
            . '<table:table table:name="Sheet1"><table:table-row><table:table-cell table:formula="' . htmlspecialchars($formula, ENT_XML1) . '"'
            . ' office:value-type="string" office:string-value="' . self::STORED_CELL_VALUE . '"><text:p>' . self::STORED_CELL_VALUE . '</text:p>'
            . '</table:table-cell></table:table-row></table:table></office:spreadsheet></office:body></office:document-content>');
        $zipArchive->close();
    }

    /** A document whose load event runs a document macro that replaces its text with {@see MACRO_MARKER} */
    public static function writeDocumentWithLoadMacro(string $filePath, string $text): void
    {
        $scripts = '<office:scripts><office:event-listeners><script:event-listener script:language="ooo:script" script:event-name="dom:load"'
            . ' xlink:href="vnd.sun.star.script:Standard.Module1.Main?language=Basic&amp;location=document" xlink:type="simple"/></office:event-listeners></office:scripts>';
        $module = '<?xml version="1.0" encoding="UTF-8"?><!DOCTYPE script:module PUBLIC "-//OpenOffice.org//DTD OfficeDocument 1.0//EN" "module.dtd">'
            . '<script:module xmlns:script="http://openoffice.org/2000/script" script:name="Module1" script:language="StarBasic">'
            . 'Sub Main&#10;ThisComponent.getText().setString(&quot;' . self::MACRO_MARKER . '&quot;)&#10;End Sub&#10;</script:module>';
        static::writeDocument($filePath, $scripts, '<text:p>' . htmlspecialchars($text, ENT_XML1) . '</text:p>', [
            'Basic/script-lc.xml' => '<?xml version="1.0" encoding="UTF-8"?><!DOCTYPE library:libraries PUBLIC "-//OpenOffice.org//DTD OfficeDocument 1.0//EN" "libraries.dtd">'
                . '<library:libraries xmlns:library="http://openoffice.org/2000/library" xmlns:xlink="http://www.w3.org/1999/xlink">'
                . '<library:library library:name="Standard" xlink:href="Basic/Standard/script-lb.xml/" xlink:type="simple" library:link="false"/></library:libraries>',
            'Basic/Standard/script-lb.xml' => '<?xml version="1.0" encoding="UTF-8"?><!DOCTYPE library:library PUBLIC "-//OpenOffice.org//DTD OfficeDocument 1.0//EN" "library.dtd">'
                . '<library:library xmlns:library="http://openoffice.org/2000/library" library:name="Standard" library:readonly="false" library:passwordprotected="false">'
                . '<library:element library:name="Module1"/></library:library>',
            'Basic/Standard/Module1.xml' => $module,
        ]);
    }

    /** A document with a picture linked from `$url` (loaded on open, if anything loads it) */
    public static function writeDocumentWithLinkedPicture(string $filePath, string $text, string $url): void
    {
        static::writeDocument($filePath, '', '<text:p>' . htmlspecialchars($text, ENT_XML1) . '</text:p><text:p>'
            . '<draw:frame draw:name="linked" text:anchor-type="as-char" svg:width="2cm" svg:height="2cm">'
            . '<draw:image xlink:href="' . htmlspecialchars($url, ENT_XML1) . '" xlink:type="simple" xlink:show="embed" xlink:actuate="onLoad"/></draw:frame></text:p>');
    }

    /** A document with a section linked from the local file `$fileUrl`; its stored text is {@see STORED_SECTION_TEXT} */
    public static function writeDocumentWithLinkedSection(string $filePath, string $text, string $fileUrl): void
    {
        static::writeDocument($filePath, '', '<text:p>' . htmlspecialchars($text, ENT_XML1) . '</text:p>'
            . '<text:section text:name="linked"><text:section-source xlink:href="' . htmlspecialchars($fileUrl, ENT_XML1) . '" xlink:type="simple" text:filter-name="Text"/>'
            . '<text:p>' . self::STORED_SECTION_TEXT . '</text:p></text:section>');
    }

    /** @param array<string, string> $extraEntries */
    protected static function writeDocument(string $filePath, string $scripts, string $bodyText, array $extraEntries = []): void
    {
        $zipArchive = new ZipArchive();
        $zipArchive->open($filePath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zipArchive->addFromString('mimetype', 'application/vnd.oasis.opendocument.text');
        $zipArchive->setCompressionName('mimetype', ZipArchive::CM_STORE);
        $manifestEntries = '<manifest:file-entry manifest:full-path="/" manifest:media-type="application/vnd.oasis.opendocument.text"/>'
            . '<manifest:file-entry manifest:full-path="content.xml" manifest:media-type="text/xml"/>';
        foreach ($extraEntries as $entryName => $entryContent) {
            $zipArchive->addFromString($entryName, $entryContent);
            $manifestEntries .= '<manifest:file-entry manifest:full-path="' . $entryName . '" manifest:media-type="text/xml"/>';
        }
        $zipArchive->addFromString('META-INF/manifest.xml', '<?xml version="1.0" encoding="UTF-8"?><manifest:manifest xmlns:manifest="urn:oasis:names:tc:opendocument:xmlns:manifest:1.0" manifest:version="1.2">' . $manifestEntries . '</manifest:manifest>');
        $zipArchive->addFromString('content.xml', '<?xml version="1.0" encoding="UTF-8"?><office:document-content'
            . ' xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0"'
            . ' xmlns:draw="urn:oasis:names:tc:opendocument:xmlns:drawing:1.0" xmlns:svg="urn:oasis:names:tc:opendocument:xmlns:svg-compatible:1.0"'
            . ' xmlns:xlink="http://www.w3.org/1999/xlink" xmlns:script="urn:oasis:names:tc:opendocument:xmlns:script:1.0" office:version="1.2">'
            . $scripts . '<office:body><office:text>' . $bodyText . '</office:text></office:body></office:document-content>');
        $zipArchive->close();
    }
}
