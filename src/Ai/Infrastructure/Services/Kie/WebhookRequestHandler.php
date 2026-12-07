<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Kie;

use Ai\Application\Commands\ReadLibraryItemCommand;
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Infrastructure\Services\FalAi\QueueItemSynchronizer;
use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\HttpException;
use Presentation\Middlewares\ExceptionMiddleware;
use Presentation\Response\EmptyResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Throwable;

/**
 * kie.ai rings when a task ends. Nothing in the call is believed: it only
 * makes us read the task again from kie.ai with our own key, and only when
 * it names the task the generation is waiting on.
 */
#[Middleware(ExceptionMiddleware::class)]
#[Route(path: '/webhooks/kie/[uuid:id]', method: RequestMethod::POST)]
final class WebhookRequestHandler implements RequestHandlerInterface
{
    private const MAX_BODY_BYTES = 256 * 1024;

    public function __construct(
        private Dispatcher $dispatcher,
        private QueueItemSynchronizer $synchronizer,
        #[Inject('config.security.provider_webhooks_enabled')]
        private bool $webhooksEnabled = false,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->webhooksEnabled) {
            throw new HttpException('Provider webhooks are temporarily disabled.', StatusCode::SERVICE_UNAVAILABLE);
        }

        $contents = $request->getBody()->read(self::MAX_BODY_BYTES + 1);
        $taskId = json_decode($contents)->data->taskId ?? null;
        if (strlen($contents) > self::MAX_BODY_BYTES || !is_string($taskId) || $taskId === '') {
            throw new HttpException('Invalid request', StatusCode::BAD_REQUEST);
        }

        try {
            $item = $this->dispatcher->dispatch(new ReadLibraryItemCommand($request->getAttribute('id')));
        } catch (Throwable) {
            return new EmptyResponse(); // Nothing to wake; kie.ai must not retry.
        }

        if (
            $item instanceof AbstractLibraryItemEntity
            && is_string($item->getMeta(KieRelay::TASK))
            && hash_equals($item->getMeta(KieRelay::TASK), $taskId)
        ) {
            $this->synchronizer->sync($item);
        }

        return new EmptyResponse();
    }
}
