<?php

declare(strict_types=1);

namespace AgentWork\Infrastructure;

use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The Agents' health gauges sent to an OpenTelemetry collector (OTLP over HTTP). Taken out of the old Veille's
 * telemetry (16/11), which is removed: the same payload, timeouts and attribute filtering, gauges only.
 */
final readonly class OtlpGauges
{
    private const ALLOWED = [
        'stage', 'status', 'trigger', 'provider', 'error_code',
        'mode', 'watch_id', 'run_id', 'workflow_id', 'category',
    ];

    public function __construct(private HttpClientInterface $http, private LoggerInterface $logger)
    {
    }

    /** @param list<array{name:string,value:mixed,attributes?:array<string,string|int|float|bool|null>}> $observations */
    public function gauges(array $observations, string $scope, string $endpointVariable): void
    {
        $base = rtrim(trim((string) env($endpointVariable, '')), '/');
        if ($base === '') {
            return;
        }
        $endpoint = str_ends_with($base, '/v1/metrics') ? $base : $base . '/v1/metrics';
        $scope = (string) preg_replace('/[^a-z0-9_.-]/i', '_', $scope);
        $now = (string) ((int) floor(microtime(true) * 1_000_000_000));
        $metrics = [];
        foreach ($observations as $observation) {
            if (!is_numeric($observation['value'] ?? null) || !is_finite((float) $observation['value'])) {
                continue;
            }
            $name = $scope . '.' . preg_replace('/[^a-z0-9_.-]/i', '_', $observation['name']);
            $metrics[$name] ??= ['name' => $name, 'gauge' => ['dataPoints' => []]];
            $metrics[$name]['gauge']['dataPoints'][] = ['timeUnixNano' => $now, 'asDouble' => (float) $observation['value'],
                'attributes' => self::otlp(self::safe($observation['attributes'] ?? []))];
        }
        $environment = strtolower((string) env('ENVIRONMENT', 'development'));
        $environment = trim((string) preg_replace('/[^a-z0-9_-]+/', '-', $environment), '-_');
        $environment = mb_substr($environment !== '' ? $environment : 'development', 0, 40);
        $resource = [
            ['key' => 'service.name', 'value' => ['stringValue' => 'avatawork-' . $scope]],
            ['key' => 'deployment.environment.name', 'value' => ['stringValue' => $environment]],
            ['key' => 'langfuse.environment', 'value' => ['stringValue' => $environment]],
        ];
        try {
            $response = $this->http->request('POST', $endpoint, [
                'headers' => ['Content-Type' => 'application/json'],
                'json' => ['resourceMetrics' => [['resource' => ['attributes' => $resource],
                    'scopeMetrics' => [['scope' => ['name' => 'avatawork.' . $scope, 'version' => '1'], 'metrics' => array_values($metrics)]]]]],
                'timeout' => 2.0,
                'max_duration' => 3.0,
            ]);
            if ($response->getStatusCode() >= 400) {
                $this->logger->warning('Telemetry export was rejected.', ['component' => $scope . '_telemetry']);
            }
        } catch (\Throwable) {
            $this->logger->warning('Telemetry export failed.', ['component' => $scope . '_telemetry']);
        }
    }

    /** @param array<string,string|int|float|bool|null> $attributes @return array<string,string|int|float|bool> */
    private static function safe(array $attributes): array
    {
        $safe = [];
        foreach ($attributes as $key => $value) {
            if (!in_array($key, self::ALLOWED, true) || $value === null) {
                continue;
            }
            if (str_ends_with($key, '_id')) {
                $value = substr(hash('sha256', (string) $value), 0, 16);
            }
            $safe[$key] = is_string($value) ? mb_substr($value, 0, 96) : $value;
        }

        return $safe;
    }

    /** @param array<string,string|int|float|bool> $attributes @return list<array{key:string,value:array<string,mixed>}> */
    private static function otlp(array $attributes): array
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
}
