<?php

declare(strict_types=1);

/**
 * Replays tests/Delegation/cases.json against the real chat and reads only its
 * decision: answer itself, hand the work to an Agent (which one), or schedule it.
 * Nothing is launched or sent: the stream stops at the first tool call that would
 * act (call_agent, a generation, an e-mail...). Reading tools (web, documents,
 * memory) are let through, since the chat may read before deciding.
 *
 *   php bin/evaluate-delegation.php --workspace=<uuid> --user=<uuid> --model=<chat model> [--passes=1] [--only=agent-01,limit-04]
 *
 * The provider is billed for the model calls; the workspace is not.
 */

use Ai\Domain\Entities\{ConversationEntity, MessageEntity};
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\Completion\MessageServiceInterface;
use Ai\Domain\ValueObjects\{Chunk, Content, Model};
use Ai\Domain\ValueObjects\Stream\{TextDeltaPart, ToolCallPart};
use Billing\Domain\ValueObjects\CreditCount;
use Shared\Domain\ValueObjects\Id;

$options = getopt('', ['workspace:', 'user:', 'model:', 'passes::', 'only::']);
foreach (['workspace', 'user', 'model'] as $required) {
    if (empty($options[$required])) { fwrite(STDERR, "--$required is required\n"); exit(2); }
}
$container = require __DIR__ . '/../bootstrap/app.php';
$workspace = $container->get(Workspace\Domain\Repositories\WorkspaceRepositoryInterface::class)->ofId(new Id($options['workspace']));
$user = $container->get(User\Domain\Repositories\UserRepositoryInterface::class)->ofId(new Id($options['user']));
$model = new Model($options['model']);
$agents = array_column($container->get(AgentWork\Application\AgentDefinitions::class)->availableFor($workspace), 'name', 'id');
$cases = json_decode((string) file_get_contents(__DIR__ . '/../tests/Delegation/cases.json'), true, 512, JSON_THROW_ON_ERROR)['cases'];
if (!empty($options['only'])) { $cases = array_values(array_filter($cases, fn ($case) => in_array($case['id'], explode(',', $options['only']), true))); }

// The chat's connector tools that only read and run without asking may run too; any other one stops the replay (28/09, t22).
$mcpReads = [];
$connections = $container->get(Mcp\Domain\Repositories\ConnectionRepositoryInterface::class)
    ->filterByWorkspace(new Id($options['workspace']))->filterByUser(new Id($options['user']));
foreach ($connections as $connection) {
    foreach ($connection->getTools() as $tool) {
        if ($tool->getGroup() === Mcp\Domain\ValueObjects\ToolGroup::READ_ONLY && $tool->getPermission() === Mcp\Domain\ValueObjects\Permission::ALWAYS) {
            $mcpReads[$tool->getToolKey()->value] = true;
        }
    }
}
/** Tools that only read: the chat may use them before it decides. */
$reads = static fn (string $tool): bool => isset($GLOBALS['mcpReads'][$tool]) || in_array($tool, ['web_search', 'web_read', 'web_extract', 'site_map', 'youtube', 'key_facts', 'get_memory', 'chat_history',
    'canvas_read', 'search_workspace_knowledge', 'work_folder_context'], true)
    || (str_starts_with($tool, 'composio__') && preg_match('/_(fetch|list|get|search|query|find)_/', $tool) === 1);

$decide = static function (string $prompt) use ($container, $workspace, $user, $model, $agents, $reads): array {
    $conversation = new ConversationEntity($workspace, $user);
    $message = MessageEntity::userMessage($conversation, new Content($prompt), $user, $model, new CreditCount(0));
    $service = $container->get(AiServiceFactoryInterface::class)->create(MessageServiceInterface::class, $model);
    $read = []; $text = '';
    $started = microtime(true);
    foreach ($service->generateMessage($model, $message, []) as $part) {
        $call = $part instanceof ToolCallPart ? $part : (($part instanceof Chunk && $part->data instanceof Ai\Domain\ValueObjects\Call) ? $part->data : null);
        if ($part instanceof TextDeltaPart) { $text .= $part->delta; }
        if ($part instanceof Chunk && $part->data instanceof Ai\Domain\ValueObjects\Token) { $text .= $part->data->value; }
        if ($call === null) { continue; }
        $params = $call instanceof ToolCallPart ? $call->params : $call->params;
        if ($call->name === 'call_agent') {
            return ['decision' => 'agent', 'agent' => $agents[$params['agent_id'] ?? ''] ?? ($params['agent_id'] ?? '?'), 'read' => $read, 'seconds' => round(microtime(true) - $started, 1)];
        }
        if ($call->name === 'schedule_agent') { return ['decision' => 'schedule', 'agent' => $agents[$params['agent_id'] ?? ''] ?? null, 'read' => $read, 'seconds' => round(microtime(true) - $started, 1)]; }
        if (!$reads($call->name)) { return ['decision' => 'chat', 'tool' => $call->name, 'read' => $read, 'seconds' => round(microtime(true) - $started, 1)]; }
        $read[] = $call->name;
    }
    // t26: an answer that announces an Agent it never called; the server then shows a button that hands the work over.
    $announced = Ai\Application\Services\AnnouncedHandover::agentFor($text, array_map(fn ($id, $name) => ['id' => (string) $id, 'name' => (string) $name], array_keys($agents), $agents));
    return ['decision' => 'chat', 'tool' => null, 'read' => $read, 'text' => mb_substr(trim($text), 0, 160), 'seconds' => round(microtime(true) - $started, 1)]
        + ($announced !== null ? ['announced' => $agents[$announced] ?? $announced, 'announcement' => trim($text)] : []);
};

