<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\Anthropic\Client;
use Ai\Infrastructure\Services\Anthropic\MessageHistoryBuilder;
use Ai\Infrastructure\Services\Anthropic\MessageService;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\PersonalizationBuilder;
use Ai\Infrastructure\Services\Tools\ToolCollection;
use Billing\Domain\ValueObjects\CreditCount;
use File\Infrastructure\FileService;
use Gioni06\Gpt3Tokenizer\Gpt3Tokenizer;
use Gioni06\Gpt3Tokenizer\Gpt3TokenizerConfig;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;
use Shared\Infrastructure\Services\ModelRegistry;
use Tests\Support\Fixtures;

final class AnthropicCacheUsageBillingTest extends TestCase
{
    public function testAnthropicBillsCacheCreationAndCacheReadTokensAccurately(): void
    {
        $tools = $this->createMock(ToolCollection::class);
        $tools->method('getToolsForMessage')->willReturn(new \ArrayIterator([]));
        $tools->method('getSystemInstructionsForMessage')->willReturn([]);

        $sse = implode("\n", [
            'data: ' . json_encode([
                'type' => 'message_start',
                'message' => [
                    'usage' => [
                        'input_tokens' => 50,
                        'cache_creation_input_tokens' => 400,
                        'cache_read_input_tokens' => 2000,
                        'output_tokens' => 0,
                    ],
                ],
            ]),
            'data: ' . json_encode([
                'type' => 'content_block_start',
                'index' => 0,
                'content_block' => ['type' => 'text', 'text' => ''],
            ]),
            'data: ' . json_encode([
                'type' => 'content_block_delta',
                'index' => 0,
                'delta' => ['type' => 'text_delta', 'text' => 'Cached reply.'],
            ]),
            'data: ' . json_encode([
                'type' => 'message_delta',
                'usage' => ['output_tokens' => 25],
            ]),
            '',
        ]);

        $client = $this->createMock(Client::class);
        $client->method('sendRequest')->willReturn(
            (new Response())
                ->withHeader('Content-Type', 'text/event-stream')
                ->withBody((new StreamFactory())->createStream($sse))
        );
        $client->method('hasCustomKey')->willReturn(false);

        $calculator = $this->createMock(CostCalculator::class);
        $calculator->method('calculate')
            ->willReturnCallback(fn(float|int $amount): CreditCount => new CreditCount($amount));

        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetExists')->with('directory')->willReturn(true);
        $registry->method('offsetGet')->with('directory')->willReturn([[
            'key' => 'anthropic',
            'models' => [[
                'key' => 'test-anthropic',
                'type' => 'llm',
                'enabled' => true,
                'capabilities' => ['streaming' => true],
            ]],
        ]]);

        $service = new MessageService(
            $client,
            $calculator,
            new MessageHistoryBuilder(
                $this->createMock(FileService::class),
                new Gpt3Tokenizer(new Gpt3TokenizerConfig()),
            ),
            $tools,
            new PersonalizationBuilder(),
            $registry,
        );

        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $gen = $service->generateMessage(
            new Model('test-anthropic'),
            Fixtures::userMessage($conversation, $user, 'Hello cached world')
        );
        iterator_to_array($gen, false);

        // Input: 50 + 400*1.25 (500) + 2000*0.1 (200) = 750; Output: 25 => Total: 775
        self::assertEqualsWithDelta(775.0, $gen->getReturn()->value, 0.001);
    }
}
