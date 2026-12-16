<?php

declare(strict_types=1);

namespace Composio\Infrastructure\Http;

use Composio\Application\ComposioAuthConfigRequiredException;
use Composio\Application\ComposioRequestException;
use Psr\SimpleCache\CacheInterface;
use Throwable;

/**
 * What a toolkit actually is, in words a person recognises.
 *
 * Deriving a name from the slug gives « Github » and nothing else — no
 * sentence saying what the thing is, no mark to recognise it by. Composio
 * publishes all of it, so the screen that asks somebody to hand over their
 * mailbox can at least tell them what they are connecting to.
 *
 * Verified against the live service: GET /api/v3.1/toolkits/{slug} answers
 * {name, slug, meta:{description, logo, app_url, categories, tools_count}}.
 */
final class ComposioToolkitDirectory
{
    private const TOOLKIT_PATH = '/api/v3.1/toolkits/';
    private const LIST_PATH = '/api/v3.1/toolkits';
    private const AUTH_CONFIGS_PATH = '/api/v3.1/auth_configs';
    private const CREATE_AUTH_CONFIG_PATH = '/api/v3/auth_configs';
    private const PAGE = 24;
    /** A search result is looked up again within the hour, not fetched again. */
    private const SEARCH_TTL = 3600;

    /** A toolkit's name and logo change about never. */
    private const CACHE_TTL = 86400;

    public function __construct(
        private ComposioClient $client,
        private ?CacheInterface $cache = null,
    ) {
    }

    /**
     * One toolkit's public description, or a usable stand-in.
     *
     * Never throws: this decorates a screen, and a screen that cannot reach
     * Composio still has to show the connection the person already made.
     *
     * @return array{
     *     name:string,
     *     description:string,
     *     logo:null|string,
     *     url:null|string,
     *     category:null|string,
     *     actions:null|int
     * }
     */
    public function describe(string $slug): array
    {
        $slug = strtolower(trim($slug));
        $key = 'composio.toolkit.' . preg_replace('/[^a-z0-9_]/', '_', $slug);

        try {
            $cached = $this->cache?->get($key);
        } catch (Throwable) {
            $cached = null;
        }

        if (is_array($cached)) {
            return $cached;
        }

        try {
            $described = $this->fetch($slug);
        } catch (Throwable) {
            // Not cached: the next page load should try again rather than
            // keep showing a placeholder for a day.
            return $this->fallback($slug);
        }

        try {
            $this->cache?->set($key, $described, self::CACHE_TTL);
        } catch (Throwable) {
            // A cache that refuses a write costs a fetch, never a screen.
        }

        return $described;
    }

