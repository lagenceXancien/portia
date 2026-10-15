<?php

declare(strict_types=1);

namespace Composio\Infrastructure\Http;

use Composio\Application\ComposioRequestException;
use Psr\SimpleCache\CacheInterface;
use Throwable;

/**
 * Composio's tool catalogue and execution, in one file.
 *
 * The listing call is verified against the live service: it returns
 * {items, next_cursor, total_pages, current_page, total_items}, and each item
 * carries slug, description, input_parameters as JSON Schema, and tags.
 *
 * The execution call is verified too, on a real connected Gmail account. It
 * answers {data, successful, error, log_id} — and answers 200 even when the
 * action failed, which is why the caller reads `successful` rather than the
 * HTTP status.
 *
 * @see https://docs.composio.dev/reference/api-reference/tools
 */
final class ComposioCatalog
{
    private const TOOLS_PATH = '/api/v3.1/tools';
    private const EXECUTE_PATH = '/api/v3.1/tools/execute/';

    /**
     * A toolkit's action list barely moves, and a chat message must not wait
     * on a catalogue fetch. Long enough to stay out of the way, short enough
     * that a newly published action appears the same day.
     */
    private const CACHE_TTL = 3600;

    /** Assez pour choisir, pas assez pour peser en cache. */
    private const CATALOGUE_PAGE = 100;

    public function __construct(
        private ComposioClient $client,
        private ?CacheInterface $cache = null,
    ) {
    }

    /**
     * Every action of one toolkit, as name/description/schema.
     *
     * @return list<array{slug:string,description:string,parameters:array<string,mixed>,read_only:null|bool}>
     */
    public function actions(string $toolkit): array
    {
        $key = 'composio.tools.v2.' . preg_replace('/[^a-z0-9_]/', '_', $toolkit);

        try {
            $cached = $this->cache?->get($key);
        } catch (Throwable) {
            $cached = null;
        }

        if (is_array($cached)) {
            return $cached;
        }

        // The default page is twenty, and a real toolkit is far larger —
        // Gmail publishes sixty-three actions, GitHub nearly nine hundred.
        // Taking the default meant the caller filtered twenty alphabetical
        // ones down to eight, so a person got whichever tools happened to
        // start with an early letter. The caller caps the list after
        // filtering; it needs enough to choose from first.
        $actions = [];
        $cursor = null;
        $seen = [];
        do {
            $response = $this->client->request(
                'GET',
                self::TOOLS_PATH . '?toolkit_slug=' . rawurlencode($toolkit)
                    . '&limit=' . self::CATALOGUE_PAGE
                    . ($cursor === null ? '' : '&cursor=' . rawurlencode($cursor)),
            );
            foreach ($this->normalize($response) as $action) {
                $actions[$action['slug']] = $action;
            }
            $cursor = $response['next_cursor'] ?? null;
            if ($cursor !== null && $cursor !== '') {
                if (!is_string($cursor) || isset($seen[$cursor]) || count($seen) >= 50) {
                    throw new ComposioRequestException('Composio catalogue pagination did not complete.');
                }
                $seen[$cursor] = true;
            }
        } while ($cursor !== null && $cursor !== '');
        $actions = array_values($actions);

        try {
            $this->cache?->set($key, $actions, self::CACHE_TTL);
        } catch (Throwable) {
            // A cache that refuses a write costs a fetch, never an answer.
        }

        return $actions;
    }

    /**
     * Runs one action for one connected account, on behalf of one person.
     *
     * @param array<string,mixed> $arguments
     * @return array<string,mixed>
     */
    public function execute(
        string $slug,
        string $connectedAccountId,
        string $userId,
        array $arguments,
    ): array {
        return $this->client->request(
            'POST',
            self::EXECUTE_PATH . rawurlencode($slug),
            [
                'connected_account_id' => $connectedAccountId,
                // Naming the account is not enough: Composio wants to know on
                // whose behalf it runs. « User ID is required with connected
                // account » is what it answers otherwise.
                'user_id' => $userId,
                // An empty PHP array encodes as `[]`, and Composio answers
                // « Expected object, received array ». Casting keeps `{}` for
                // the many actions that take no argument at all, which is
                // where this would have failed every single time.
                'arguments' => (object) $arguments,
            ],
        );
    }

    /**
     * @param array<string,mixed> $response
     * @return list<array{slug:string,description:string,parameters:array<string,mixed>,read_only:null|bool}>
     */
    private function normalize(array $response): array
    {
        $items = $response['items'] ?? $response['data'] ?? [];

        if (!is_array($items)) {
            throw new ComposioRequestException('Composio returned no tool list.');
        }

        $actions = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }

            $slug = $item['slug'] ?? $item['name'] ?? null;
            if (!is_string($slug) || trim($slug) === '') {
                continue;
            }

            $parameters = $item['input_parameters'] ?? $item['parameters'] ?? null;

            $actions[] = [
                'slug' => trim($slug),
                // Composio tags an action that only observes with
                // `readOnlyHint`. Absence is not a statement that it writes —
                // it is simply no statement — so the caller decides what to
                // do with null rather than being told a falsehood.
                'read_only' => $this->readOnly($item),
                'description' => is_string($item['description'] ?? null)
                    ? trim($item['description'])
                    : '',
                // A model needs an object schema; anything else is unusable
                // and an empty one at least keeps the call well formed.
                'parameters' => is_array($parameters) && ($parameters['type'] ?? null) === 'object'
                    ? $parameters
                    : ['type' => 'object', 'properties' => (object) []],
            ];
        }

        return $actions;
    }

    /**
     * True when Composio says this action only observes, null when it says
     * nothing. Observed on the live catalogue: a Gmail read carries
     * `tags: ["important","readOnlyHint","openWorldHint","gmail"]`.
     *
     * @param array<string,mixed> $item
     */
    private function readOnly(array $item): ?bool
    {
        $tags = $item['tags'] ?? null;

        if (!is_array($tags) || $tags === []) {
            return null;
        }

        return in_array('readOnlyHint', $tags, true) ? true : null;
    }
}
