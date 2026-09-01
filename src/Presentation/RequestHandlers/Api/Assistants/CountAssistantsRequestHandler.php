<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Assistants;

use Assistant\Application\Commands\CountAssistantsCommand;
use Assistant\Domain\ValueObjects\Status;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Override;
use Presentation\Exceptions\HttpException;
use Presentation\Resources\CountResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\CommandBus\Exception\NoHandlerFoundException;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/count', method: RequestMethod::GET)]
class CountAssistantsRequestHandler extends AssistantApi implements
    RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher
    ) {
    }

    /**
     * @throws NoHandlerFoundException
     */
    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        /** @var WorkspaceEntity */
        $ws = $request->getAttribute(WorkspaceEntity::class);

        $params = (object) $request->getQueryParams();

        $cmd = new CountAssistantsCommand();
        $cmd->status = Status::ACTIVE;
        $cmd->user = $user;
        $cmd->workspace = $ws;

        $config = $ws->getSubscription()?->getPlan()->getConfig();
        if (
            $config
            && $config->assistants !== null
            && !isset($params->all)
            && !property_exists($params, 'owner')
        ) {
            $cmd->setIds(...$config->assistants);
        }

        if (property_exists($params, 'owner')) {
            if ($params->owner === 'workspace') {
                if (!$ws->getOwner()->getId()->equals($user->getId())) {
                    throw new HttpException(statusCode: StatusCode::FORBIDDEN);
                }

                $cmd->scope = null;
                $cmd->workspace = $ws;
                $cmd->user = null;
            } elseif ($params->owner === 'me') {
                $cmd->scope = null;
                $cmd->user = $user;
                $cmd->workspace = $ws;
            } elseif (!in_array($params->owner, ['me', 'workspace'], true)) {
                throw new ValidationException('Invalid owner', 'owner');
            }
        }

        if (property_exists($params, 'query') && $params->query) {
            if (!is_string($params->query)) {
                throw new ValidationException('Invalid query', 'query');
            }
            $cmd->query = $params->query;
        }

        /** @var int */
        $count = $this->dispatcher->dispatch($cmd);
        return new JsonResponse(new CountResource($count));
    }
}
