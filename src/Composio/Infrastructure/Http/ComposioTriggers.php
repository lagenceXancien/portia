<?php

declare(strict_types=1);

namespace Composio\Infrastructure\Http;

use Composio\Application\ComposioRequestException;

/**
 * Composio v3 / v3.1 trigger types & trigger instances HTTP client (PR C).
 *
 * @see https://docs.composio.dev/reference/api-reference/triggers
 */
final class ComposioTriggers
{
    private const TYPES_PATH = '/api/v3/triggers_types';
    private const UPSERT_PREFIX = '/api/v3.1/trigger_instances/';
    private const MANAGE_PREFIX = '/api/v3/trigger_instances/manage/';

    public function __construct(private ComposioClient $client)
    {
    }

    public function isConfigured(): bool
    {
        return $this->client->isConfigured();
    }

    /**
     * Lists available trigger types for one or more toolkit slugs (e.g. ['gmail', 'hubspot']).
     *
     * @param list<string> $toolkitSlugs
     * @return list<array{
     *     slug: string,
     *     name: string,
     *     description: string,
     *     toolkit: string,
     *     config_schema: array<string, mixed>
     * }>
     */
    public function listTypes(array $toolkitSlugs, int $limit = 100): array
    {
        $clean = array_values(array_unique(array_filter(array_map(
            static fn (string $s): string => strtolower(trim($s)),
            $toolkitSlugs,
        ))));
        if ($clean === []) {
            return [];
        }

        $query = http_build_query([
            'toolkit_slugs' => implode(',', $clean),
            'limit' => max(1, min($limit, 200)),
        ]);

        /** @var array<array-key, mixed> $response JSON may decode to a bare list. */
        $response = $this->client->request('GET', self::TYPES_PATH . '?' . $query);
        $items = $response['items'] ?? $response['data'] ?? (array_is_list($response) ? $response : []);
        if (!is_array($items)) {
            return [];
        }

        $out = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $normalized = $this->normalizeType($item);
            if ($normalized !== null) {
                $out[] = $normalized;
            }
        }

        return $out;
    }

    /**
     * Reads one trigger type definition by slug.
     *
     * @return array{slug: string, name: string, description: string, toolkit: string, config_schema: array<string, mixed>}
     */
    public function getType(string $slug): array
    {
        $clean = trim($slug);
        if ($clean === '') {
            throw new ComposioRequestException('Trigger slug is required.');
        }

        $response = $this->client->request('GET', self::TYPES_PATH . '/' . rawurlencode($clean));
        $normalized = $this->normalizeType($response);
        if ($normalized === null) {
            throw new ComposioRequestException('Invalid trigger definition returned by Composio.');
        }

        return $normalized;
    }

    /**
     * Creates or updates a trigger instance on a user's connected account.
     *
     * @param array<string, mixed> $config
     * @return array{trigger_id: string, raw: array<string, mixed>}
     */
    public function upsertInstance(string $slug, string $connectedAccountId, array $config = []): array
    {
        $cleanSlug = trim($slug);
        $cleanAccount = trim($connectedAccountId);
        if ($cleanSlug === '' || $cleanAccount === '') {
            throw new ComposioRequestException('Trigger slug and connected account are required.');
        }

        $payload = [
            'connected_account_id' => $cleanAccount,
            'trigger_config' => $config === [] ? (object) [] : $config,
        ];

        $response = $this->client->request(
            'POST',
            self::UPSERT_PREFIX . rawurlencode($cleanSlug) . '/upsert',
            $payload,
        );

        $triggerId = $this->firstString($response, ['trigger_id', 'triggerId', 'id']);
        if ($triggerId === null) {
            throw new ComposioRequestException('Composio did not return a trigger identifier.');
        }

        return [
            'trigger_id' => $triggerId,
            'raw' => $response,
        ];
    }

    /** Enables or pauses a live Composio trigger instance. */
    public function setEnabled(string $triggerId, bool $enabled): void
    {
        $clean = trim($triggerId);
        if ($clean === '') {
            return;
        }

        $this->client->request(
            'PATCH',
            self::MANAGE_PREFIX . rawurlencode($clean),
            ['status' => $enabled ? 'enable' : 'disable'],
        );
    }

    /** Permanently deletes a Composio trigger instance (404 treated as already deleted). */
    public function deleteInstance(string $triggerId): void
    {
        $clean = trim($triggerId);
        if ($clean === '') {
            return;
        }

        try {
            $this->client->request('DELETE', self::MANAGE_PREFIX . rawurlencode($clean));
        } catch (ComposioRequestException $error) {
            if ($error->statusCode !== 404) {
                throw $error;
            }
        }
    }

    /**
     * @param array<string, mixed> $item
     * @return null|array{slug: string, name: string, description: string, toolkit: string, config_schema: array<string, mixed>}
     */
    private function normalizeType(array $item): ?array
    {
        $slug = $this->firstString($item, ['slug', 'enum']);
        if ($slug === null) {
            return null;
        }

        $toolkitRaw = $item['toolkit'] ?? $item['app'] ?? null;
        $toolkit = '';
        if (is_array($toolkitRaw)) {
            $toolkit = strtolower(trim((string) ($toolkitRaw['slug'] ?? $toolkitRaw['name'] ?? '')));
        } elseif (is_string($toolkitRaw)) {
            $toolkit = strtolower(trim($toolkitRaw));
        }
        if ($toolkit === '' && str_contains($slug, '_')) {
            $toolkit = strtolower(explode('_', $slug, 2)[0]);
        }

        $schema = is_array($item['config'] ?? null)
            ? $item['config']
            : (is_array($item['config_schema'] ?? null) ? $item['config_schema'] : []);

        return [
            'slug' => $slug,
            'name' => $this->firstString($item, ['name', 'display_name']) ?? $slug,
            'description' => trim((string) ($item['description'] ?? '')),
            'toolkit' => $toolkit,
            'config_schema' => $schema,
        ];
    }

    /** @param array<string, mixed> $data @param list<string> $keys */
    private function firstString(array $data, array $keys): ?string
    {
        foreach ($keys as $key) {
            $val = $data[$key] ?? null;
            if (is_string($val) && trim($val) !== '') {
                return trim($val);
            }
        }

        return null;
    }
}
