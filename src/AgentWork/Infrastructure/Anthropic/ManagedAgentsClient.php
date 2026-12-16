<?php
declare(strict_types=1);
namespace AgentWork\Infrastructure\Anthropic;

use AgentWork\Domain\MissionException;
use Easy\Container\Attributes\Inject;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Fixed origin; side-effecting requests are never automatically retried. */
final class ManagedAgentsClient
{
    public const BETA = 'managed-agents-2026-04-01';
    private string $key;
    private ?\Closure $guard = null;
    public function guard(?\Closure $guard): void { $this->guard = $guard; }

    public function __construct(
        private HttpClientInterface $http,
        ?string $key = null,
        #[Inject('option.anthropic.api_key')]
        ?string $integrationKey = null,
        private ?\Ai\Application\Services\ProviderAlerts $alerts = null,
    )
    {
        $this->key = (string) ($key ?? $integrationKey ?? '');
    }

    public function configured(): bool { return $this->key !== ''; }

    /** Only definite rejection permits a new attempt; timeouts and 5xx stay uncertain. */
    public static function rejected(\Throwable $error): bool
    {
        return $error instanceof MissionException && in_array($error->reason, [
            'anthropic_api_key_missing', 'invalid_provider_path', 'anthropic_http_400',
            'anthropic_http_401', 'anthropic_http_403', 'anthropic_http_404',
            'anthropic_http_413', 'anthropic_http_422', 'anthropic_http_429', 'usage_limit_exceeded',
            // Le bail est vérifié avant l'envoi : rien n'est parti chez Anthropic.
            'mission_lease_lost',
        ], true);
    }

    /** How long an upload of `$bytes` may take: a minute, plus the file at 1 Mbit/s; two minutes at least. */
    public static function uploadSeconds(int $bytes): int
    {
        return max(120, 60 + (int) ceil($bytes / 125000));
    }

    public static function id(string $id): string
    {
        if (!preg_match('/^[A-Za-z0-9_-]{1,200}$/D', $id)) { throw new MissionException('invalid_provider_id', 422); }
        return $id;
    }

    public static function headers(string $path): array
    {
        $beta = str_starts_with($path, '/memory_stores') ? 'agent-memory-2026-07-22'
            : (str_starts_with($path, '/dreams') ? self::BETA . ',dreaming-2026-04-21' : self::BETA);
        return ['anthropic-version' => '2023-06-01', 'anthropic-beta' => $beta, 'Accept' => 'application/json'];
    }

    private function options(string $path): array
    {
        if ($this->guard) { ($this->guard)(); }
        if (!$this->configured()) { throw new MissionException('anthropic_api_key_missing', 503); }
        if (!preg_match('#^/(agents|sessions|environments|files|vaults|skills|memory_stores|dreams|deployments|deployment_runs|models)(/[A-Za-z0-9_.-]+)*$#D', $path) || str_contains($path, '..')) {
            throw new MissionException('invalid_provider_path', 422);
        }
        return ['headers' => ['x-api-key' => $this->key] + self::headers($path),
            'timeout' => 30, 'max_duration' => 60, 'max_redirects' => 0];
    }

    public function request(string $method, string $path, ?array $body = null, array $query = [], int $maxBytes = 10 * 1024 * 1024): array
    {
        $stream = $this->download($method, $path, $body, $query, $maxBytes);
        try {
            $bytes = stream_get_contents($stream);
            return $bytes === '' ? [] : json_decode($bytes, true, 512, JSON_THROW_ON_ERROR);
        } finally { fclose($stream); }
    }

    /** @return resource */
    public function download(string $method, string $path, ?array $body = null, array $query = [], int $maxBytes = 1073741824)
    {
        $options = $this->options($path);
        $options['query'] = $query;
        if ($body !== null) { $options['json'] = $body; }
        $response = $this->http->request($method, 'https://api.anthropic.com/v1' . $path, $options);
        $status = $response->getStatusCode();
        if ($status < 200 || $status >= 300) {
            // An empty account answers 400 « Your credit balance is too low » (28/09): read only to recognise it,
            // and log the sanitized provider error summary server-side for operator diagnostics.
            $rawBody = '';
            try { $rawBody = mb_substr($response->getContent(false), 0, 4096); } catch (\Throwable) {}
            $credit = in_array($status, [400, 402], true) && stripos($rawBody, 'credit balance') !== false;
            $response->cancel();
            if ($rawBody !== '') {
                $decoded = json_decode($rawBody, true);
                $errType = is_array($decoded) ? (string) ($decoded['error']['type'] ?? '') : '';
                $errMsg = is_array($decoded) ? (string) ($decoded['error']['message'] ?? '') : '';
                $reqId = is_array($decoded) ? (string) ($decoded['request_id'] ?? '') : '';
                $summary = trim(($errType !== '' ? $errType . ': ' : '') . $errMsg);
                if ($summary !== '') {
                    error_log(sprintf('[anthropic_managed_agents] HTTP %d %s %s%s (%s)', $status, $method, $path,
                        $reqId !== '' ? ' req=' . $reqId : '', mb_substr(preg_replace('/\s+/', ' ', $summary) ?? $summary, 0, 400)));
                }
            }
            if ($credit) {
                $this->alerts?->exhausted('anthropic', 'Your credit balance is too low to access the Anthropic API.');
                throw new MissionException('usage_limit_exceeded', 402);
            }
            // Do not copy provider messages, which can echo prompts or credentials, into public errors.
            throw new MissionException('anthropic_http_' . $status, 502);
        }
        $stream = fopen('php://temp/maxmemory:2097152', 'w+b');
        $size = 0;
        try {
            foreach ($this->http->stream($response) as $chunk) {
                if ($chunk->isTimeout()) { throw new MissionException('anthropic_timeout', 502); }
                $bytes = $chunk->getContent(); $size += strlen($bytes);
                if ($size > $maxBytes) { throw new MissionException('provider_response_too_large', 502); }
                if (fwrite($stream, $bytes) !== strlen($bytes)) { throw new MissionException('artifact_disk_write_failed'); }
            }
        } catch (\Throwable $error) { $response->cancel(); fclose($stream); throw $error; }
        rewind($stream);
        return $stream;
    }

