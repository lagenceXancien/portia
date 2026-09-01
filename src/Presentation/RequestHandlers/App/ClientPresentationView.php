<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\App;

use ClientPresentation\Domain\Exceptions\ClientPresentationNotFoundException;
use ClientPresentation\Domain\Repositories\ClientPresentationCommentRepositoryInterface;
use ClientPresentation\Domain\Repositories\ClientPresentationRecipientRepositoryInterface;
use ClientPresentation\Domain\Repositories\ClientPresentationRepositoryInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Resources\Api\ClientPresentationCommentResource;
use Presentation\Resources\Api\ClientPresentationRecipientResource;
use Presentation\Resources\Api\ClientPresentationResource;
use Presentation\Response\RedirectResponse;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/presentations/[uuid:id]', method: RequestMethod::GET)]
class ClientPresentationView extends AppView implements RequestHandlerInterface
{
    public function __construct(
        private ClientPresentationRepositoryInterface $presentations,
        private ClientPresentationCommentRepositoryInterface $comments,
        private ClientPresentationRecipientRepositoryInterface $recipients
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);

        try {
            $presentation = $this->presentations->ofId(new Id((string) $request->getAttribute('id')));
        } catch (ClientPresentationNotFoundException) {
            return new RedirectResponse('/app/work-folders');
        }

        if (
            !$presentation->getWorkspace()->getId()->equals($workspace->getId())
            || !$presentation->getUser()->getId()->equals($user->getId())
        ) {
            return new RedirectResponse('/app/work-folders');
        }

        $commentResources = [];
        foreach ($this->comments->filterByPresentation($presentation) as $comment) {
            $commentResources[] = (new ClientPresentationCommentResource($comment))->jsonSerialize();
        }

        $recipientResources = [];
        foreach ($this->recipients->filterByPresentation($presentation) as $recipient) {
            $recipientResources[] = (new ClientPresentationRecipientResource($recipient))->jsonSerialize();
        }

        return new ViewResponse('/templates/app/client-presentation.twig', [
            'presentation' => new ClientPresentationResource($presentation, $commentResources, $recipientResources),
            'active_menu' => '/app/work-folders',
        ]);
    }
}
