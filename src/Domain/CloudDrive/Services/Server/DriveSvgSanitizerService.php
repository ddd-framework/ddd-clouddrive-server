<?php

declare(strict_types=1);

namespace DDD\Domain\CloudDrive\Services\Server;

use DDD\Infrastructure\Exceptions\BadRequestException;
use DDD\Infrastructure\Services\Service;
use DDD\Infrastructure\Untrusted\SafeXml;
use DDD\Infrastructure\Untrusted\UntrustedContentException;
use DOMAttr;
use DOMElement;
use enshrined\svgSanitize\Sanitizer;

/**
 * The service's own SVG sanitiser: generic in the service, no host binding. The drive keeps
 * the uploaded bytes and serves this copy only as a picture (INLINE, THUMBNAIL); a download stays an attachment.
 *
 * Two passes:
 * 1. enshrined/svg-sanitize (allowlist of tags and attributes; strips DOCTYPE / DTD before parsing, parses with
 *    LIBXML_NONET, no entity expansion, no XXE; remote references removed): drops <script>, <foreignObject>, every
 *    on* event attribute, javascript: URLs, external <use> / <image>;
 * 2. a strict pass over the result: href / xlink:href only as a local "#fragment" (no data:, no remote URL), no
 *    attribute value with javascript: / vbscript: / data: or a url() that is not "#…", no <style> with @import or such
 *    a url(), no on* attribute, no <script> / <foreignObject> / <iframe> / <embed> / <object>.
 * Anything that cannot be parsed or ends up empty is refused: no copy, the SVG stays an attachment.
 */
class DriveSvgSanitizerService extends Service
{
    /** @var int A larger SVG is never sanitised (and never shown inline) */
    public const int MAX_SVG_BYTES = 2 * 1024 * 1024;

    /** @var string The client message of a refused SVG */
    public const string NOT_CLEANABLE_MESSAGE = 'SVG could not be cleaned';

    /** @var string[] Elements that never survive (lower-cased local names) */
    public const array FORBIDDEN_ELEMENTS = ['script', 'foreignobject', 'iframe', 'embed', 'object', 'handler', 'listener'];

    /** @var string[] Attributes holding a reference (lower-cased local names) */
    public const array REFERENCE_ATTRIBUTES = ['href'];

    /** The service always has its sanitiser (generic, no host binding) */
    public function hasSvgSanitizer(): bool
    {
        return true;
    }

    /** The sanitised SVG; null for a too large SVG or one that cannot be made safe (it stays an attachment) */
    public function sanitizeSvg(string $svgBytes): ?string
    {
        if (strlen($svgBytes) > static::MAX_SVG_BYTES) {
            return null;
        }
        try {
            return static::sanitize($svgBytes);
        } catch (BadRequestException) {
            return null;
        }
    }

    /**
     * @param string $dirtySvg the stored bytes
     * @return string the sanitised SVG (an XML document with an <svg> root)
     * @throws BadRequestException when it cannot be parsed or nothing is left
     */
    public static function sanitize(string $dirtySvg): string
    {
        $sanitizer = new Sanitizer();
        $sanitizer->removeRemoteReferences(true);
        $cleanSvg = $sanitizer->sanitize($dirtySvg);
        if (!is_string($cleanSvg) || trim($cleanSvg) === '') {
            throw new BadRequestException(static::NOT_CLEANABLE_MESSAGE);
        }
        try {
            // Core's safe loader: no entity expansion, no network, a DOCTYPE refused, size cap
            $domDocument = SafeXml::loadXml($cleanSvg);
        } catch (UntrustedContentException) {
            throw new BadRequestException(static::NOT_CLEANABLE_MESSAGE);
        }
        $rootElement = $domDocument->documentElement;
        if (!$rootElement instanceof DOMElement || strtolower($rootElement->localName) !== 'svg' || $domDocument->doctype !== null) {
            throw new BadRequestException(static::NOT_CLEANABLE_MESSAGE);
        }
        static::cleanElement($rootElement);
        $sanitizedSvg = $domDocument->saveXML($rootElement);
        if (!is_string($sanitizedSvg) || trim($sanitizedSvg) === '' || !static::isFreeOfActiveContent($sanitizedSvg)) {
            throw new BadRequestException(static::NOT_CLEANABLE_MESSAGE);
        }
        return '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . $sanitizedSvg . "\n";
    }

