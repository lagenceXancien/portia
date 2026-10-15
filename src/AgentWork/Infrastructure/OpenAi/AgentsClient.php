<?php

declare(strict_types=1);

namespace AgentWork\Infrastructure\OpenAi;

use AgentWork\Domain\MissionException;
use Easy\Container\Attributes\Inject;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Fixed origin, application-owned credential, no implicit retries of side effects. */
final class AgentsClient
{
    private string $key;
    public function __construct(
        private HttpClientInterface $http,
        ?string $key = null,
        #[Inject('option.openai.api_secret_key')]
        ?string $integrationKey = null,
        private ?\Ai\Application\Services\ProviderAlerts $alerts = null,
    )
    {
        $this->key = (string) ($key ?? $integrationKey ?? '');
    }
    public function configured(): bool { return $this->key !== ''; }
    public function request(string $method, string $path, ?array $body = null, array $query = [], array $headers = []): array
    {
        $content = $this->content($method, $path, $body, $query, 10485760, $headers);
        return $content === '' ? [] : json_decode($content, true, 512, JSON_THROW_ON_ERROR);
    }
    public function content(string $method, string $path, ?array $body = null, array $query = [], int $maxBytes = 10485760, array $headers = []): string
    {
        $stream = $this->download($method, $path, $body, $query, $maxBytes, $headers);
        try { return stream_get_contents($stream); } finally { fclose($stream); }
    }
    /** @return resource Caller owns the temporary stream; memory spills to disk after 2 MiB. */
    public function download(string $method, string $path, ?array $body = null, array $query = [], int $maxBytes = 10485760, array $headers = [])
    {
        if ($this->key === '') { throw new MissionException('agents_api_key_missing', 503); }
        if (!preg_match('#^/(agents|vaults|files|models)(/[A-Za-z0-9_.-]+)*$#D', $path) || str_contains($path, '..')) { throw new MissionException('invalid_provider_path', 422); }
        $options = ['headers' => $headers + ['Authorization' => 'Bearer ' . $this->key, 'OpenAI-Beta' => 'agents=v1', 'Accept' => 'application/json'],
            'query' => $query, 'timeout' => 30, 'max_duration' => 60, 'max_redirects' => 0];
        if ($body !== null) { $options['json'] = $body; }
        $response = $this->http->request($method, 'https://api.openai.com/v1' . $path, $options);
        $status = $response->getStatusCode();
        if ($status < 200 || $status >= 300) { throw $this->failure($status, $response); }
        $stream = fopen('php://temp/maxmemory:2097152', 'w+b');
        $size = 0;
        try { foreach ($this->http->stream($response) as $chunk) {
            if ($chunk->isTimeout()) { $response->cancel(); throw new MissionException('agents_timeout', 502); }
            $bytes = $chunk->getContent(); $size += strlen($bytes);
            if ($size > $maxBytes) { $response->cancel(); throw new MissionException('provider_response_too_large', 502); }
            if (fwrite($stream, $bytes) !== strlen($bytes)) { throw new MissionException('artifact_disk_write_failed'); }
        } } catch (\Throwable $error) { fclose($stream); throw $error; }
        rewind($stream); return $stream;
    }
    /**
     * Ce que le fournisseur répond en refusant. Sans ce message, une erreur 400
     * ne se diagnostique pas. Borné, et jamais la clé : elle ne revient pas.
     */
    /** Un compte sans crédit se dit comme tel ; le reste garde son code HTTP. */
    private function failure(int $status, \Symfony\Contracts\HttpClient\ResponseInterface $response): MissionException
    {
        $reason = self::refusal($response);
        try { $error = json_decode($response->getContent(false), true)['error'] ?? []; } catch (\Throwable) { $error = []; }
        $quota = $status === 429 && in_array('insufficient_quota', [$error['type'] ?? null, $error['code'] ?? null], true);

        if ($quota) { $this->alerts?->exhausted('openai', (string) ($error['message'] ?? 'insufficient_quota')); }

        return new MissionException($quota ? 'usage_limit_exceeded' : 'agents_http_' . $status, 502, $reason);
    }

