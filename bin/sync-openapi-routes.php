<?php

declare(strict_types=1);

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols

use Easy\Router\Map;
use Easy\Router\Mapper\AttributeMapper;

require dirname(__DIR__) . '/bootstrap/autoload.php';

const OPENAPI_SECURITY_SCHEME = 'apikey-header-X-Api-Key';

$root = dirname(__DIR__);
$mode = $argv[1] ?? '--check';
if (!in_array($mode, ['--check', '--sync'], true)) {
    fwrite(STDERR, "Usage: php bin/sync-openapi-routes.php [--check|--sync]\n");
    exit(2);
}

$mapper = new AttributeMapper();
$mapper->addPath($root . '/src');

/** @var array{app: array<string,array<string,string>>, admin: array<string,array<string,string>>} $routes */
$routes = ['app' => [], 'admin' => []];
foreach ($mapper as $map) {
    if (!$map instanceof Map || !is_string($map->handler)) {
        continue;
    }

    $path = $map->getPath();
    if ($path === '/admin/api' || str_starts_with($path, '/admin/api/')) {
        $surface = 'admin';
        $path = substr($path, strlen('/admin/api')) ?: '/';
    } elseif ($path === '/api' || str_starts_with($path, '/api/')) {
        $surface = 'app';
        $path = substr($path, strlen('/api')) ?: '/';
    } else {
        continue;
    }

    $path = openApiPath($path);
    $method = strtolower($map->method->value);
    $routes[$surface][$path][$method] = $map->handler;
}

$documents = [
    'app' => $root . '/docs/openapi.json',
    'admin' => $root . '/docs/admin-openapi.json',
];
$failed = false;
foreach ($documents as $surface => $filename) {
    $document = json_decode(
        (string) file_get_contents($filename),
        true,
        512,
        JSON_THROW_ON_ERROR,
    );
    if (!is_array($document) || !is_array($document['paths'] ?? null)) {
        throw new RuntimeException('Invalid OpenAPI document: ' . $filename);
    }

    $missing = [];
    foreach ($routes[$surface] as $path => $methods) {
        foreach ($methods as $method => $handler) {
            if (!isset($document['paths'][$path][$method])) {
                $missing[$path][$method] = $handler;
            }
        }
    }

    if ($mode === '--check') {
        if ($missing !== []) {
            $failed = true;
            fwrite(
                STDERR,
                sprintf(
                    "%s OpenAPI is missing %d routed operations. Run --sync.\n",
                    $surface,
                    countOperations($missing),
                ),
            );
        }
        continue;
    }

    foreach ($routes[$surface] as $path => $methods) {
        foreach ($methods as $method => $handler) {
            $existing = $document['paths'][$path][$method] ?? null;
            if (
                $existing === null
                || (is_array($existing)
                    && ($existing['x-avatawork-generated'] ?? false) === true)
            ) {
                $regenerated = generatedOperation(
                    $method,
                    $path,
                    $handler,
                );
                if (is_array($existing) && isset($existing['requestBody']) && !isset($regenerated['requestBody'])) {
                    $regenerated['requestBody'] = $existing['requestBody'];
                }
                $document['paths'][$path][$method] = $regenerated;
            }
        }
    }

    // What each change expects (la porte Portia, lot 3, 15/11): the fields its handler validates, read from
    // its source, so an Agent writes them right the first time instead of guessing from the error.
    foreach ($routes[$surface] as $path => $methods) {
        foreach ($methods as $method => $handler) {
            if ($method === 'get' || !is_array($document['paths'][$path][$method] ?? null)) {
                continue;
            }
            $fields = handlerFields($handler);
            if ($fields === []) {
                unset($document['paths'][$path][$method]['x-avatawork-fields']);
            } else {
                $document['paths'][$path][$method]['x-avatawork-fields'] = $fields;
            }
        }
    }

    $document['info']['version'] = '4.1.1';
    $document['x-avatawork-route-inventory'] = [
        'source' => 'Easy\\Router route attributes',
        'operation_count' => countOperations($routes[$surface]),
        'generated_operation_count' => countGeneratedOperations($document),
        'policy' => 'Detailed schemas are preserved; generated stubs block undocumented route drift.',
    ];
    file_put_contents(
        $filename,
        json_encode(
            $document,
            JSON_THROW_ON_ERROR
                | JSON_PRETTY_PRINT
                | JSON_UNESCAPED_SLASHES
                | JSON_UNESCAPED_UNICODE,
        ) . "\n",
    );
    fwrite(
        STDOUT,
        sprintf(
            "%s OpenAPI synchronized: operations=%d, added=%d.\n",
            $surface,
            countOperations($routes[$surface]),
            countOperations($missing),
        ),
    );
}