    public function streamEvents(string $session, callable $receive, int $seconds = 15, ?string $thread = null): void
    {
        $path = '/sessions/' . self::id($session) . ($thread === null ? '/events/stream' : '/threads/' . self::id($thread) . '/stream');
        $options = $this->options($path);
        $options['headers']['Accept'] = 'text/event-stream';
        // Le client HTTP écrit un tableau « event_deltas[0]= », que le fournisseur refuse (400) : le flux ne s'ouvrait jamais (30/09).
        $options['query'] = ['event_deltas[]' => 'agent.message'];
        $options['timeout'] = $seconds; $options['max_duration'] = $seconds + 2;
        $response = $this->http->request('GET', 'https://api.anthropic.com/v1' . $path, $options);
        $decoder = new \AgentWork\Infrastructure\OpenAi\SseDecoder(); $until = microtime(true) + $seconds;
        try {
            if ($response->getStatusCode() !== 200) { throw new MissionException('provider_stream_unavailable'); }
            foreach ($this->http->stream($response, $seconds) as $chunk) {
                if ($chunk->isTimeout() || microtime(true) >= $until) { break; }
                foreach ($decoder->push($chunk->getContent()) as $event) { $receive($event); }
            }
        } catch (\Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface $error) {
            // La durée maximale tombe pendant l'attente d'un morceau : c'est la fin prévue de la fenêtre d'écoute,
            // pas une coupure (elle était comptée comme telle à chaque passage, 30/09).
            if (microtime(true) < $until) { throw $error; }
        } finally { $response->cancel(); }
    }

    public function pages(string $path, array $query = [], ?int $maxBytes = null): iterable
    {
        // Event history carries the images the Agent looked at, in base64 (≈ 2.5 MB a frame, 27/09).
        // ponytail: a page is decoded whole, 64 MB ≈ 200 MB of PHP arrays; ask for smaller pages if that ceiling is hit.
        $maxBytes ??= str_ends_with($path, '/events') ? 64 * 1024 * 1024 : 10 * 1024 * 1024;
        $seen = [];
        do {
            $page = $this->request('GET', $path, query: $query, maxBytes: $maxBytes);
            foreach ($page['data'] ?? [] as $item) { yield $item; }
            $cursor = $page['next_page'] ?? (($page['has_more'] ?? false) ? ($page['last_id'] ?? null) : null);
            if ($cursor !== null) {
                if (!is_string($cursor) || isset($seen[$cursor])) { throw new MissionException('provider_pagination_stalled'); }
                $seen[$cursor] = true;
                $query[isset($page['next_page']) ? 'page' : 'after_id'] = $cursor;
            }
        } while ($cursor !== null);
    }

    /** A new skill, or a new version of `$skillId`; the display name comes from SKILL.md. */
    public function uploadSkill(string $zip, ?string $skillId = null): array
    {
        $path = $skillId === null ? '/skills' : '/skills/' . self::id($skillId) . '/versions';
        $options = $this->options($path);
        $form = new \Symfony\Component\Mime\Part\Multipart\FormDataPart([['files[]' => new \Symfony\Component\Mime\Part\DataPart($zip, 'skill.zip', 'application/zip')]]);
        $options['headers'] = array_merge($options['headers'], $form->getPreparedHeaders()->toArray());
        $options['body'] = $form->bodyToIterable();
        $response = $this->http->request('POST', 'https://api.anthropic.com/v1' . $path, $options);
        if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) { $status = $response->getStatusCode(); $response->cancel(); throw new MissionException('anthropic_http_' . $status, 502); }
        return json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @param resource $stream */
    public function upload($stream, string $name): array
    {
        $options = $this->options('/files');
        $form = new \Symfony\Component\Mime\Part\Multipart\FormDataPart([
            'file' => new \Symfony\Component\Mime\Part\DataPart($stream, $name),
        ]);
        $options['headers'] = array_merge($options['headers'], $form->getPreparedHeaders()->toArray());
        $options['body'] = $form->bodyToIterable();
        // Nothing comes back until the file is all sent, and Symfony's idle timeout only counts bytes
        // received: every upload longer than 30 s failed, whatever its pace (01/10: a 25 MB video, 4 out
        // of 4, on a 5 to 7 Mbit/s line). It gets the time the file needs at 1 Mbit/s, and keeps the
        // run's lease and heartbeat alive meanwhile (a pass is dropped after 60 s without one).
        $options['timeout'] = $options['max_duration'] = self::uploadSeconds((int) (fstat($stream)['size'] ?? 0));
        $beat = 0.0;
        $options['on_progress'] = function () use (&$beat): void {
            if ($this->guard && microtime(true) - $beat >= 10) { $beat = microtime(true); ($this->guard)(); }
        };
        $response = $this->http->request('POST', 'https://api.anthropic.com/v1/files', $options);
        $status = $response->getStatusCode();
        if ($status < 200 || $status >= 300) { $response->cancel(); throw new MissionException('anthropic_http_' . $status, 502); }
        return json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }
}
