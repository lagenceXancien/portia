<?php

declare(strict_types=1);

namespace Composio\Infrastructure\Http;

use Composio\Application\ComposioRequestException;
use Composio\Domain\Events\ConnectionRefusedEvent;
use Psr\EventDispatcher\EventDispatcherInterface;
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
    private const UPLOAD_PATH = '/api/v3.1/files/upload/request';
    /** What an Agent writes in a file field for a document of Portia (verrou 7, 08/12): Portia sends the file. */
    public const PORTIA_FILE = 'portia_document_id';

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
        private ?EventDispatcherInterface $events = null,
    ) {
    }

    /**
     * Every action of one toolkit, as name/description/schema.
     *
     * @return list<array{slug:string,description:string,parameters:array<string,mixed>,read_only:null|bool}>
     */
    public function actions(string $toolkit): array
    {
        $key = 'composio.tools.v4.' . preg_replace('/[^a-z0-9_]/', '_', $toolkit);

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
        try {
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
        } catch (ComposioRequestException $error) {
            if ($error->needsReauthorization()) {
                $this->events?->dispatch(new ConnectionRefusedEvent($userId, $connectedAccountId));
            }

            throw $error;
        }
    }

    /**
     * A file sent to Composio for an action that takes one (verrou 7, 08/12): what goes in its file field instead.
     *
     * @return array{name:string,mimetype:string,s3key:string}
     * @throws ComposioRequestException
     */
    public function upload(string $toolkit, string $slug, string $name, string $mimetype, string $bytes): array
    {
        $answer = $this->client->request('POST', self::UPLOAD_PATH, [
            'toolkit_slug' => $toolkit, 'tool_slug' => $slug, 'filename' => $name, 'mimetype' => $mimetype, 'md5' => md5($bytes),
        ]);
        $url = $answer['new_presigned_url'] ?? $answer['newPresignedUrl'] ?? null;
        $key = $answer['key'] ?? null;
        if (!is_string($url) || !is_string($key) || $key === '') {
            throw new ComposioRequestException('Composio gave no address to send the file to.');
        }
        $this->client->put($url, $bytes, $mimetype, ($answer['metadata']['storage_backend'] ?? '') === 'azure_blob_storage');

        return ['name' => $name, 'mimetype' => $mimetype, 's3key' => $key];
    }

    /**
     * @param array<string,mixed> $response
     * @return list<array{slug:string,description:string,parameters:array<string,mixed>,read_only:null|bool}>
     */
    /**
     * The schema a model reads, without what Composio writes for its own screens (14/11: each parameter was described
     * twice, once more as `human_parameter_*` and `title`; a third of Outlook's 20 actions, re-sent with every Agent
     * work). Only schema keywords go: a parameter named « title » stays.
     *
     * @param array<string,mixed> $schema
     * @return array<string,mixed>
     */
    public static function forModel(array $schema): array
    {
        $kept = array_diff_key($schema, array_flip(['title', 'human_parameter_name', 'human_parameter_description']));
        if (is_array($kept['properties'] ?? null)) {
            $kept['properties'] = array_map(static fn ($property) => is_array($property) ? self::forModel($property) : $property, $kept['properties']);
        }
        foreach (['items', 'additionalProperties'] as $nested) {
            if (is_array($kept[$nested] ?? null) && !array_is_list($kept[$nested])) {
                $kept[$nested] = self::forModel($kept[$nested]);
            }
        }
        foreach (['anyOf', 'oneOf', 'allOf'] as $choice) {
            if (is_array($kept[$choice] ?? null)) {
                $kept[$choice] = array_map(static fn ($option) => is_array($option) ? self::forModel($option) : $option, $kept[$choice]);
            }
        }
        // A file field (verrou 7, 08/12): a document of Portia is named by its id, and Portia sends it.
        if (($kept['file_uploadable'] ?? false) === true) {
            return ['anyOf' => [[
                'type' => 'object', 'required' => [self::PORTIA_FILE],
                'properties' => [self::PORTIA_FILE => ['type' => 'string',
                    'description' => 'The id of a document of Portia (as the list of the folder documents gives it): Portia sends its file.']],
            ], $kept]];
        }

        return $kept;
    }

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
                    ? self::forModel($parameters)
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
