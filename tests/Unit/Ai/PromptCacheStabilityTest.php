<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\Anthropic\Client as AnthropicClient;
use Ai\Infrastructure\Services\Anthropic\MessageHistoryBuilder as AnthropicHistory;
use Ai\Infrastructure\Services\Anthropic\MessageService as AnthropicMessageService;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\Custom\Helper as CustomHelper;
use Ai\Infrastructure\Services\OpenAi\InstructionsBuilder;
use Ai\Infrastructure\Services\PersonalizationBuilder;
use Ai\Infrastructure\Services\Tools\AbstractTool;
use Ai\Infrastructure\Services\Tools\CallResponse;
use Ai\Infrastructure\Services\Tools\GetMemory;
use Ai\Infrastructure\Services\Tools\ToolCollection;
use Ai\Infrastructure\Services\Tools\WorkFolderContext;
use Billing\Domain\Entities\PlanSnapshotEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\CreditCount;
use Billing\Domain\ValueObjects\PlanConfig;
use File\Infrastructure\FileService;
use Gioni06\Gpt3Tokenizer\Gpt3Tokenizer;
use Gioni06\Gpt3Tokenizer\Gpt3TokenizerConfig;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use ReflectionProperty;
use Shared\Infrastructure\Services\ModelRegistry;
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class PromptCacheStabilityTest extends TestCase
{
    public function testTier2MemoryAndWorkFolderContextStayOutOfStaticSystemPrefix(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $this->attachPlan($workspace, [
            'chat' => ['is_enabled' => true],
            'tools' => ['memory' => true],
        ]);

        $conversation = Fixtures::conversation($workspace, $user);
        $conversation->addMeta('work_folder_id', 'folder-123');

        $m1 = MessageEntity::userMessage($conversation, new Content('Tell me about client Alpha budget'), $user, new Model('m'), new CreditCount(0));
        $m2 = MessageEntity::userMessage($conversation, new Content('Now review server uptime metrics'), $user, new Model('m'), new CreditCount(0), $m1);

        $hybridMemoryTool = new class extends AbstractTool {
            public function isEnabled(): bool { return true; }
            public function getDescription(): string { return 'mem'; }
            public function getDefinitions(): array { return ['type' => 'object', 'properties' => []]; }
            public function getSystemInstructions(?MessageEntity $message = null): ?string { return 'Memory base rule.'; }
            public function call(ConversationEntity $c, WorkspaceEntity $w, UserEntity $u, ?VectorSearchContextInterface $a = null, ?array $params = null): CallResponse
            {
                $q = (string) ($params['query'] ?? '');
                return new CallResponse(json_encode([
                    'memories' => [['id' => 'mem-1', 'content' => 'Recall for: ' . $q]],
                    'retrieval' => ['strategy' => 'hybrid', 'returned_count' => 1, 'total_count' => 45],
                ], JSON_THROW_ON_ERROR), new CreditCount(0));
            }
        };

        $folderTool = new class extends AbstractTool {
            public function isEnabled(): bool { return true; }
            public function getDescription(): string { return 'wf'; }
            public function getDefinitions(): array { return ['type' => 'object', 'properties' => []]; }
            public function getSystemInstructions(?MessageEntity $message = null): ?string { return 'Work folder base rule.'; }
            public function call(ConversationEntity $c, WorkspaceEntity $w, UserEntity $u, ?VectorSearchContextInterface $a = null, ?array $params = null): CallResponse
            {
                return new CallResponse('{"relevant_for":"' . ($params['query'] ?? '') . '"}', new CreditCount(0));
            }
        };

        $tools = new ToolCollection($this->createMock(ContainerInterface::class));
        $tools->add(GetMemory::LOOKUP_KEY, $hybridMemoryTool);
        $tools->add(WorkFolderContext::LOOKUP_KEY, $folderTool);

        $builder = new InstructionsBuilder($tools, new PersonalizationBuilder());
        $split1 = $builder->buildSplit($m1);
        $split2 = $builder->buildSplit($m2);

        // Static prefix is byte-identical across turns with totally different queries!
        self::assertSame($split1->staticInstructions, $split2->staticInstructions);
        self::assertStringNotContainsString('client Alpha budget', implode("\n", $split1->staticInstructions));

        // Dynamic turn context carries the query-specific recalls.
        self::assertStringContainsString('Recall for: Tell me about client Alpha budget', implode("\n", $split1->dynamicTurnContext));
        self::assertStringContainsString('Recall for: Now review server uptime metrics', implode("\n", $split2->dynamicTurnContext));
    }

    public function testVerbatimMemoryStaysInStaticPrefixForCaching(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $this->attachPlan($workspace, [
            'chat' => ['is_enabled' => true],
            'tools' => ['memory' => true],
        ]);
        $conversation = Fixtures::conversation($workspace, $user);
        $msg = MessageEntity::userMessage($conversation, new Content('Hello'), $user, new Model('m'), new CreditCount(0));

        $verbatimMemoryTool = new class extends AbstractTool {
            public function isEnabled(): bool { return true; }
            public function getDescription(): string { return 'mem'; }
            public function getDefinitions(): array { return ['type' => 'object', 'properties' => []]; }
            public function getSystemInstructions(?MessageEntity $message = null): ?string { return 'Memory base rule.'; }
            public function call(ConversationEntity $c, WorkspaceEntity $w, UserEntity $u, ?VectorSearchContextInterface $a = null, ?array $params = null): CallResponse
            {
                return new CallResponse(json_encode([
                    'memories' => [['id' => 'mem-1', 'content' => 'Lives in Paris.']],
                    'retrieval' => ['strategy' => 'verbatim', 'returned_count' => 1, 'total_count' => 1],
                ], JSON_THROW_ON_ERROR), new CreditCount(0));
            }
        };

        $tools = new ToolCollection($this->createMock(ContainerInterface::class));
        $tools->add(GetMemory::LOOKUP_KEY, $verbatimMemoryTool);

        $split = $tools->splitSystemInstructionsForMessage($msg);
        self::assertNotNull($split);
        self::assertStringContainsString('Lives in Paris.', implode("\n", $split->staticInstructions));
        self::assertCount(1, $split->dynamicTurnContext, 'only the time where the person is changes');
    }

    public function testAnthropicDirectSetsCacheControlOnSystemAndHistoryPrefixAndAttachesTurnContextAtTail(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $this->attachPlan($workspace, [
            'chat' => ['is_enabled' => true],
            'tools' => ['memory' => true],
        ]);
        $conversation = Fixtures::conversation($workspace, $user);
        $m1 = MessageEntity::userMessage($conversation, new Content('First question'), $user, new Model('claude-test'), new CreditCount(0));
        $m2 = MessageEntity::assistantMessage($conversation, new Content('First answer'), $m1, new CreditCount(0), new Model('claude-test'));
        $m3 = MessageEntity::userMessage($conversation, new Content('Second question'), $user, new Model('claude-test'), new CreditCount(0), $m2);

        $hybridMemoryTool = new class extends AbstractTool {
            public function isEnabled(): bool { return true; }
            public function getDescription(): string { return 'mem'; }
            public function getDefinitions(): array { return ['type' => 'object', 'properties' => []]; }
            public function getSystemInstructions(?MessageEntity $message = null): ?string { return 'Memory base.'; }
            public function call(ConversationEntity $c, WorkspaceEntity $w, UserEntity $u, ?VectorSearchContextInterface $a = null, ?array $params = null): CallResponse
            {
                return new CallResponse(json_encode([
                    'memories' => [['id' => 'mem-1', 'content' => 'Dynamic fact for turn 2']],
                    'retrieval' => ['strategy' => 'hybrid', 'returned_count' => 1, 'total_count' => 30],
                ], JSON_THROW_ON_ERROR), new CreditCount(0));
            }
        };

        $tools = new ToolCollection($this->createMock(ContainerInterface::class));
        $tools->add(GetMemory::LOOKUP_KEY, $hybridMemoryTool);

        $capturedBody = null;
        $client = $this->createMock(AnthropicClient::class);
        $client->method('hasCustomKey')->willReturn(false);
        $client->method('sendRequest')->willReturnCallback(function (string $m, string $p, array $body) use (&$capturedBody): Response {
            $capturedBody = $body;

            return (new Response())
                ->withHeader('Content-Type', 'application/json')
                ->withBody((new StreamFactory())->createStream(json_encode([
                    'content' => [['type' => 'text', 'text' => 'Reply']],
                    'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
                ], JSON_THROW_ON_ERROR)));
        });

        $calculator = $this->createMock(CostCalculator::class);
        $calculator->method('calculate')->willReturn(new CreditCount(1));

        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetExists')->with('directory')->willReturn(true);
        $registry->method('offsetGet')->with('directory')->willReturn([[
            'key' => 'anthropic',
            'models' => [[
                'key' => 'claude-test',
                'type' => 'llm',
                'enabled' => true,
                'capabilities' => ['streaming' => false],
            ]],
        ]]);

        $service = new AnthropicMessageService(
            $client,
            $calculator,
            new AnthropicHistory(
                $this->createMock(FileService::class),
                new Gpt3Tokenizer(new Gpt3TokenizerConfig()),
            ),
            $tools,
            new PersonalizationBuilder(),
            $registry,
        );

        iterator_to_array($service->generateMessage(new Model('claude-test'), $m3), false);

        self::assertIsArray($capturedBody);
        // Breakpoint #1 on static system prompt (must NOT include dynamic fact)
        self::assertSame(['type' => 'ephemeral'], $capturedBody['system'][0]['cache_control'] ?? null);
        self::assertStringNotContainsString('Dynamic fact for turn 2', (string) ($capturedBody['system'][0]['text'] ?? ''));

        // Breakpoint #3 on penultimate message (m2 = assistant)
        $penultimate = $capturedBody['messages'][count($capturedBody['messages']) - 2];
        self::assertSame('assistant', $penultimate['role']);
        self::assertSame(['type' => 'ephemeral'], $penultimate['content'][0]['cache_control'] ?? null);

        // Dynamic turn context attached to the final user turn inside <turn_context>
        $last = $capturedBody['messages'][count($capturedBody['messages']) - 1];
        self::assertSame('user', $last['role']);
        self::assertStringContainsString('<turn_context>', (string) ($last['content'][0]['text'] ?? ''));
        self::assertStringContainsString('Dynamic fact for turn 2', (string) ($last['content'][0]['text'] ?? ''));
    }

    public function testOpenRouterHelperMarksSystemCheckpointAndPenultimateMessageForClaude(): void
    {
        $helper = new CustomHelper();
        $body = $helper->prepareChatCompletionsBody(
            new Model('openrouter/anthropic/claude-sonnet-5'),
            [
                'messages' => [
                    ['role' => 'system', 'content' => 'Rules'],
                    ['role' => 'user', 'content' => '<conversation_summary compacted_messages="12">Earlier summary</conversation_summary>'],
                    ['role' => 'assistant', 'content' => 'Recent assistant answer'],
                    ['role' => 'user', 'content' => 'Current question'],
                ],
            ],
        );

        self::assertSame(['type' => 'ephemeral'], $body['messages'][0]['content'][0]['cache_control'] ?? null);
        self::assertSame(['type' => 'ephemeral'], $body['messages'][1]['content'][0]['cache_control'] ?? null);
        self::assertSame(['type' => 'ephemeral'], $body['messages'][2]['content'][0]['cache_control'] ?? null);
        self::assertSame('Current question', $body['messages'][3]['content']);
    }

    private function attachPlan(WorkspaceEntity $workspace, array $planData): void
    {
        $plan = $this->createMock(PlanSnapshotEntity::class);
        $plan->method('getConfig')->willReturn(new PlanConfig($planData));

        $subscription = $this->createMock(SubscriptionEntity::class);
        $subscription->method('getPlan')->willReturn($plan);

        $property = new ReflectionProperty($workspace, 'subscription');
        $property->setAccessible(true);
        $property->setValue($workspace, $subscription);
    }
}