exit($failed ? 1 : 0);

function openApiPath(string $path): string
{
    $normalized = preg_replace_callback(
        '/\[([^\]]*):([A-Za-z_][A-Za-z0-9_]*)\]/',
        static fn(array $match): string => '{' . $match[2] . '}',
        $path,
    );
    if (!is_string($normalized)) {
        throw new RuntimeException('Unable to normalize route path');
    }

    return '/' . trim($normalized, '/');
}

/**
 * The fields a handler validates: the `'name' => 'rules'` pairs of its validateRequest(...) calls.
 * ponytail: a static read of the source; a handler that validates elsewhere gives none, and the Agent
 * learns its fields from the route's error instead.
 *
 * @return array<string,string>
 */
function handlerFields(string $handler): array
{
    try {
        $file = (new ReflectionClass($handler))->getFileName();
    } catch (ReflectionException) {
        return [];
    }
    $source = is_string($file) ? (string) file_get_contents($file) : '';
    $fields = [];
    if (preg_match_all('/validateRequest\(\s*\$[A-Za-z_]+\s*,\s*\[(.*?)\]\s*\)\s*;/s', $source, $calls)) {
        foreach ($calls[1] as $rules) {
            preg_match_all('/[\'"]([A-Za-z0-9_.*]+)[\'"]\s*=>\s*[\'"]([^\'"]*)[\'"]/', $rules, $pairs, PREG_SET_ORDER);
            foreach ($pairs as [, $name, $rule]) {
                $fields[$name] = $rule;
            }
        }
    }

    return $fields;
}

/** @return array<string,mixed> */
function generatedOperation(string $method, string $path, string $handler): array
{
    $shortName = substr($handler, (int) strrpos($handler, '\\') + 1);
    $operation = [
        'summary' => trim((string) preg_replace(
            '/(?<!^)[A-Z]/',
            ' $0',
            preg_replace('/RequestHandler$/', '', $shortName) ?? $shortName,
        )),
        'description' => 'Route synchronized from the application. Response schema review is tracked separately.',
        'operationId' => 'route-' . substr(hash('sha256', $method . ' ' . $path), 0, 16),
        'tags' => ['Route inventory'],
        'x-avatawork-handler' => $handler,
        'x-avatawork-generated' => true,
    ];
    $operation['security'] = str_starts_with($path, '/auth/')
        || str_starts_with($path, '/public/')
        ? []
        : [[OPENAPI_SECURITY_SCHEME => []]];

    $parameters = [];
    if (preg_match_all('/\{([A-Za-z_][A-Za-z0-9_]*)\}/', $path, $matches)) {
        foreach ($matches[1] as $name) {
            $parameters[] = [
                'name' => $name,
                'in' => 'path',
                'required' => true,
                'schema' => ['type' => 'string'],
            ];
        }
    }
    if ($parameters !== []) {
        $operation['parameters'] = $parameters;
    }

    $operation['responses'] = [
        '2XX' => ['description' => 'Successful response'],
        '4XX' => ['description' => 'Request rejected'],
        '5XX' => ['description' => 'Server failure'],
    ];

    return $operation;
}

/** @param array<string,array<string,mixed>> $paths */
function countOperations(array $paths): int
{
    $count = 0;
    foreach ($paths as $methods) {
        foreach ($methods as $method => $_operation) {
            if (in_array($method, ['get', 'post', 'put', 'patch', 'delete', 'head', 'options'], true)) {
                $count++;
            }
        }
    }

    return $count;
}

/** @param array<string,mixed> $document */
function countGeneratedOperations(array $document): int
{
    $count = 0;
    foreach (($document['paths'] ?? []) as $methods) {
        if (!is_array($methods)) {
            continue;
        }
        foreach ($methods as $operation) {
            if (is_array($operation) && ($operation['x-avatawork-generated'] ?? false) === true) {
                $count++;
            }
        }
    }

    return $count;
}