    /**
     * @param string $svg
     * @return bool Whether no active content is left (final check of the serialised result)
     */
    public static function isFreeOfActiveContent(string $svg): bool
    {
        $lowerSvg = strtolower($svg);
        foreach (['<!doctype', '<!entity', '<script', '<foreignobject', 'javascript:', 'vbscript:'] as $forbiddenMarker) {
            if (str_contains($lowerSvg, $forbiddenMarker)) {
                return false;
            }
        }
        return preg_match('/\son[a-z]+\s*=/i', $svg) !== 1;
    }

    /**
     * @param DOMElement $element
     * @return void
     */
    protected static function cleanElement(DOMElement $element): void
    {
        foreach (iterator_to_array($element->attributes) as $attribute) {
            /** @var DOMAttr $attribute */
            if (static::isForbiddenAttribute($attribute)) {
                $element->removeAttributeNode($attribute);
            }
        }
        foreach (iterator_to_array($element->childNodes) as $childNode) {
            if (!$childNode instanceof DOMElement) {
                continue;
            }
            $childName = strtolower($childNode->localName);
            if (in_array($childName, static::FORBIDDEN_ELEMENTS, true)
                || ($childName === 'style' && !static::isSafeStyleText((string)$childNode->textContent))
            ) {
                $element->removeChild($childNode);
                continue;
            }
            static::cleanElement($childNode);
        }
    }

    /**
     * @param DOMAttr $attribute
     * @return bool
     */
    protected static function isForbiddenAttribute(DOMAttr $attribute): bool
    {
        $attributeName = strtolower($attribute->localName);
        if (str_starts_with($attributeName, 'on')) {
            return true;
        }
        $value = (string)$attribute->value;
        $compactValue = strtolower((string)preg_replace('/[\s\x00-\x1F]+/', '', $value));
        if (in_array($attributeName, static::REFERENCE_ATTRIBUTES, true)) {
            return !str_starts_with(trim($value), '#');
        }
        if (str_contains($compactValue, 'javascript:') || str_contains($compactValue, 'vbscript:') || str_contains($compactValue, 'data:')) {
            return true;
        }
        return !static::usesOnlyLocalUrls($compactValue);
    }

    /**
     * @param string $styleText
     * @return bool A <style> without @import, scripts and non-local url()
     */
    protected static function isSafeStyleText(string $styleText): bool
    {
        $compactStyle = strtolower((string)preg_replace('/[\s\x00-\x1F]+/', '', $styleText));
        if (str_contains($compactStyle, '@import') || str_contains($compactStyle, 'javascript:') || str_contains($compactStyle, 'expression(')) {
            return false;
        }
        return static::usesOnlyLocalUrls($compactStyle);
    }

    /**
     * @param string $compactLowerValue
     * @return bool Whether every url(…) points to a local "#fragment"
     */
    protected static function usesOnlyLocalUrls(string $compactLowerValue): bool
    {
        if (!str_contains($compactLowerValue, 'url(')) {
            return true;
        }
        preg_match_all('/url\(([\'"]?)([^\'")]*)\1\)/', $compactLowerValue, $urlMatches);
        if (count($urlMatches[2]) !== substr_count($compactLowerValue, 'url(')) {
            return false;
        }
        foreach ($urlMatches[2] as $urlTarget) {
            if (!str_starts_with($urlTarget, '#')) {
                return false;
            }
        }
        return true;
    }
}