    private static function refusal(\Symfony\Contracts\HttpClient\ResponseInterface $response): ?string
    {
        try {
            $body = $response->getContent(false);
            $message = json_decode($body, true)['error']['message'] ?? $body;
            return is_string($message) && trim($message) !== '' ? mb_substr(trim($message), 0, 500) : null;
        } catch (\Throwable) {
            $response->cancel();
            return null;
        }
    }
    public function createSession(array $configuration, string $mission, string $workspace): array
    {
        $configuration['metadata'] = ['avatawork_mission' => $mission, 'avatawork_workspace' => $workspace] + ($configuration['metadata'] ?? []);
        return $this->request('POST', '/agents/sessions', $configuration + ['stream' => false]);
    }
    public function session(string $id): array { return $this->request('GET', '/agents/sessions/' . $this->id($id)); }
    /** @param resource $stream */
    public function upload($stream, string $name): array
    {
        if ($this->key === '') { throw new MissionException('agents_api_key_missing', 503); }
        $form = new \Symfony\Component\Mime\Part\Multipart\FormDataPart(['purpose' => 'user_data', 'file' => new \Symfony\Component\Mime\Part\DataPart($stream, $name)]);
        // The idle timeout only counts bytes received: an upload gets all the time it needs (see the Claude client).
        $seconds = \AgentWork\Infrastructure\Anthropic\ManagedAgentsClient::uploadSeconds((int) (fstat($stream)['size'] ?? 0));
        $response = $this->http->request('POST', 'https://api.openai.com/v1/files', ['headers' => $form->getPreparedHeaders()->toArray() + [],
            'auth_bearer' => $this->key, 'body' => $form->bodyToIterable(), 'max_redirects' => 0, 'timeout' => $seconds, 'max_duration' => $seconds]);
        $status = $response->getStatusCode();
        if ($status < 200 || $status >= 300) { throw $this->failure($status, $response); }
        return json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }
    public function streamEvents(string $session, callable $receive, int $seconds = 15): void
    {
        if ($this->key === '') { throw new MissionException('agents_api_key_missing', 503); }
        $response = $this->http->request('GET', 'https://api.openai.com/v1/agents/sessions/' . $this->id($session) . '/events',
            ['auth_bearer' => $this->key, 'headers' => ['OpenAI-Beta' => 'agents=v1', 'Accept' => 'text/event-stream'], 'query' => ['stream' => 'true'], 'max_redirects' => 0, 'timeout' => $seconds, 'max_duration' => $seconds + 2]);
        $decoder = new SseDecoder(); $until = microtime(true) + $seconds;
        try {
            if ($response->getStatusCode() !== 200) { throw new MissionException('provider_stream_unavailable'); }
            try {
                foreach ($this->http->stream($response, $seconds) as $chunk) {
                    if ($chunk->isTimeout() || microtime(true) >= $until) { break; }
                    foreach ($decoder->push($chunk->getContent()) as $event) { $receive($event); }
                }
            } catch (\Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface) {
                // Un flux calme arrive au bout de son délai : c'est la fin de cette
                // lecture, pas une panne. Le passage suivant reprend au curseur.
            }
        } finally { $response->cancel(); }
    }
    public function events(string $id, array $events, string $key): void
    {
        // La clé d'idempotence voyage en en-tête : dans le corps, le fournisseur
        // refuse toute la requête (« Unknown parameter: 'idempotency_key' »).
        $this->request('POST', '/agents/sessions/' . $this->id($id) . '/events', ['events' => $events], [], ['Idempotency-Key' => $key]);
    }
    public function pages(string $path, array $query = []): iterable
    {
        $seen = [];
        do {
            $page = $this->request('GET', $path, null, $query + ['limit' => 100]);
            foreach ($page['data'] ?? [] as $entry) { yield $entry; }
            if (!($page['has_more'] ?? false)) { break; }
            $after = $page['last_id'] ?? null;
            if (!$after || isset($seen[$after])) { throw new MissionException('invalid_provider_pagination', 502); }
            $seen[$after] = true;
            $query['after'] = $after;
        } while (true);
    }
    public function id(string $id): string
    {
        if (!preg_match('/^[A-Za-z0-9_-]{1,256}$/D', $id)) { throw new MissionException('invalid_provider_id', 422); }
        return $id;
    }
}
