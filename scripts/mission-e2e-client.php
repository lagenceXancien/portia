<?php
declare(strict_types=1);
// Included only by the isolated authenticated test container. No network fallback.
if (env('ENVIRONMENT') !== 'test' || env('AVATAWORK_E2E_RELEASE_AUTHENTICATED') !== '1' || env('AVATAWORK_E2E_DETERMINISTIC_AGENTS') !== '1') { throw new RuntimeException('test_fixture_only'); }
$http = new \Symfony\Component\HttpClient\MockHttpClient(static function (string $method, string $url, array $options): \Symfony\Component\HttpClient\Response\MockResponse {
    $path = parse_url($url, PHP_URL_PATH);
    $body = json_decode($options['body'] ?? '{}', true, 512, JSON_THROW_ON_ERROR);
    $sessionId = 'session_local_' . substr(hash('sha256', (string) ($body['metadata']['avatawork_attempt'] ?? 'fixture')), 0, 24);
    $suffix = substr(hash('sha256', dirname($path)), 0, 24);
    $runtime = (string) env('AVATAWORK_E2E_RUNTIME_ROOT');
    if ($runtime === '' || !is_dir($runtime)) { throw new RuntimeException('isolated_provider_runtime_required'); }
    $statePath = static fn (string $id): string => $runtime . '/simulated-session-' . hash('sha256', $id) . '.json';
    if ($method === 'POST' && $path === '/v1/agents/sessions') {
        // Ne réclame une lecture que si une source est effectivement déclarée :
        // demander la source 0 quand il n'y en a aucune bloquait la mission en
        // rapprochement au lieu d'exercer la passerelle d'outils.
        $actions = [];
        $hasSource = preg_match('/Sources sélectionnées : \[\s*\{/u', (string) ($body['agent']['instructions'] ?? '')) === 1;
        foreach ($hasSource ? ($body['agent']['tools'] ?? []) : [] as $tool) {
            if (($tool['type'] ?? '') === 'function' && ($tool['name'] ?? '') === 'read_document') {
                $actions[] = ['type' => 'function_call', 'name' => 'read_document', 'arguments' => ['source_index' => 0], 'turn_id' => 'turn_' . $sessionId, 'call_id' => 'read_source'];
            }
        }
        file_put_contents($statePath($sessionId), json_encode(['id' => $sessionId, 'status' => 'idle', 'required_actions' => $actions], JSON_THROW_ON_ERROR), LOCK_EX);
    }
    if ($method === 'POST' && str_ends_with($path, '/events')) {
        $id = basename(dirname($path)); $state = json_decode(file_get_contents($statePath($id)), true, 512, JSON_THROW_ON_ERROR);
        foreach ($body['events'] ?? [] as $event) {
            if (($event['type'] ?? '') !== 'agent.session.input.tool_result' || ($event['success'] ?? false) !== true) { throw new RuntimeException('unexpected_simulated_tool_result'); }
        }
        $state['required_actions'] = []; file_put_contents($statePath($id), json_encode($state, JSON_THROW_ON_ERROR), LOCK_EX);
        return new \Symfony\Component\HttpClient\Response\MockResponse('{}');
    }
    $response = match (true) {
        $method === 'POST' && $path === '/v1/agents/sessions' => ['id' => $sessionId, 'status' => 'idle'],
        $method === 'GET' && preg_match('#^/v1/agents/sessions/session_local_[a-f0-9]+$#D', $path) => (static function () use ($statePath, $path): array {
            $file = $statePath(basename($path)); $state = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
            if (env('AVATAWORK_E2E_TEMPORAL_PAUSE_AFTER_FIRST') === '1' && empty($state['temporal_pause_observed'])) {
                $state['temporal_pause_observed'] = true; file_put_contents($file, json_encode($state, JSON_THROW_ON_ERROR), LOCK_EX);
                $state['status'] = 'in_progress'; return $state;
            }
            return $state;
        })(),
        $method === 'GET' && str_ends_with($path, '/turns') => ['data' => [['id' => 'turn_local_' . $suffix, 'status' => 'completed', 'usage' => ['input_tokens' => 2, 'output_tokens' => 1]]]],
        $method === 'GET' && str_ends_with($path, '/items') => ['data' => [['id' => 'item_local_' . $suffix, 'role' => 'assistant', 'status' => 'completed', 'content' => [['type' => 'output_text', 'text' => 'Résultat du fournisseur simulé, conservé dans Avatawork.']]]]],
        $method === 'GET' && str_ends_with($path, '/artifacts') => ['data' => []],
        default => throw new RuntimeException('unexpected_simulated_agents_request:' . $method . ':' . $path),
    };
    return new \Symfony\Component\HttpClient\Response\MockResponse(json_encode($response, JSON_THROW_ON_ERROR));
});
return new \AgentWork\Infrastructure\OpenAi\AgentsClient($http, 'local-fixture-not-a-provider-key');
