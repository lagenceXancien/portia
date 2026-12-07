<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\Exceptions\ApiException;
use Ai\Domain\Exceptions\GenerationCancelledException;
use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\Custom\MessageService as OpenRouter;
use Ai\Infrastructure\Services\Kie\Text\ClaudeMessageService;
use Ai\Infrastructure\Services\Kie\Text\GptMessageService;
use Ai\Infrastructure\Services\Kie\Text\GrokMessageService;
use Ai\Infrastructure\Services\Kie\Text\MessageService;
use Ai\Infrastructure\Services\Kie\Text\TextModels;
use Ai\Infrastructure\Services\Kie\Text\TextTransport;
use Generator;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;

/** The text of a turn: kie.ai first, OpenRouter behind it, one answer for the user (06/12). */
final class KieTextTest extends TestCase
{
    public function testWhichOpenRouterModelsKieServes(): void
    {
        self::assertSame(['api' => 'anthropic', 'kie' => 'claude-opus-5-5', 'card' => 'claude-opus-5-5'], TextModels::find('openrouter/anthropic/claude-opus-5.5'));
        self::assertSame('gpt-6-1-sol', TextModels::find('openrouter/openai/gpt-6.1-sol')['kie'] ?? null);
        self::assertSame('grok-4-7', TextModels::find('openrouter/x-ai/grok-4.7')['kie'] ?? null);
        self::assertNull(TextModels::find('openrouter/openai/gpt-6-luna'), 'retired at kie.ai');
        self::assertNull(TextModels::find('openrouter/anthropic/claude-fable-5.1'));
    }

    public function testTheRequestLeavesRenamedForKie(): void
    {
        $sent = null;
        $transport = $this->transport(function (RequestInterface $req) use (&$sent) {
            $sent = $req;
            return (new Response('php://memory', 200, ['Content-Type' => 'text/event-stream']));
        });

        $transport->send('claude/v1/messages', ['model' => 'openrouter/anthropic/claude-sonnet-5.5', 'thinking' => ['type' => 'adaptive'], 'stream' => true]);

        self::assertSame('https://api.kie.ai/claude/v1/messages', (string) $sent->getUri());
        self::assertSame('Bearer kie-key', $sent->getHeaderLine('Authorization'));
        $body = json_decode((string) $sent->getBody(), true);
        self::assertSame('claude-sonnet-5-5', $body['model']);
        self::assertTrue($body['thinkingFlag']);
    }

    public function testRefusalsThrowBeforeAWordIsRead(): void
    {
        foreach ([
            new Response('php://memory', 400),
            $this->json(['code' => 402, 'msg' => 'Insufficient credits']),
            $this->json(['error' => ['type' => 'invalid_request_error', 'message' => 'no']]),
        ] as $answer) {
            try {
                $this->transport(fn () => $answer)->send('codex/v1/responses', ['model' => 'openrouter/openai/gpt-6.1-sol']);
                self::fail('kie.ai refusal not caught');
            } catch (ApiException) {
                self::addToAssertionCount(1);
            }
        }

        $ok = $this->transport(fn () => $this->json(['id' => 'msg_1', 'content' => []]))->send('claude/v1/messages', ['model' => 'openrouter/anthropic/claude-opus-5.5']);
        self::assertSame('msg_1', json_decode($ok->getBody()->getContents())->id, 'a JSON answer is still readable');

        $this->expectException(ApiException::class);
        $this->transport(fn () => new Response())->send('claude/v1/messages', ['model' => 'openrouter/meta/llama']);
    }

    public function testKieAnswersTheTurn(): void
    {
        $router = $this->router(claude: $this->turn(['Hello', ' there'], 'cost'), openRouter: $this->untouched());

        $gen = $router->generateMessage(new Model('openrouter/anthropic/claude-opus-5.5'), $this->createMock(MessageEntity::class));
        self::assertSame(['Hello', ' there'], iterator_to_array($gen, false));
        self::assertSame('cost', $gen->getReturn());
    }

    public function testOpenRouterTakesATurnKieDropsBeforeItsFirstWord(): void
    {
        $router = $this->router(gpt: $this->failing([], new ApiException('kie.ai refused the request (HTTP 410).')), openRouter: $this->turn(['From OpenRouter'], 'or-cost'));

        $gen = $router->generateMessage(new Model('openrouter/openai/gpt-6.1-sol'), $this->createMock(MessageEntity::class));
        self::assertSame(['From OpenRouter'], iterator_to_array($gen, false));
        self::assertSame('or-cost', $gen->getReturn());
    }