    /**
     * One page of Composio's catalogue — about 1,500 toolkits — for the
     * administration to pick from. Verified against the live service:
     * GET /api/v3.1/toolkits?search=&limit=&cursor= answers {items, next_cursor,
     * total_items}, each item {slug, name, meta, composio_managed_auth_schemes, no_auth}.
     *
     * @return array{items: list<array<string,mixed>>, next_cursor: ?string, total: ?int}
     */
    public function search(string $query, ?string $cursor = null, ?string $category = null): array
    {
        $query = mb_substr(trim($query), 0, 80);
        $category = $category === null ? '' : mb_substr(trim($category), 0, 60);
        // Composio answers 400 under three characters: nothing to ask it.
        if ($query !== '' && mb_strlen($query) < 3) {
            return ['items' => [], 'next_cursor' => null, 'total' => 0];
        }
        // Browsing shows the most used first; a search keeps Composio's relevance.
        $path = self::LIST_PATH . '?limit=' . self::PAGE
            . ($query === '' ? '&sort_by=usage' : '&search=' . rawurlencode($query))
            . ($category === '' ? '' : '&category=' . rawurlencode($category))
            . ($cursor === null || $cursor === '' ? '' : '&cursor=' . rawurlencode($cursor));
        $key = 'composio.catalogue.' . hash('sha256', $path);
        try { $cached = $this->cache?->get($key); } catch (Throwable) { $cached = null; }
        if (is_array($cached)) { return $cached; }

        $response = $this->client->request('GET', $path);
        $items = [];
        foreach (is_array($response['items'] ?? null) ? $response['items'] : [] as $item) {
            if (!is_array($item) || !is_string($item['slug'] ?? null) || !empty($item['deprecated']['is_deprecated'])) { continue; }
            $meta = is_array($item['meta'] ?? null) ? $item['meta'] : [];
            $categories = is_array($meta['categories'] ?? null) ? $meta['categories'] : [];
            $first = is_array($categories[0] ?? null) ? $categories[0] : [];
            $items[] = [
                'slug' => strtolower($item['slug']),
                'name' => $this->text($item['name'] ?? null) ?? $this->readableSlug($item['slug']),
                'description' => mb_substr($this->text($meta['description'] ?? null) ?? '', 0, 240),
                'logo' => $this->logo($meta['logo'] ?? null),
                'category' => $this->text($first['name'] ?? null),
                'actions' => is_int($meta['tools_count'] ?? null) ? $meta['tools_count'] : null,
                // Composio can hold the OAuth application itself: nothing to register.
                'managed' => !empty($item['composio_managed_auth_schemes']),
                'no_auth' => ($item['no_auth'] ?? false) === true,
            ];
        }
        $page = ['items' => $items, 'next_cursor' => is_string($response['next_cursor'] ?? null) && $response['next_cursor'] !== '' ? $response['next_cursor'] : null,
            'total' => is_int($response['total_items'] ?? null) ? $response['total_items'] : null];
        try { $this->cache?->set($key, $page, self::SEARCH_TTL); } catch (Throwable) {}
        return $page;
    }

    /**
     * The auth configurations already created in Composio for a toolkit, so
     * opening it can take the right one instead of asking for an identifier.
     *
     * @return list<array{id:string, name:string, enabled:bool, managed:bool}>
     */
    public function authConfigs(string $slug): array
    {
        $response = $this->client->request('GET', self::AUTH_CONFIGS_PATH . '?limit=20&toolkit_slug=' . rawurlencode(strtolower(trim($slug))));
        $configs = [];
        foreach (is_array($response['items'] ?? null) ? $response['items'] : [] as $item) {
            if (!is_array($item) || !is_string($item['id'] ?? null)) { continue; }
            $configs[] = ['id' => $item['id'], 'name' => $this->text($item['name'] ?? null) ?? $item['id'],
                'enabled' => strtoupper((string) ($item['status'] ?? '')) === 'ENABLED', 'managed' => ($item['is_composio_managed'] ?? false) === true];
        }
        // An enabled one first: it is the one to use.
        usort($configs, fn ($a, $b) => $b['enabled'] <=> $a['enabled']);
        return $configs;
    }

    /**
     * Creates the auth configuration Composio manages itself (its own OAuth
     * application), so a toolkit opens without registering anything. Per
     * the docs: POST /api/v3/auth_configs answers {toolkit, auth_config{id}}.
     */
    public function createManagedAuthConfig(string $slug): string
    {
        $response = $this->client->request('POST', self::CREATE_AUTH_CONFIG_PATH, [
            'toolkit' => ['slug' => strtolower(trim($slug))],
            'auth_config' => ['type' => 'use_composio_managed_auth'],
        ]);
        $id = is_array($response['auth_config'] ?? null) ? ($response['auth_config']['id'] ?? null) : null;
        if (!is_string($id) || $id === '') {
            throw new \RuntimeException('Composio created no auth configuration.');
        }
        return $id;
    }

