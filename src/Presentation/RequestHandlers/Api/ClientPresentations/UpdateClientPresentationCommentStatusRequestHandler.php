<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\ClientPresentations;

use ClientPresentation\Domain\Exceptions\ClientPresentationCommentNotFoundException;
use ClientPresentation\Domain\Repositories\ClientPresentationCommentRepositoryInterface;
use ClientPresentation\Domain\Repositories\ClientPresentationRecipientRepositoryInterface;
use ClientPresentation\Domain\Repositories\ClientPresentationRepositoryInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/[uuid:id]/comments/[uuid:comment_id]', method: RequestMethod::PATCH)]
class UpdateClientPresentationCommentStatusRequestHandler extends ClientPresentationsApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private ClientPresentationRepositoryInterface $presentations,
        private ClientPresentationCommentRepositoryInterface $comments,
        private ClientPresentationRecipientRepositoryInterface $recipients
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'status' => 'required|string|in:open,resolved',
        ]);

        $presentation = $this->findPresentation(
            $this->presentations,
            (string) $request->getAttribute('id'),
            $request->getAttribute(WorkspaceEntity::class),
            $request->getAttribute(UserEntity::class)
        );
        try {
            $comment = $this->comments->ofId(new Id((string) $request->getAttribute('comment_id')));
        } catch (ClientPresentationCommentNotFoundException $th) {
            throw new NotFoundException(previous: $th);
        }

        if (!$comment->getPresentation()->getId()->equals($presentation->getId())) {
            throw new NotFoundException();
        }

        $payload = (object) ($request->getParsedBody() ?: []);
        ((string) $payload->status) === 'resolved'
            ? $comment->resolve()
            : $comment->reopen();

        $this->comments->flush();

        return new JsonResponse($this->resource($presentation, $this->comments, $this->recipients));
    }
}
