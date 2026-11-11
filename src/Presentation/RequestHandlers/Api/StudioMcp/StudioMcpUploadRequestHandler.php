<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\StudioMcp;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Middlewares\ExceptionMiddleware;
use Presentation\RequestHandlers\Api\Library\CreateImageRequestHandler;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Throwable;
use User\Application\Commands\ReadUserCommand;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Status;
use Workspace\Application\Commands\ReadWorkspaceCommand;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Where an MCP client posts a local file (`curl -F file=@…`) with the ticket `upload_file` gave it.
 * No session and no API key: the ticket is the whole permission (see {@see UploadTicket}). The file
 * then goes through the library's own upload handler, with its checks.
 */
#[Route(path: '/api/mcp/upload/[:ticket]', method: RequestMethod::POST)]
class StudioMcpUploadRequestHandler implements RequestHandlerInterface
{
    private const VIDEO = ['mp4', 'mov', 'webm', 'm4v', 'avi', 'mkv'];

    public function __construct(
        private Dispatcher $dispatcher,
        private CreateImageRequestHandler $uploads,
        private ExceptionMiddleware $errors,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $claims = UploadTicket::verify((string) $request->getAttribute('ticket'));
        try {
            $user = $claims ? $this->dispatcher->dispatch(new ReadUserCommand($claims['user'])) : null;
            $workspace = $claims ? $this->dispatcher->dispatch(new ReadWorkspaceCommand($claims['workspace'])) : null;
        } catch (Throwable) {
            $user = $workspace = null;
        }
        // Who left the workspace or was suspended since the ticket was issued uploads nothing.
        if (
            !$user instanceof UserEntity || !$workspace instanceof WorkspaceEntity
            || $user->getStatus() !== Status::ACTIVE || !$workspace->hasUser($user)
        ) {
            return new JsonResponse(['message' => 'This upload address is invalid or has expired. Ask for a new one with upload_file.'], StatusCode::UNAUTHORIZED);
        }

        $file = $request->getUploadedFiles()['file'] ?? null;
        $extension = $file instanceof UploadedFileInterface ? strtolower(pathinfo((string) $file->getClientFilename(), PATHINFO_EXTENSION)) : '';

        $response = $this->errors->process(
            $request
                ->withAttribute(UserEntity::class, $user)
                ->withAttribute(WorkspaceEntity::class, $workspace)
                ->withAttribute('type', in_array($extension, self::VIDEO, true) ? 'videos' : 'images'),
            $this->uploads,
        );
        $data = json_decode((string) $response->getBody(), true);

        return $response->getStatusCode() < 400 && is_array($data)
            ? new JsonResponse(StudioMcpRequestHandler::creation($data), StatusCode::CREATED)
            : $response;
    }
}
