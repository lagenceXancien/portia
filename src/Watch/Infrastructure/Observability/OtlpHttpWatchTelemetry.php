<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Observability;

use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Watch\Domain\Observability\WatchTelemetryInterface;
use Watch\Domain\Observability\WatchTraceOutcome;

final readonly class OtlpHttpWatchTelemetry implements WatchTelemetryInterface
{
    private const ALLOWED = [
        'stage', 'status', 'trigger', 'provider', 'error_code',
        'mode', 'watch_id', 'run_id', 'workflow_id', 'category',
    ];

    public function __construct(private HttpClientInterface $http, private LoggerInterface $logger)
    {
    }

    public function trace(
        string $name,
        int $startedAtUnixNano,
        int $endedAtUnixNano,
        array $attributes = [],
        WatchTraceOutcome $outcome = WatchTraceOutcome::SUCCESS,
    ): void {
        $safe = $this->attributes($attributes);
        $seed = $name . ':' . $startedAtUnixNano . ':' . json_encode($safe);
        $span = [
            'traceId' => substr(hash('sha256', $seed), 0, 32),
            'spanId' => substr(hash('sha256', 'span:' . $seed), 0, 16),
            'name' => 'watch.' . preg_replace('/[^a-z0-9_.-]+/i', '_', $name),
            'kind' => 1,
            'startTimeUnixNano' => (string) $startedAtUnixNano,
            'endTimeUnixNano' => (string) max($startedAtUnixNano, $endedAtUnixNano),
            'attributes' => $this->otlpAttributes($safe),
            'status' => [
                'code' => $outcome === WatchTraceOutcome::FAILURE ? 2 : 1,
            ],
        ];
        $payload = ['resourceSpans' => [[
            'resource' => ['attributes' => $this->resourceAttributes()],
            'scopeSpans' => [['scope' => ['name' => 'avatawork.watch', 'version' => '1'], 'spans' => [$span]]],
        ]]];
        $otel = $this->endpoint('WATCH_OTEL_ENDPOINT', 'v1/traces');
        if ($otel !== null) {
            $this->send($otel, $payload);
        }
        $langfuse = $this->endpoint('WATCH_LANGFUSE_OTEL_ENDPOINT', 'v1/traces');
        $public = trim((string) env('LANGFUSE_PUBLIC_KEY', ''));
        $secret = trim((string) env('LANGFUSE_SECRET_KEY', ''));
        if ($langfuse !== null && $public !== '' && $secret !== '') {
            $this->send($langfuse, $payload, [
                'Authorization' => 'Basic ' . base64_encode($public . ':' . $secret),
                'x-langfuse-ingestion-version' => '4',
            ]);
        }
    }

    public function counter(string $name, int|float $value = 1, array $attributes = []): void
    {
        $endpoint = $this->endpoint('WATCH_OTEL_ENDPOINT', 'v1/metrics');
        if ($endpoint === null) {
            return;
        }
        $now = (string) ((int) floor(microtime(true) * 1_000_000_000));
        $payload = ['resourceMetrics' => [[
            'resource' => ['attributes' => $this->resourceAttributes()],
            'scopeMetrics' => [['scope' => ['name' => 'avatawork.watch', 'version' => '1'], 'metrics' => [[
                'name' => 'watch.' . preg_replace('/[^a-z0-9_.-]+/i', '_', $name),
                'sum' => ['aggregationTemporality' => 1, 'isMonotonic' => true, 'dataPoints' => [[
                    'attributes' => $this->otlpAttributes($this->attributes($attributes)),
                    'startTimeUnixNano' => $now, 'timeUnixNano' => $now, 'asDouble' => (float) $value,
                ]]],
            ]]]],
        ]]];
        $this->send($endpoint, $payload);
    }

    public function configuration(): array
    {
        return [
            'otel' => trim((string) env('WATCH_OTEL_ENDPOINT', '')) !== '',
            'langfuse' => trim((string) env('WATCH_LANGFUSE_OTEL_ENDPOINT', '')) !== ''
                && trim((string) env('LANGFUSE_PUBLIC_KEY', '')) !== ''
                && trim((string) env('LANGFUSE_SECRET_KEY', '')) !== '',
            'content_capture' => false,
        ];
    }
    /** Batch gauges reuse the existing HTTP transport, timeouts and attribute filtering. */
    public function gauges(array $observations, string $scope = 'watch', string $endpointVariable = 'WATCH_OTEL_ENDPOINT'): void
    {
        $endpoint = $this->endpoint($endpointVariable, 'v1/metrics');
        if ($endpoint === null) { return; }
        $scope = preg_replace('/[^a-z0-9_.-]/i', '_', $scope);
        $now = (string) ((int) floor(microtime(true) * 1_000_000_000)); $metrics = [];
        foreach ($observations as $observation) {
            if (!is_numeric($observation['value'] ?? null) || !is_finite((float) $observation['value'])) { continue; }
            $name = $scope . '.' . preg_replace('/[^a-z0-9_.-]/i', '_', $observation['name']);
            $metrics[$name] ??= ['name' => $name, 'gauge' => ['dataPoints' => []]];
            $metrics[$name]['gauge']['dataPoints'][] = ['timeUnixNano' => $now, 'asDouble' => (float) $observation['value'],
                'attributes' => $this->otlpAttributes($this->attributes($observation['attributes'] ?? []))];
        }
        $resource = $this->resourceAttributes(); $resource[0]['value']['stringValue'] = 'avatawork-' . $scope;
        $this->send($endpoint, ['resourceMetrics' => [['resource' => ['attributes' => $resource],
            'scopeMetrics' => [['scope' => ['name' => 'avatawork.' . $scope, 'version' => '1'], 'metrics' => array_values($metrics)]]]]]);
    }

    /** @param array<string,string|int|float|bool|null> $attributes @return array<string,string|int|float|bool> */
    private function attributes(array $attributes): array
    {
        $safe = [];
        foreach ($attributes as $key => $value) {
            if (!in_array($key, self::ALLOWED, true) || $value === null) {
                continue;
            }
            if (str_ends_with($key, '_id')) {
                $value = substr(hash('sha256', (string) $value), 0, 16);
            }
            if (is_string($value)) {
                $value = mb_substr($value, 0, 96);
            }
            $safe[$key] = $value;
        }
        return $safe;
    }

    /** @param array<string,string|int|float|bool> $attributes @return list<array{key:string,value:array<string,mixed>}> */
    private function otlpAttributes(array $attributes): array
    {
        $result = [];
        foreach ($attributes as $key => $value) {
            $field = match (true) {
                is_bool($value) => 'boolValue',
                is_int($value) => 'intValue',
                is_float($value) => 'doubleValue',
                default => 'stringValue',
            };
            $result[] = ['key' => $key, 'value' => [$field => $field === 'intValue' ? (string) $value : $value]];
        }
        return $result;
    }

    /** @return list<array{key:string,value:array{stringValue:string}}> */
    private function resourceAttributes(): array
    {
        $environment = strtolower((string) env('ENVIRONMENT', 'development'));
        $environment = trim((string) preg_replace('/[^a-z0-9_-]+/', '-', $environment), '-_');
        $environment = mb_substr($environment !== '' ? $environment : 'development', 0, 40);
        return [
            ['key' => 'service.name', 'value' => ['stringValue' => 'avatawork-watch']],
            ['key' => 'deployment.environment.name', 'value' => ['stringValue' => $environment]],
            ['key' => 'langfuse.environment', 'value' => ['stringValue' => $environment]],
        ];
    }

    private function endpoint(string $variable, string $path): ?string
    {
        $base = rtrim(trim((string) env($variable, '')), '/');
        if ($base === '') {
            return null;
        }
        return str_ends_with($base, '/' . $path) ? $base : $base . '/' . $path;
    }

    /** @param array<string,mixed> $payload @param array<string,string> $headers */
    private function send(string $endpoint, array $payload, array $headers = []): void
    {
        try {
            $response = $this->http->request('POST', $endpoint, [
                'headers' => ['Content-Type' => 'application/json', ...$headers],
                'json' => $payload,
                'timeout' => 2.0,
                'max_duration' => 3.0,
            ]);
            if ($response->getStatusCode() >= 400) {
                $this->logger->warning('Watch telemetry export was rejected.', ['component' => 'watch_telemetry']);
            }
        } catch (\Throwable) {
            $this->logger->warning('Watch telemetry export failed.', ['component' => 'watch_telemetry']);
        }
    }
}
