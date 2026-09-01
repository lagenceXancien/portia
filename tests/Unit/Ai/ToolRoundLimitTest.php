<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\OpenAi\Client;
use Ai\Infrastructure\Services\OpenAi\InstructionsBuilder;
use Ai\Infrastructure\Services\OpenAi\MessageHistoryBuilder;
use Ai\Infrastructure\Services\OpenAi\MessageService;
use Ai\Infrastructure\Services\Tools\AbstractTool;
use Ai\Infrastructure\Services\Tools\CallResponse;
use Ai\Infrastructure\Services\Tools\ToolCollection;
use Billing\Domain\ValueObjects\CreditCount;
use File\Infrastructure\FileService;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Shared\Infrastructure\Services\ModelRegistry;
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class ToolRoundLimitTest extends TestCase
{
    public function testOpenAiStopsBeforeExecutingAThirdToolRound(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $message = Fixtures::userMessage($conversation, $user, 'Loop');
        $tool = new class extends AbstractTool {
            public int $calls = 0;

            public function isEnabled(): bool
            {
                return true;
            }

            public function getDescription(): string
            {
                return 'Always asks the model to continue.';
            }

            public function getDefinitions(): array
            {
                return ['type' => 'object', 'properties' => []];
            }

            public function call(
                ConversationEntity $conversation,
                WorkspaceEntity $workspace,
                UserEntity $user,
                ?VectorSearchContextInterface $assistant = null,
                ?array $params = null,
            ): CallResponse {
                $this->calls++;
                return new CallResponse('continue', new CreditCount(0));
            }
        };

        $tools = $this->createMock(ToolCollection::class);
        $tools->method('getToolsForMessage')
            ->willReturn(new \ArrayIterator(['loop' => $tool]));
        $tools->method('find')->with('loop')->willReturn($tool);

        $client = $this->createMock(Client::class);
        $client->expects(self::exactly(3))
            ->method('sendRequest')
            ->willReturnCallback(fn(): Response => $this->toolCallResponse());
        $client->method('hasCustomKey')->willReturn(false);

        $calculator = $this->createMock(CostCalculator::class);
        $calculator->method('calculate')->willReturn(new CreditCount(0));
        $registry = $this->registry();
        $service = new MessageService(
            $client,
            $calculator,
            new MessageHistoryBuilder($this->createMock(FileService::class)),
            new InstructionsBuilder($tools),
            $tools,
            $registry,
            2
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Maximum tool execution rounds exceeded.');

        try {
            iterator_to_array(
                $service->generateMessage(new Model('test-openai'), $message),
                false
            );
        } finally {
            self::assertSame(2, $tool->calls);
        }
    }

    private function registry(): ModelRegistry
    {
        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetExists')->with('directory')->willReturn(true);
        $registry->method('offsetGet')->with('directory')->willReturn([
            [
                'key' => 'openai',
                'models' => [[
                    'key' => 'test-openai',
                    'type' => 'llm',
                    'enabled' => true,
                    'capabilities' => ['streaming' => false],
                ]],
            ],
        ]);

        return $registry;
    }

    private function toolCallResponse(): Response
    {
        $body = json_encode([
            'output' => [[
                'type' => 'function_call',
                'name' => 'loop',
                'call_id' => 'call-' . uniqid(),
                'arguments' => '{}',
            ]],
            'usage' => [
                'input_tokens' => 1,
                'output_tokens' => 1,
            ],
        ], JSON_THROW_ON_ERROR);

        return (new Response())
            ->withHeader('Content-Type', 'application/json')
            ->withBody((new StreamFactory())->createStream($body));
    }
}
