<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\Views;

use Ai\Infrastructure\Services\Tools\CallException;
use Easy\Container\Attributes\Inject;
use Mcp\Domain\Entities\ConnectionEntity;
use Mcp\Infrastructure\Client\ClientCapabilities;
use Mcp\Infrastructure\Tools\ToolRunner;
use Psr\SimpleCache\CacheInterface;
use Psr\SimpleCache\InvalidArgumentException;

/**
 * Fetches a connector interface's HTML from its server (resources/read) and
 * works out what it may reach.
 *
 * Interfaces are templates -- the data comes separately, with each call --
 * so one is cached for a few minutes per connection: a conversation with a
 * dozen galleries asks the server once.
 */
final class InterfaceLoader
{
    private const TTL_SECONDS = 600;
    private const MAX_BYTES = 2097152;

    public function __construct(
        private readonly ToolRunner $runner,
        private readonly CacheInterface $cache,
        #[Inject('option.site.domain')]
        private readonly ?string $siteDomain = null,
    ) {
    }

    /**
     * @throws CallException The server could not be reached, or did not send
     *  an interface this chat can draw.
     */
    public function load(ConnectionEntity $connection, string $uri): InterfaceDocument
    {
        $key = 'mcp_ui_' . hash('sha256', $connection->getId()->getValue()->toString() . "\0" . $uri);

        try {
            $cached = $this->cache->get($key);
        } catch (InvalidArgumentException) {
            $cached = null;
        }

        if (is_array($cached) && is_string($cached['html'] ?? null)) {
            return new InterfaceDocument(
                $cached['html'],
                $cached['csp'],
                $cached['permissions'],
                $cached['prefers_border'],
            );
        }

        $document = $this->document($this->runner->readResource($connection, $uri), $uri);

        try {
            // Plain values, not the object: a cached object outlives the
            // class it was made from across an update.
            $this->cache->set($key, [
                'html' => $document->html,
                'csp' => $document->csp,
                'permissions' => $document->permissions,
                'prefers_border' => $document->prefersBorder,
            ], self::TTL_SECONDS);
        } catch (InvalidArgumentException) {
            // Only a cache; the next draw asks the server again.
        }

        return $document;
    }

    /**
     * @param array<string,mixed> $result A ReadResourceResult.
     * @throws CallException
     */
    private function document(array $result, string $uri): InterfaceDocument
    {
        $content = $this->content($result, $uri);

        if (is_string($content['text'] ?? null)) {
            $html = $content['text'];
        } elseif (is_string($content['blob'] ?? null)) {
            $html = base64_decode($content['blob'], true);
        } else {
            $html = false;
        }

        if ($html === false || trim($html) === '') {
            throw new CallException('The connector sent an empty interface.');
        }

        if (strlen($html) > self::MAX_BYTES) {
            throw new CallException('The connector\'s interface is too large to show.');
        }

        $ui = is_array($content['_meta']['ui'] ?? null) ? $content['_meta']['ui'] : [];
        $csp = is_array($ui['csp'] ?? null) ? $ui['csp'] : [];
        $own = $this->ownHost();

        return new InterfaceDocument(
            $html,
            [
                'connectDomains' => CspDomains::filter($csp['connectDomains'] ?? null, true, $own),
                'resourceDomains' => CspDomains::filter($csp['resourceDomains'] ?? null, false, $own),
                'frameDomains' => CspDomains::filter($csp['frameDomains'] ?? null, false, $own),
                'baseUriDomains' => CspDomains::filter($csp['baseUriDomains'] ?? null, false, $own),
            ],
            // Of the browser features an interface may ask for, only writing
            // to the clipboard is granted: camera, microphone and location
            // are not a third-party frame's to have.
            is_array($ui['permissions'] ?? null) && array_key_exists('clipboardWrite', $ui['permissions'])
                ? ['clipboardWrite' => (object) []]
                : [],
            is_bool($ui['prefersBorder'] ?? null) ? $ui['prefersBorder'] : null,
        );
    }

    /**
     * The content entry for the interface: the one with its address, else
     * the first, and only if it is an MCP App's HTML.
     *
     * @param array<string,mixed> $result
     * @return array<string,mixed>
     * @throws CallException
     */
    private function content(array $result, string $uri): array
    {
        $contents = is_array($result['contents'] ?? null) ? array_values($result['contents']) : [];
        $content = null;

        foreach ($contents as $entry) {
            if (is_array($entry) && ($entry['uri'] ?? null) === $uri) {
                $content = $entry;
                break;
            }
        }

        $content ??= is_array($contents[0] ?? null) ? $contents[0] : null;

        if ($content === null) {
            throw new CallException('The connector did not send its interface.');
        }

        if (!self::isAppHtml($content['mimeType'] ?? null)) {
            throw new CallException('The connector\'s interface is in a format this chat cannot show.');
        }

        return $content;
    }

    /**
     * "text/html;profile=mcp-app", allowing the spacing and case variations
     * a media type may have.
     */
    private static function isAppHtml(mixed $mime): bool
    {
        if (!is_string($mime)) {
            return false;
        }

        $parts = array_map('trim', explode(';', strtolower($mime)));

        if (array_shift($parts) !== 'text/html') {
            return false;
        }

        [, $profile] = explode(';', ClientCapabilities::UI_MIME_TYPE);

        return in_array(str_replace(['"', ' '], '', $profile), array_map(
            fn (string $p): string => str_replace(['"', ' '], '', $p),
            $parts
        ), true);
    }

    private function ownHost(): ?string
    {
        if ($this->siteDomain === null || $this->siteDomain === '') {
            return null;
        }

        $host = parse_url('https://' . preg_replace('#^https?://#i', '', $this->siteDomain), PHP_URL_HOST);

        return is_string($host) ? $host : null;
    }
}
