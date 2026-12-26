<?php

declare(strict_types=1);

// Included only by the isolated authenticated test container. No network fallback.
if (
    env('ENVIRONMENT') !== 'test'
    || env('AVATAWORK_E2E_RELEASE_AUTHENTICATED') !== '1'
    || env('AVATAWORK_E2E_DETERMINISTIC_AGENTS') !== '1'
) {
    throw new RuntimeException('test_fixture_only');
}
$runtime = (string) env('AVATAWORK_E2E_RUNTIME_ROOT');
if ($runtime === '' || !is_dir($runtime)) {
    throw new RuntimeException('isolated_provider_runtime_required');
}
require_once dirname(__DIR__) . '/tests/Support/FakeClaude.php';

return new \AgentWork\Infrastructure\Anthropic\ManagedAgentsClient(
    \Tests\Support\FakeClaude::sharedClient($runtime . '/simulated-claude'),
    'local-fixture-not-a-provider-key',
);