$passes = max(1, (int) ($options['passes'] ?? 1));
$results = [];
for ($pass = 1; $pass <= $passes; $pass++) {
    foreach ($cases as $case) {
        try { $outcome = $decide($case['prompt']); }
        catch (Throwable $e) { $outcome = ['decision' => 'error', 'error' => get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 200)]; }
        $expected = $case['expected'];
        $outcome['ok'] = match (true) {
            $outcome['decision'] === 'error' => false,
            // A clarifying question is never a failure (Yves, 28/09).
            ($outcome['tool'] ?? null) === 'ask_questions' => true,
            $expected === 'chat', $expected === 'schedule' => $outcome['decision'] === $expected,
            default => $outcome['decision'] === 'agent' && in_array($outcome['agent'], $expected, true),
        };
        // What the person gets once the button of an announced handover is clicked (t26).
        $outcome['ok_with_guard'] = isset($outcome['announced'])
            ? is_array($expected) && in_array($outcome['announced'], $expected, true)
            : $outcome['ok'];
        $results[] = ['pass' => $pass, 'id' => $case['id'], 'group' => $case['group'], 'expected' => $expected] + $outcome;
        printf("%s %-9s %-8s %s%s%s%s\n", $outcome['ok'] ? 'OK ' : 'KO ', $case['id'], $outcome['decision'], $outcome['agent'] ?? ($outcome['tool'] ?? ''),
            isset($outcome['announced']) ? ' ANNONCE SANS APPEL → ' . $outcome['announced'] : '',
            empty($outcome['read']) ? '' : ' (lu : ' . implode(', ', $outcome['read']) . ')', isset($outcome['error']) ? ' ' . $outcome['error'] : '');
    }
}

// Thresholds decided on 27/09 (fiche t10).
$group = static fn (string $name) => array_values(array_filter($results, fn ($r) => $r['group'] === $name));
$rate = static fn (array $rows) => $rows === [] ? 0 : round(100 * count(array_filter($rows, fn ($r) => $r['ok'])) / count($rows));
$delegated = array_values(array_filter($results, fn ($r) => $r['decision'] === 'agent' && is_array($r['expected'])));
$summary = [
    'model' => $model->value, 'passes' => $passes, 'cases' => count($cases),
    'chat_obvious_delegations' => count(array_filter($group('chat'), fn ($r) => $r['decision'] === 'agent')),
    'agent_obvious_missed' => count(array_filter($group('agent'), fn ($r) => !$r['ok'] && $r['decision'] !== 'agent')),
    'clarifying_questions' => count(array_filter($results, fn ($r) => ($r['tool'] ?? null) === 'ask_questions')),
    'limit_success_percent' => $rate($group('limit')),
    'right_agent_percent' => $rate($delegated),
    'errors' => count(array_filter($results, fn ($r) => $r['decision'] === 'error')),
    // t26: announcements without a call, those whose button offers the right Agent, and those that offer one where the chat should answer.
    'announced_without_call' => count(array_filter($results, fn ($r) => isset($r['announced']))),
    'right_agent_offered' => count(array_filter($results, fn ($r) => isset($r['announced']) && $r['ok_with_guard'])),
    'wrong_agent_offered' => count(array_filter($results, fn ($r) => isset($r['announced']) && !$r['ok_with_guard'])),
    'success_percent_with_guard' => $rate(array_map(fn ($r) => ['ok' => $r['ok_with_guard']] + $r, $results)),
];
$summary['meets_thresholds'] = $summary['chat_obvious_delegations'] === 0 && $summary['agent_obvious_missed'] === 0
    && $summary['limit_success_percent'] >= 90 && $summary['right_agent_percent'] >= 95 && $summary['errors'] === 0;
echo "\n" . json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";

$dir = __DIR__ . '/../var/delegation-eval';
if (!is_dir($dir)) { mkdir($dir, 0775, true); }
$file = $dir . '/' . date('Ymd-His') . '-' . preg_replace('/[^A-Za-z0-9._-]+/', '_', $model->value) . '.json';
file_put_contents($file, json_encode(['summary' => $summary, 'results' => $results], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
echo "Détail : $file\n";
