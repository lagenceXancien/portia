<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\xAi;

use Doctrine\ORM\EntityManagerInterface;
use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Presentation\Middlewares\ExceptionMiddleware;
use Presentation\Response\EmptyResponse;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;

#[Middleware(ExceptionMiddleware::class)]
#[Route(path: '/webhooks/xai/[uuid:id]', method: RequestMethod::PUT)]
class WebhookRequestHandler implements RequestHandlerInterface
{
    private WebhookRequestValidator $validator;
    private WebhookUploadCoordinator $uploads;

    public function __construct(
        Dispatcher $dispatcher,
        ContainerInterface $container,
        EntityManagerInterface $entityManager,
        #[Inject('option.xai.webhook_secret')]
        ?string $webhookSecret = null,
        #[Inject('config.security.provider_webhooks_enabled')]
        mixed $webhooksEnabled = null,
        ?LoggerInterface $logger = null,
    ) {
        $this->validator = new WebhookRequestValidator(
            $webhookSecret,
            $webhooksEnabled,
            $logger,
        );
        $this->uploads = new WebhookUploadCoordinator(
            $dispatcher,
            $container,
            $entityManager,
        );
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $upload = $this->validator->validate($request);
        $this->uploads->process($upload);

        return new EmptyResponse();
    }
}