    /**
     * Resolves an enabled Composio auth configuration for a toolkit on demand,
     * creating Composio's managed configuration when none exists yet.
     *
     * Lets every user connect any Composio toolkit immediately without an
     * administrator activating toolkits or creating auth configs one by one.
     *
     * @throws ComposioAuthConfigRequiredException when Composio cannot manage auth for this toolkit
     * @throws ComposioRequestException on network, credential, rate-limit or 5xx errors
     */
    public function resolveAuthConfig(string $slug): string
    {
        $slug = strtolower(trim($slug));
        $key = 'composio.auth_config.' . preg_replace('/[^a-z0-9_]/', '_', $slug);

        try {
            $cached = $this->cache?->get($key);
        } catch (Throwable) {
            $cached = null;
        }

        if (is_string($cached) && trim($cached) !== '') {
            return trim($cached);
        }

        $existing = $this->firstEnabledAuthConfig($slug);
        if ($existing !== null) {
            $this->rememberAuthConfig($key, $existing);

            return $existing;
        }

        try {
            $created = $this->createManagedAuthConfig($slug);
        } catch (Throwable $exception) {
            if (
                $exception instanceof ComposioRequestException
                && (
                    $exception->statusCode === null
                    || $exception->statusCode >= 500
                    || $exception->statusCode === 401
                    || $exception->statusCode === 429
                    || $exception->isPlatformCredentialFailure()
                )
            ) {
                throw $exception;
            }

            // A concurrent first connection may have just created the managed
            // auth config between our lookup and our POST.
            try {
                $raced = $this->firstEnabledAuthConfig($slug);
            } catch (Throwable) {
                $raced = null;
            }

            if ($raced !== null) {
                $this->rememberAuthConfig($key, $raced);

                return $raced;
            }

            throw new ComposioAuthConfigRequiredException(
                sprintf('Composio toolkit "%s" requires a manual auth configuration.', $slug),
                previous: $exception,
            );
        }

        $this->rememberAuthConfig($key, $created);

        return $created;
    }

    private function firstEnabledAuthConfig(string $slug): ?string
    {
        foreach ($this->authConfigs($slug) as $config) {
            if ($config['enabled'] && trim($config['id']) !== '') {
                return trim($config['id']);
            }
        }

        return null;
    }

    private function rememberAuthConfig(string $key, string $id): void
    {
        try {
            $this->cache?->set($key, $id, self::CACHE_TTL);
        } catch (Throwable) {
            // A cache write failure costs an extra lookup, never a connection.
        }
    }

    /** Only Composio's own logo host ends up in an <img src>. */
    public static function acceptedLogo(mixed $value): ?string
    {
        return is_string($value) && str_starts_with(trim($value), 'https://logos.composio.dev/') ? trim($value) : null;
    }

    /**
     * @return array{
     *     name:string,
     *     description:string,
     *     logo:null|string,
     *     url:null|string,
     *     category:null|string,
     *     actions:null|int
     * }
     */
    private function fetch(string $slug): array
    {
        $response = $this->client->request('GET', self::TOOLKIT_PATH . rawurlencode($slug));
        $meta = is_array($response['meta'] ?? null) ? $response['meta'] : [];

        $categories = is_array($meta['categories'] ?? null) ? $meta['categories'] : [];
        $first = is_array($categories[0] ?? null) ? $categories[0] : [];

        return [
            'name' => $this->text($response['name'] ?? null) ?? $this->readableSlug($slug),
            'description' => $this->text($meta['description'] ?? null) ?? '',
            // Only Composio's own logo host is accepted. The value arrives in
            // a response and ends up in an <img src>, so an unexpected scheme
            // there would be a link the page renders on somebody's behalf.
            'logo' => $this->logo($meta['logo'] ?? null),
            'url' => $this->httpsUrl($meta['app_url'] ?? null),
            'category' => $this->text($first['name'] ?? null),
            'actions' => is_int($meta['tools_count'] ?? null) ? $meta['tools_count'] : null,
        ];
    }

    /**
     * @return array{
     *     name:string,
     *     description:string,
     *     logo:null|string,
     *     url:null|string,
     *     category:null|string,
     *     actions:null|int
     * }
     */
    private function fallback(string $slug): array
    {
        return [
            'name' => $this->readableSlug($slug),
            'description' => '',
            'logo' => null,
            'url' => null,
            'category' => null,
            'actions' => null,
        ];
    }

    private function logo(mixed $value): ?string
    {
        return self::acceptedLogo($this->httpsUrl($value));
    }

    private function httpsUrl(mixed $value): ?string
    {
        $url = $this->text($value);

        return $url !== null && str_starts_with($url, 'https://') ? $url : null;
    }

    private function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private function readableSlug(string $slug): string
    {
        return ucwords(str_replace(['_', '-'], ' ', $slug));
    }
}