    public function testAFailureAfterTheFirstWordIsNotRepeatedElsewhere(): void
    {
        $router = $this->router(grok: $this->failing(['Half'], new ApiException('cut')), openRouter: $this->untouched());

        $this->expectException(ApiException::class);
        iterator_to_array($router->generateMessage(new Model('openrouter/x-ai/grok-4.7'), $this->createMock(MessageEntity::class)), false);
    }

    public function testAStopByTheUserIsNotSentElsewhere(): void
    {
        $router = $this->router(claude: $this->failing([], new GenerationCancelledException()), openRouter: $this->untouched());

        $this->expectException(GenerationCancelledException::class);
        iterator_to_array($router->generateMessage(new Model('openrouter/anthropic/claude-haiku-5.5'), $this->createMock(MessageEntity::class)), false);
    }

    public function testWithoutAKeyOpenRouterKeepsEverything(): void
    {
        $openRouter = $this->createMock(OpenRouter::class);
        $openRouter->method('supportsModel')->willReturn(true);
        $off = new MessageService(new TextTransport($this->createMock(ClientInterface::class), new RequestFactory(), new StreamFactory(), '', '1'), $openRouter, $this->createMock(ClaudeMessageService::class), $this->createMock(GptMessageService::class), $this->createMock(GrokMessageService::class));
        self::assertFalse($off->supportsModel(new Model('openrouter/anthropic/claude-opus-5.5')));

        self::assertTrue($this->router()->supportsModel(new Model('openrouter/anthropic/claude-opus-5.5')));
        self::assertFalse($this->router()->supportsModel(new Model('openrouter/openai/gpt-6-luna')));
    }

    private function router(?object $claude = null, ?object $gpt = null, ?object $grok = null, ?Generator $openRouter = null): MessageService
    {
        $or = $this->createMock(OpenRouter::class);
        $or->method('supportsModel')->willReturn(true);
        if ($openRouter !== null) {
            $or->method('generateMessage')->willReturn($openRouter);
        }
        $service = function (string $class, ?Generator $gen) {
            $mock = $this->createMock($class);
            if ($gen !== null) {
                $mock->method('generateMessage')->willReturn($gen);
            }
            return $mock;
        };

        return new MessageService(
            new TextTransport($this->createMock(ClientInterface::class), new RequestFactory(), new StreamFactory(), 'kie-key', '1'),
            $or,
            $service(ClaudeMessageService::class, $claude),
            $service(GptMessageService::class, $gpt),
            $service(GrokMessageService::class, $grok),
        );
    }

    private function turn(array $parts, mixed $return): Generator
    {
        return (function () use ($parts, $return) {
            yield from $parts;
            return $return;
        })();
    }

    private function failing(array $before, \Throwable $error): Generator
    {
        return (function () use ($before, $error) {
            yield from $before;
            throw $error;
        })();
    }

    private function untouched(): Generator
    {
        return (function () {
            self::fail('OpenRouter must not be asked');
            yield;
        })();
    }

    private function json(array $data): Response
    {
        $response = new Response('php://memory', 200, ['Content-Type' => 'application/json']);
        $response->getBody()->write(json_encode($data));
        $response->getBody()->rewind();

        return $response;
    }

    private function transport(callable $answer): TextTransport
    {
        $client = $this->createMock(ClientInterface::class);
        $client->method('sendRequest')->willReturnCallback($answer);

        return new TextTransport($client, new RequestFactory(), new StreamFactory(), 'kie-key', '1');
    }

    public function testTheSwitchOffKeepsTheKeyButSendsNothingToKie(): void
    {
        $http = $this->createMock(ClientInterface::class);
        foreach (['0', null, ''] as $off) {
            self::assertFalse((new TextTransport($http, new RequestFactory(), new StreamFactory(), 'kie-key', $off))->isConfigured());
            self::assertFalse((new \Ai\Infrastructure\Services\Kie\Client($http, new RequestFactory(), new StreamFactory(), 'kie-key', $off))->isConfigured());
        }
        self::assertTrue((new TextTransport($http, new RequestFactory(), new StreamFactory(), 'kie-key', '1'))->isConfigured());
        self::assertTrue((new \Ai\Infrastructure\Services\Kie\Client($http, new RequestFactory(), new StreamFactory(), 'kie-key', '1'))->isConfigured());
    }
}
