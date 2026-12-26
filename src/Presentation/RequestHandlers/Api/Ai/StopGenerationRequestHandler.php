<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Ai;

use Ai\Application\Services\GenerationRunService;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Response\EmptyResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;

/** Stops the answer being written in a conversation, whether or not its page is still open. */
#[Route(path: '/[uuid:cid]/stop', method: RequestMethod::POST)]
class StopGenerationRequestHandler extends ConversationApi implements RequestHandlerInterface
{
    public function __construct(private LibraryItemAccessControl $access, private GenerationRunService $runs)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $conversation = (string) $request->getAttribute('cid');
        $this->access->denyUnlessGranted(Permission::LIBRARY_ITEM_EDIT, $user, $conversation);
        $this->runs->stop($conversation);

        return new EmptyResponse();
    }
}
