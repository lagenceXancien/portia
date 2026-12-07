<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Kie;

use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\VideoEntity;
use Easy\Container\Attributes\Inject;
use Psr\Log\LoggerInterface;
use stdClass;
use Throwable;

/**
 * kie.ai first, fal behind it (06/12, decision of Yves).
 *
 * The fal request is built as before, then translated for kie.ai by the
 * model card's `config.kie`. Anything kie.ai cannot take, refuses or fails
 * goes to fal with the very same request, without the user seeing it.
 *
 * `config.kie`:
 * - routes  : fal endpoint => {model, …}; an endpoint not listed stays on fal.
 * - fields  : fal field => kie field, copied as is.
 * - lists   : kie field => [fal fields], gathered into one list of URLs.
 * - ints    : kie fields to send as integers ("8s" → 8).
 * - values  : kie field => {value => kie value}.
 * - only_if : fal field => [values kie.ai renders the same]; any other stays on fal.
 * - without : fal fields kie.ai cannot take; their presence stays on fal.
 * - fixed   : kie fields always sent.
 * A route repeats any of these keys to add to them for its endpoint.
 */
class KieRelay
{
    /** Meta of a request held by kie.ai: its task, and the fal request kept for the fallback. */
    public const TASK = 'falai_kie_task';
    public const FALLBACK = 'falai_kie_fallback';

    public function __construct(
        private Client $client,
        #[Inject('option.site.domain')]
        private ?string $domain = null,
        #[Inject('option.site.is_secure')]
        private ?string $isSecure = null,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /** True when kie.ai took the request; false leaves it to fal. */
    public function submit(array $card, string $endpoint, array $body, AbstractLibraryItemEntity $entity): bool
    {
        if (!$this->client->isConfigured()) {
            return false;
        }

        $route = self::route($card, $endpoint, $body);
        if ($route === null) {
            return false;
        }

        try {
            $taskId = $this->client->createTask($route['model'], $route['input'], $this->callbackUrl($entity));
        } catch (Throwable $th) {
            $this->logger?->warning('kie.ai refused a request, fal takes it', [
                'model' => $route['model'],
                'error' => mb_substr($th->getMessage(), 0, 200),
            ]);
            return false;
        }

        $entity->addMeta(self::TASK, $taskId);
        $entity->addMeta(self::FALLBACK, ['endpoint' => $endpoint, 'body' => $body]);

        return true;
    }

    /**
     * The task's outcome, shaped like fal's so its processors store it.
     * Null while kie.ai is still working.
     *
     * @throws KieException when the task failed: fal must take it over.
     */
    public function poll(AbstractLibraryItemEntity $item): ?stdClass
    {
        $taskId = (string) $item->getMeta(self::TASK);
        try {
            $task = $this->client->recordInfo($taskId);
        } catch (KieException $e) {
            // 422: unknown task. Anything else may pass: try again later.
            if ($e->getCode() === 422) {
                throw $e;
            }
            return null;
        }

        $state = strtolower((string) ($task->state ?? ''));
        if ($state === 'fail') {
            throw new KieException(sprintf('kie.ai task failed (%s).', (string) ($task->failCode ?? '')));
        }
        if ($state !== 'success') {
            return null;
        }

        $urls = self::resultUrls($task);
        if ($urls === []) {
            throw new KieException('kie.ai finished without output.');
        }

        $payload = $item instanceof VideoEntity
            ? (object) ['video' => (object) ['url' => $urls[0]]]
            : (object) ['images' => array_map(fn (string $url) => (object) ['url' => $url], $urls)];

        return (object) ['request_id' => $taskId, 'status' => 'OK', 'payload' => $payload];
    }

    /**
     * The kie.ai model and input for a fal request, or null when it stays on fal.
     *
     * @return array{model:string,input:array<string,mixed>}|null
     */
    public static function route(array $card, string $endpoint, array $body): ?array
    {
        $base = $card['config']['kie'] ?? null;
        $endpoint = '/' . ltrim($endpoint, '/');
        $route = is_array($base) ? ($base['routes'][$endpoint] ?? null) : null;
        if (!is_array($route) || !is_string($route['model'] ?? null)) {
            return null;
        }
        unset($base['routes']);
        $cfg = $base;
        foreach ($route as $key => $value) {
            $cfg[$key] = match (true) {
                in_array($key, ['fields', 'lists', 'values', 'only_if', 'fixed'], true) => array_replace($cfg[$key] ?? [], $value),
                in_array($key, ['ints', 'without'], true) => array_merge($cfg[$key] ?? [], $value),
                default => $value,
            };
        }
        $fixed = $cfg['fixed'] ?? [];

        foreach ($cfg['only_if'] ?? [] as $field => $allowed) {
            if (array_key_exists($field, $body) && !in_array($body[$field], (array) $allowed, false)) {
                return null;
            }
        }
        foreach ($cfg['without'] ?? [] as $field) {
            if (!empty($body[$field])) {
                return null;
            }
        }

        $input = [];
        foreach ($cfg['fields'] ?? [] as $from => $to) {
            if (array_key_exists($from, $body) && $body[$from] !== null && $body[$from] !== '') {
                $input[$to] = $body[$from];
            }
        }
        foreach ($cfg['lists'] ?? [] as $to => $froms) {
            $urls = [];
            foreach ((array) $froms as $from) {
                foreach ((array) ($body[$from] ?? []) as $url) {
                    if (is_string($url) && $url !== '') {
                        $urls[] = $url;
                    }
                }
            }
            if ($urls !== []) {
                $input[$to] = array_values(array_unique($urls));
            }
        }
        foreach ($cfg['ints'] ?? [] as $field) {
            if (isset($input[$field]) && preg_match('/^(\d+)s?$/', (string) $input[$field], $m)) {
                $input[$field] = (int) $m[1];
            }
        }
        foreach ($cfg['values'] ?? [] as $field => $map) {
            if (isset($input[$field]) && is_scalar($input[$field]) && array_key_exists((string) $input[$field], $map)) {
                $input[$field] = $map[(string) $input[$field]];
            }
        }

        return ['model' => $route['model'], 'input' => array_replace($input, $fixed)];
    }

    /** @return list<string> */
    private static function resultUrls(object $task): array
    {
        $result = $task->resultJson ?? null;
        if (is_string($result)) {
            $result = json_decode($result);
        }
        $result = is_object($result) ? $result : ($task->response ?? null);
        if (!is_object($result)) {
            return [];
        }

        // Veo in 1080p or 4K puts the upscaled take under data.result_urls.
        $urls = $result->data->result_urls ?? $result->resultUrls ?? $result->result_urls ?? $result->data->resultUrls ?? [];

        return array_values(array_filter((array) $urls, fn ($url) => is_string($url) && str_starts_with($url, 'https://')));
    }

    /** Where kie.ai rings when the task ends; only a nudge to read the task again. */
    private function callbackUrl(AbstractLibraryItemEntity $entity): ?string
    {
        $domain = strtolower(rtrim(trim((string) $this->domain), '.'));
        if (
            !filter_var($this->isSecure, FILTER_VALIDATE_BOOLEAN)
            || $domain === ''
            || $domain === 'localhost'
            || filter_var($domain, FILTER_VALIDATE_IP)
            || filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
        ) {
            return null;
        }

        return sprintf('https://%s/webhooks/kie/%s', $domain, $entity->getId()->getValue());
    }
}
