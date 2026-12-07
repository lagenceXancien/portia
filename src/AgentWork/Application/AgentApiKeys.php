<?php

declare(strict_types=1);

namespace AgentWork\Application;

use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use SensitiveParameter;
use Shared\Infrastructure\Crypto\EncrypterInterface;
use Shared\Infrastructure\Http\GuardedClientInterface;

/**
 * The API keys of a workspace (verrou 3, 07/12): any API becomes reachable by its Agents without an MCP server.
 * The key never reaches the Agent: Portia makes the call itself, adds the key, and only towards the address the
 * owner saved — never an internal one. Reading is free; a change waits for a person's approval (two tools).
 */
final class AgentApiKeys
{
    public const KIND = 'agent_api_key';
    public const READ = 'read_api';
    public const WRITE = 'write_api_with_approval';
    public const LABELS = [self::READ => 'Lire une API', self::WRITE => 'Écrire dans une API'];
    private const MAX_KEYS = 20;
    private const MAX_RESPONSE = 60000;

    public function __construct(
        private MissionStore $store,
        private EncrypterInterface $encrypter,
        private ?GuardedClientInterface $http = null,
        private ?RequestFactoryInterface $requests = null,
        private ?StreamFactoryInterface $streams = null,
    ) {
    }

    /** @return list<array{id:string,name:string,base_url:string,header:string,read_only:bool,hint:string}> what anyone may see of them */
    public function list(string $workspace): array
    {
        $keys = [];
        foreach ($this->store->list(self::KIND, $workspace, null, self::MAX_KEYS) as $row) {
            $p = $row['payload'];
            $keys[] = ['id' => $row['id'], 'name' => $p['name'], 'base_url' => $p['base_url'], 'header' => $p['header'],
                'read_only' => (bool) $p['read_only'], 'hint' => $p['hint']];
        }
        usort($keys, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        return $keys;
    }

    public function add(string $workspace, string $owner, array $input, #[SensitiveParameter] string $secret): array
    {
        $name = trim((string) ($input['name'] ?? ''));
        $base = rtrim(trim((string) ($input['base_url'] ?? '')), '/');
        $header = trim((string) ($input['header'] ?? '')) ?: 'Authorization';
        $prefix = (string) ($input['prefix'] ?? '');
        $secret = trim($secret);
        $parts = parse_url($base);
        $refused = match (true) {
            preg_match('/^[\p{L}\p{N} ._-]{2,40}$/u', $name) !== 1 => __('Give the key a short name (letters, digits, spaces).'),
            !is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') === ''
                || isset($parts['user']) || isset($parts['query']) || isset($parts['fragment']) => __('The address must start with https:// and hold no query.'),
            preg_match('/^[A-Za-z0-9-]{1,60}$/', $header) !== 1 => __('The header name holds letters, digits and dashes only.'),
            mb_strlen($prefix) > 20 || preg_match('/[\r\n]/', $prefix . $secret) === 1 => __('The key or its prefix is not valid.'),
            $secret === '' || strlen($secret) > 4000 => __('Paste the key.'),
            count($this->list($workspace)) >= self::MAX_KEYS => __('A workspace holds :count keys at most.', [':count' => self::MAX_KEYS]),
            $this->named($workspace, $name) !== null => __('A key already has this name.'),
            default => null,
        };
        if ($refused !== null) {
            throw new \InvalidArgumentException($refused);
        }

        $row = $this->store->create(self::KIND, $workspace, $owner, self::KIND . ':' . bin2hex(random_bytes(8)), [
            'name' => $name, 'base_url' => $base, 'header' => $header, 'read_only' => !empty($input['read_only']),
            'hint' => '…' . substr($secret, -4),
            'secret' => $this->encrypter->encrypt($prefix . $secret, self::context($workspace, $name)),
        ], null, 'active');

        return array_values(array_filter($this->list($workspace), static fn (array $one): bool => $one['id'] === $row['id']))[0];
    }

    public function remove(string $workspace, string $id): void
    {
        $row = $this->store->get($id, $workspace);
        if ($row['kind'] !== self::KIND) {
            throw new MissionException('api_key_not_found', 404);
        }
        $this->store->delete($id);
    }

    /** The tools an Agent gets: none without a key; no writing when every key is read-only. */
    public function tools(string $workspace): array
    {
        $keys = $this->list($workspace);
        if ($keys === []) {
            return [];
        }
        $writable = array_values(array_filter($keys, static fn (array $one): bool => !$one['read_only']));

        return $writable === [] ? [self::READ] : [self::READ, self::WRITE];
    }

    public function definition(string $workspace, string $name): array
    {
        $keys = $this->list($workspace);
        if ($name === self::WRITE) {
            $keys = array_values(array_filter($keys, static fn (array $one): bool => !$one['read_only']));
        }
        if ($keys === []) {
            throw new MissionException('tool_not_allowed', 403);
        }
        $write = $name === self::WRITE;
        $lines = implode("\n", array_map(static fn (array $one): string => '- ' . $one['name'] . ' : ' . $one['base_url'], $keys));

        return [
            'handler' => 'api_key', 'read_only' => !$write, 'credits' => 0, 'label' => self::LABELS[$name],
            'description' => ($write
                ? 'Envoie une modification (POST, PUT, PATCH ou DELETE) à une API de l\'espace. La personne l\'autorise d\'abord.'
                : 'Lit une API de l\'espace (GET). ')
                . ' Portia ajoute la clé elle-même : ne la demande jamais et ne la cherche pas. Chemin relatif à l\'adresse de l\'API. '
                . "APIs disponibles :\n" . $lines,
            'parameters' => ['type' => 'object', 'properties' => [
                'api' => ['type' => 'string', 'enum' => array_column($keys, 'name')],
                'path' => ['type' => 'string', 'maxLength' => 2000, 'description' => 'Ex. /v3/contacts?limit=10'],
            ] + ($write ? [
                'method' => ['type' => 'string', 'enum' => ['POST', 'PUT', 'PATCH', 'DELETE']],
                'body' => ['type' => 'object', 'description' => 'Corps JSON de la requête.'],
                'what' => ['type' => 'string', 'maxLength' => 200, 'description' => 'Ce que fait cet appel, en mots simples, pour la personne qui l\'autorise.'],
            ] : []), 'required' => $write ? ['api', 'path', 'method', 'what'] : ['api', 'path'], 'additionalProperties' => false],
        ] + ($write ? ['asks' => true] : []);
    }

    /** @return array{output:string,credits:float} the answer of the API, cut, never the key */
    public function call(string $workspace, string $name, array $arguments): array
    {
        if ($this->http === null || $this->requests === null || $this->streams === null) {
            throw new MissionException('tool_handler_not_available', 422);
        }
        $row = $this->named($workspace, (string) ($arguments['api'] ?? ''));
        $write = $name === self::WRITE;
        if ($row === null || ($write && $row['payload']['read_only'])) {
            throw new MissionException('api_key_not_found', 422, 'Cette API n\'existe pas dans l\'espace, ou elle est en lecture seule.');
        }
        $url = self::url($row['payload']['base_url'], (string) ($arguments['path'] ?? ''));
        $method = $write ? (string) $arguments['method'] : 'GET';
        $secret = $this->encrypter->decrypt($row['payload']['secret'], self::context($workspace, $row['payload']['name']));
        $request = $this->requests->createRequest($method, $url)
            ->withHeader($row['payload']['header'], $secret)
            ->withHeader('Accept', 'application/json, text/plain;q=0.9, */*;q=0.5');
        if ($write && isset($arguments['body'])) {
            $request = $request->withHeader('Content-Type', 'application/json')
                ->withBody($this->streams->createStream(json_encode($arguments['body'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)));
        }
        try {
            $response = $this->http->withHttpsOnly()->withMaxBytes(2000000)->withMaxDuration(30)->sendRequest($request);
        } catch (ClientExceptionInterface $error) {
            throw new MissionException('api_call_failed', 422, 'L\'appel n\'a pas abouti : ' . str_replace($secret, '***', $error->getMessage()));
        }
        $body = str_replace($secret, '***', (string) $response->getBody());

        return ['output' => json_encode([
            'status' => $response->getStatusCode(),
            'body' => mb_strcut($body, 0, self::MAX_RESPONSE),
            'cut' => strlen($body) > self::MAX_RESPONSE,
        ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), 'credits' => 0.0];
    }

    /** The address called: always under the one saved, whatever the path says. */
    public static function url(string $base, string $path): string
    {
        $path = '/' . ltrim(trim($path), '/');
        if (preg_match('#(^|/)\.\.?(/|$|\?)|[\x00-\x20\\\\@\#]|^//#', $path) === 1 || str_contains($path, '://')) {
            throw new MissionException('api_path_invalid', 422, 'Donne un chemin relatif simple, sans « .. », « @ » ni adresse complète.');
        }

        return rtrim($base, '/') . $path;
    }

    private function named(string $workspace, string $name): ?array
    {
        foreach ($this->store->list(self::KIND, $workspace, null, self::MAX_KEYS) as $row) {
            if (mb_strtolower($row['payload']['name']) === mb_strtolower(trim($name))) {
                return $row;
            }
        }

        return null;
    }

    /** A key copied onto another workspace or another name does not decrypt. */
    private static function context(string $workspace, string $name): string
    {
        return self::KIND . ':' . $workspace . ':' . mb_strtolower($name);
    }
}
