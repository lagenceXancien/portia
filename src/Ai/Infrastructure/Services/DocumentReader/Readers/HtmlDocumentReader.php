<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\DocumentReader\Readers;

use Ai\Infrastructure\Services\DocumentReader\DocumentReaderInterface;
use DOMDocument;
use DOMXPath;
use Override;

class HtmlDocumentReader implements DocumentReaderInterface
{
    private const SUPPORTED_IDENTIFIERS = [
        'text/html',
        'html',
        'xhtml',
        'htm'
    ];

    /** @var string[] Elements to remove before conversion */
    private const ELEMENTS_TO_REMOVE = [
        'script',
        'style',
        'noscript',
        'iframe',
        'nav',
        'header',
        'footer',
        'aside',
        'form',
        'button',
        'input',
        'select',
        'textarea',
        'svg',
        'canvas',
        'video',
        'audio',
        'object',
        'embed',
    ];

    #[Override]
    public function supports(string $identifier): bool
    {
        $identifier = strtolower(trim($identifier));

        // Extract MIME type (strip charset and other parameters)
        $mimeType = trim(explode(';', $identifier)[0]);

        return in_array($mimeType, self::SUPPORTED_IDENTIFIERS, true)
            || stripos($identifier, '<!doctype html') === 0
            || stripos($identifier, '<html') === 0;
    }

    #[Override]
    public function read(string $contents, ?int $max = null): string
    {
        $dom = new DOMDocument();
        @$dom->loadHTML(
            mb_encode_numericentity($contents, [0x80, 0x10FFFF, 0, ~0], 'UTF-8'),
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING
        );

        // Remove non-content elements
        $this->removeNonContentElements($dom);

        // Try to extract main content area, fallback to body
        $contentHtml = $this->extractMainContent($dom);

        // Convert HTML to plain text
        $text = strip_tags($contentHtml);

        // Clean up the text output
        $text = $this->cleanText($text);

        // Apply max length limit if specified
        if ($max !== null && mb_strlen($text) > $max) {
            $text = mb_substr($text, 0, $max);
            // Try to cut at a word boundary
            $lastSpace = mb_strrpos($text, ' ');
            if ($lastSpace !== false && $lastSpace > $max * 0.8) {
                $text = mb_substr($text, 0, $lastSpace);
            }
        }

        return trim($text);
    }

    /**
     * Remove non-content elements from the DOM
     */
    private function removeNonContentElements(DOMDocument $dom): void
    {
        $xpath = new DOMXPath($dom);

        foreach (self::ELEMENTS_TO_REMOVE as $tagName) {
            $nodes = $xpath->query("//{$tagName}");
            if ($nodes === false) {
                continue;
            }

            foreach ($nodes as $node) {
                $node->parentNode?->removeChild($node);
            }
        }

        // Remove elements with common non-content classes/ids
        $nonContentSelectors = [
            "//*[contains(@class, 'sidebar')]",
            "//*[contains(@class, 'navigation')]",
            "//*[contains(@class, 'menu')]",
            "//*[contains(@class, 'footer')]",
            "//*[contains(@class, 'header')]",
            "//*[contains(@class, 'advertisement')]",
            "//*[contains(@class, 'ad-')]",
            "//*[contains(@class, 'cookie')]",
            "//*[contains(@class, 'popup')]",
            "//*[contains(@class, 'modal')]",
            "//*[contains(@id, 'sidebar')]",
            "//*[contains(@id, 'navigation')]",
            "//*[contains(@id, 'menu')]",
            "//*[contains(@id, 'footer')]",
            "//*[contains(@id, 'header')]",
            "//*[contains(@id, 'cookie')]",
        ];

        foreach ($nonContentSelectors as $selector) {
            $nodes = $xpath->query($selector);
            if ($nodes === false) {
                continue;
            }

            foreach ($nodes as $node) {
                $node->parentNode?->removeChild($node);
            }
        }

        // Remove HTML comments
        $comments = $xpath->query('//comment()');
        if ($comments !== false) {
            foreach ($comments as $comment) {
                $comment->parentNode?->removeChild($comment);
            }
        }
    }

    /**
     * Try to extract the main content area of the page
     */
    private function extractMainContent(DOMDocument $dom): string
    {
        $xpath = new DOMXPath($dom);

        // Priority order for main content detection
        $contentSelectors = [
            '//main',
            '//article',
            "//*[@role='main']",
            "//*[contains(@class, 'content')]",
            "//*[contains(@class, 'main')]",
            "//*[contains(@id, 'content')]",
            "//*[contains(@id, 'main')]",
            '//body',
        ];

        foreach ($contentSelectors as $selector) {
            $nodes = $xpath->query($selector);
            if ($nodes !== false && $nodes->length > 0) {
                $node = $nodes->item(0);
                if ($node !== null) {
                    $html = $dom->saveHTML($node);
                    if ($html !== false && !empty(trim(strip_tags($html)))) {
                        return $html;
                    }
                }
            }
        }

        // Fallback to entire document
        return $dom->saveHTML() ?: '';
    }

    /**
     * Clean up the text output
     */
    private function cleanText(string $text): string
    {
        // Decode HTML entities
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        // Normalize whitespace: collapse multiple spaces/tabs to single space
        $text = preg_replace('/[ \t]+/', ' ', $text) ?? $text;

        // Remove excessive blank lines (more than 2 consecutive)
        $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;

        // Remove lines that are just whitespace
        $text = preg_replace("/^[ \t]+$/m", "", $text) ?? $text;

        // Remove zero-width characters and other invisible unicode
        $text = preg_replace('/[\x{200B}-\x{200D}\x{FEFF}]/u', '', $text) ?? $text;

        return trim($text);
    }
}
