<?php

declare(strict_types=1);

namespace Presentation\Services;

use Easy\Container\Attributes\Inject;
use Laminas\Diactoros\Uri;
use Presentation\Jwt\UserJwt;
use Presentation\Security\CanonicalPublicUrl;
use Psr\Http\Message\UriInterface;
use Presentation\ServerRequestHandler;
use Psr\Container\ContainerInterface;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Portia's own API as one door (15/11, « la porte Portia »): what it can do, found in its inventory
 * (docs/openapi.json, synced from the routes), and one call replayed through the whole application as a
 * person, as if they had clicked: the route's own access checks, credits and errors answer. Used by the
 * Studios MCP server (with the caller's key) and by the Agents' gateway (with a short session of the
 * person who launched the work, made here and never handed out).
 */
final class PortiaApi
{
    /** Never, whatever the rights: sign-in, keys and account, billing, the MCP doors themselves, a removed module. */
    private const CLOSED = ['/auth', '/account', '/billing', '/mcp', '/agent-work', '/__removed_progression',
        // Memories are told to the Agent they belong to, and kept by its own action (25/12).
        '/library/memories'];

    /** How many addresses are given when none holds every word. */
    private const NEAREST = 20;

    public function __construct(
        // The whole application, asked for only when a call runs: it routes back to the callers too.
        private ContainerInterface $container,
        #[Inject('config.dirs.root')]
        private string $rootDir = '',
    ) {}

    /**
     * The addresses that hold every word asked for, or the nearest ones when none does. In the path and the name
     * first, then in what a change expects: a note is an item whose `type` says « in:note,artifact ».
     *
     * @param list<string> $methods
     * @return list<array{path:string,method:string,what:string}>
     */
    public function find(string $query, array $methods = ['get'], int $limit = 40): array
    {
        $words = preg_split('/[^a-z0-9]+/', strtolower($query), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        // « a », « to » are in every address; « notes » and « note » are one word.
        $words = array_filter($words, static fn (string $word): bool => strlen($word) > 2) ?: $words;
        $words = array_unique(array_map(static fn (string $word): string => rtrim($word, 's'), $words));
        $held = static fn (string $text): int => count(array_filter(
            $words,
            static fn (string $word): bool => str_contains($text, $word),
        ));
        $found = $ranks = [];
        foreach (json_decode((string) @file_get_contents($this->rootDir . '/docs/openapi.json'), true)['paths'] ?? [] as $path => $operations) {
            if (self::closed('/api' . $path)) {
                continue;
            }
            foreach ($methods as $method) {
                $summary = $operations[$method]['summary'] ?? null;
                // The same change under two methods is one: POST stands there for pages that know no other.
                $twins = [$operations['patch']['summary'] ?? null, $operations['put']['summary'] ?? null];
                if ($summary === null || ($method === 'post' && in_array($summary, $twins, true))) {
                    continue;
                }
                $fields = $method === 'get' ? [] : self::fields($operations[$method]);
                $text = strtolower($path . ' ' . $summary);
                // The shortest address is the thing itself, the longer ones what hangs from it.
                $ranks[] = [$held($text . strtolower((string) json_encode($fields))), $held($text), -strlen($path)];
                $found[] = ['path' => '/api' . $path, 'method' => strtoupper($method), 'what' => $summary]
                    + ($fields === [] ? [] : ['fields' => $fields]);
            }
        }
        arsort($ranks);
        $most = reset($ranks)[0] ?? 0;
        if ($words !== [] && $most === 0) {
            return [];
        }
        $best = array_filter($ranks, static fn (array $rank): bool => $rank[0] === $most);
        $limit = $most < count($words) ? min($limit, self::NEAREST) : $limit;

        return array_map(static fn (int $index): array => $found[$index], array_slice(array_keys($best), 0, $limit));
    }

    /**
     * What a change expects, by field (lot 3, 15/11): the rules its handler validates (synced from the source
     * by bin/sync-openapi-routes.php), or the body schema written by hand in the inventory.
     *
     * @return array<string,string>
     */
    private static function fields(array $operation): array
    {
        if (is_array($operation['x-avatawork-fields'] ?? null)) {
            return $operation['x-avatawork-fields'];
        }
        $schema = $operation['requestBody']['content']['application/json']['schema'] ?? null;
        $fields = [];
        foreach (is_array($schema['properties'] ?? null) ? $schema['properties'] : [] as $name => $property) {
            $fields[$name] = implode('|', array_filter([
                in_array($name, $schema['required'] ?? [], true) ? 'required' : null,
                is_string($property['type'] ?? null) ? $property['type'] : null,
                is_array($property['enum'] ?? null) ? 'in:' . implode(',', $property['enum']) : null,
                is_string($property['description'] ?? null) ? $property['description'] : null,
            ]));
        }
        return $fields;
    }

    /** Whether an address may be asked through this door at all. */
    public static function allowed(string $path): bool
    {
        return preg_match('#^/api/[A-Za-z0-9/_.-]+$#D', $path) === 1 && !str_contains($path, '..') && !self::closed($path);
    }

    private static function stream(string $content): \Laminas\Diactoros\Stream
    {
        $stream = new \Laminas\Diactoros\Stream('php://temp', 'wb+');
        $stream->write($content);
        $stream->rewind();
        return $stream;
    }

    /** Where Portia answers from, for the links its answers carry. */
    private function base(): UriInterface
    {
        return new Uri($this->container->get(CanonicalPublicUrl::class)->forPath('/'));
    }

    private static function closed(string $path): bool
    {
        foreach (self::CLOSED as $prefix) {
            if ($path === '/api' . $prefix || str_starts_with($path, '/api' . $prefix . '/')) {
                return true;
            }
        }

        return false;
    }

    /** Who asks, for a person inside Portia: a two-minute session made for this call only. */
    /** Set on a call an Agent makes through the Portia gate: what it writes is not a person's doing. */
    public const AGENT = 'PORTIA_AGENT_MISSION';

    public static function as(UserEntity $user, WorkspaceEntity $workspace): array
    {
        return ['Authorization' => 'Bearer ' . (new UserJwt($user, 120))->getJwtString(), 'X-Workspace-Id' => (string) $workspace->getId()];
    }

    /**
     * One GET, run through the whole application. Null when nothing readable answers (a page, a
     * redirect, an error page, a refusal): the status says which.
     *
     * @param array<string,string> $identity headers that say who asks (X-Api-Key, or as())
     * @return array{status:int,body:?string}
     */
    public function get(string $path, array $query, array $identity, array $serverParams = [], ?UriInterface $base = null): array
    {
        return $this->call('GET', $path, $query, $identity, null, $serverParams, $base);
    }

    /** What the inventory calls this operation (« Create Work Folder Item »), for the person who approves it. */
    public function describe(string $method, string $path): ?string
    {
        foreach (json_decode((string) @file_get_contents($this->rootDir . '/docs/openapi.json'), true)['paths'] ?? [] as $template => $operations) {
            $pattern = '#^/api' . preg_replace('/\\\{[^}]+\\\}/', '[^/]+', preg_quote($template, '#')) . '$#D';
            if (preg_match($pattern, $path) === 1 && isset($operations[strtolower($method)]['summary'])) {
                return $operations[strtolower($method)]['summary'];
            }
        }
        return null;
    }

    /**
     * One call through the whole application. A GET answers only with data (null otherwise); a change
     * answers with whatever the route said, success or refusal, so the caller can read which fields were wrong.
     *
     * @param array<string,string> $identity headers that say who asks (X-Api-Key, or as())
     * @return array{status:int,body:?string}
     */
    public function call(string $method, string $path, array $query, array $identity, ?array $body = null, array $serverParams = [], ?UriInterface $base = null): array
    {
        if (!self::allowed($path)) {
            return ['status' => 404, 'body' => null];
        }
        $query = array_filter($query, 'is_scalar');
        $change = $method !== 'GET';
        try {
            // A request of its own, carrying only who asks: what the middlewares left on the caller's request
            // (its language, its route, its body) belongs to it, and misled the next route.
            $response = $this->container->get(ServerRequestHandler::class)->handle(new \Laminas\Diactoros\ServerRequest(
                serverParams: $serverParams,
                uri: ($base ?? $this->base())->withPath($path)->withQuery(http_build_query($query)),
                method: $method,
                body: $change ? self::stream(json_encode((object) ($body ?? []), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) : 'php://input',
                headers: array_filter($identity + ['Accept' => 'application/json'] + ($change ? ['Content-Type' => 'application/json'] : [])),
                queryParams: $query,
            ));
        } catch (Throwable) {
            return ['status' => 500, 'body' => null];
        }

        $body = (string) $response->getBody();
        if ($change) {
            return ['status' => $response->getStatusCode(), 'body' => str_contains($response->getHeaderLine('Content-Type'), 'json') ? $body : null];
        }
        // A page, a redirect or nothing at all is not data to read.
        if ($body === '' || $response->getStatusCode() >= 300 || !str_contains($response->getHeaderLine('Content-Type'), 'json')) {
            return ['status' => $response->getStatusCode() < 300 ? 415 : $response->getStatusCode(), 'body' => null];
        }

        return ['status' => $response->getStatusCode(), 'body' => $body];
    }
}
