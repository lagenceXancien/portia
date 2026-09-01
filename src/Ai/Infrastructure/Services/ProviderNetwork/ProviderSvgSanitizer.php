<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\ProviderNetwork;

use Ai\Domain\Exceptions\ApiException;
use DOMDocument;
use DOMElement;

/** Allows passive provider SVGs while rejecting executable or remote content. */
final class ProviderSvgSanitizer
{
    private const SVG_NAMESPACE = 'http://www.w3.org/2000/svg';
    private const MAX_BYTES = 5 * 1024 * 1024;
    private const MAX_DIMENSION = 16384;
    private const MAX_PIXELS = 40_000_000;

    /** @var array<string,true> */
    private const ACTIVE_ELEMENTS = [
        'animate' => true,
        'animatemotion' => true,
        'animatetransform' => true,
        'audio' => true,
        'canvas' => true,
        'embed' => true,
        'foreignobject' => true,
        'iframe' => true,
        'link' => true,
        'meta' => true,
        'object' => true,
        'script' => true,
        'set' => true,
        'video' => true,
    ];

    public static function sanitize(string $contents): ProviderSvgDocument
    {
        if (
            $contents === ''
            || strlen($contents) > self::MAX_BYTES
            || preg_match('/<!\s*(?:DOCTYPE|ENTITY)\b/i', $contents)
        ) {
            throw new ApiException('Provider returned an unsafe SVG image.');
        }

        $document = new DOMDocument('1.0', 'UTF-8');
        $document->preserveWhiteSpace = false;
        $document->formatOutput = false;
        $document->resolveExternals = false;
        $document->substituteEntities = false;

        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            $loaded = $document->loadXML(
                $contents,
                LIBXML_NONET | LIBXML_NOBLANKS | LIBXML_COMPACT,
            );
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        $root = $document->documentElement;
        if (
            !$loaded
            || !$root instanceof DOMElement
            || strtolower($root->localName) !== 'svg'
            || $root->namespaceURI !== self::SVG_NAMESPACE
        ) {
            throw new ApiException('Provider returned invalid SVG bytes.');
        }

        foreach ($document->getElementsByTagName('*') as $element) {
            if (!$element instanceof DOMElement) {
                continue;
            }

            $name = strtolower($element->localName);
            if (
                isset(self::ACTIVE_ELEMENTS[$name])
                || ($element->namespaceURI !== null
                    && $element->namespaceURI !== ''
                    && $element->namespaceURI !== self::SVG_NAMESPACE)
            ) {
                throw new ApiException('Provider returned an active SVG image.');
            }

            if ($name === 'style') {
                self::assertSafeCss($element->textContent);
            }

            foreach ($element->attributes as $attribute) {
                $attributeName = strtolower($attribute->localName);
                $qualifiedName = strtolower($attribute->nodeName);
                $value = trim($attribute->nodeValue ?? '');

                if (
                    str_starts_with($attributeName, 'on')
                    || $qualifiedName === 'xml:base'
                    || $attributeName === 'src'
                ) {
                    throw new ApiException('Provider returned an active SVG image.');
                }

                if (
                    $attributeName === 'href'
                    && $value !== ''
                    && !str_starts_with($value, '#')
                ) {
                    throw new ApiException('Provider SVG references an external resource.');
                }

                if ($attributeName === 'style') {
                    self::assertSafeCss($value);
                }

                self::assertSafeValue($value);
            }
        }

        [$width, $height] = self::dimensions($root);
        $sanitized = $document->saveXML($root);
        if (!is_string($sanitized) || $sanitized === '') {
            throw new ApiException('Provider SVG could not be sanitized.');
        }

        return new ProviderSvgDocument($sanitized, $width, $height);
    }

    private static function assertSafeCss(string $css): void
    {
        if (preg_match('/@import|expression\s*\(|javascript\s*:|vbscript\s*:/i', $css)) {
            throw new ApiException('Provider returned an active SVG stylesheet.');
        }

        if (preg_match_all('/url\s*\(\s*([^)]+)\s*\)/i', $css, $matches)) {
            foreach ($matches[1] as $target) {
                $target = trim((string) $target, " \t\n\r\0\x0B\"'");
                if (!str_starts_with($target, '#')) {
                    throw new ApiException('Provider SVG stylesheet references an external resource.');
                }
            }
        }
    }

    private static function assertSafeValue(string $value): void
    {
        if (
            preg_match('/(?:javascript|vbscript)\s*:/i', $value)
            || preg_match('/data\s*:\s*(?:text\/html|image\/svg\+xml)/i', $value)
        ) {
            throw new ApiException('Provider returned an active SVG attribute.');
        }
    }

    /** @return array{int,int} */
    private static function dimensions(DOMElement $root): array
    {
        $width = self::length($root->getAttribute('width'));
        $height = self::length($root->getAttribute('height'));
        $viewBox = self::viewBox($root->getAttribute('viewBox'));

        if (($width === null || $height === null) && $viewBox !== null) {
            $width = $viewBox[0];
            $height = $viewBox[1];
        }

        if ($width === null || $height === null) {
            throw new ApiException('Provider SVG has no safe dimensions.');
        }

        $width = (int) ceil($width);
        $height = (int) ceil($height);
        if (
            $width < 1
            || $height < 1
            || $width > self::MAX_DIMENSION
            || $height > self::MAX_DIMENSION
            || $width * $height > self::MAX_PIXELS
        ) {
            throw new ApiException('Provider returned unsafe SVG dimensions.');
        }

        return [$width, $height];
    }

    private static function length(string $value): ?float
    {
        if (!preg_match('/^\s*([0-9]+(?:\.[0-9]+)?)\s*(?:px)?\s*$/i', $value, $match)) {
            return null;
        }

        $length = (float) $match[1];
        return is_finite($length) && $length > 0 ? $length : null;
    }

    /** @return null|array{float,float} */
    private static function viewBox(string $value): ?array
    {
        $parts = preg_split('/[\s,]+/', trim($value)) ?: [];
        if (count($parts) !== 4 || !is_numeric($parts[2]) || !is_numeric($parts[3])) {
            return null;
        }

        $width = (float) $parts[2];
        $height = (float) $parts[3];
        if (!is_finite($width) || !is_finite($height) || $width <= 0 || $height <= 0) {
            return null;
        }

        return [$width, $height];
    }
}
