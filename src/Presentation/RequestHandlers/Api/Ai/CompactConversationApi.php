<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Ai;

use Ai\Application\Commands\CompactConversationCommand;
use Ai\Domain\Entities\ConversationCompactionEntity;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Exceptions\MessageNotFoundException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Override;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Api\ConversationCompactionResource;
use Presentation\Response\JsonResponse;
use Presentation\Services\ChatFeatureGate;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Ramsey\Uuid\Uuid;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/[uuid:cid]/compact', method: RequestMethod::POST)]
class CompactConversationApi extends ConversationApi implements RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher,
        private LibraryItemRepositoryInterface $libraryItems,
        private ?LibraryItemAccessControl $libraryAccess = null,
        private ?ChatFeatureGate $chat = null,
    ) {
    }

    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);

        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);

        $this->chat?->assertEnabled($workspace);

        $cid = (string) $request->getAttribute('cid');
        try {
            $conversation = $this->libraryItems->ofId(new Id($cid));
        } catch (LibraryItemNotFoundException $error) {
            throw new NotFoundException(param: 'cid', previous: $error);
        }

        if (
            !$conversation instanceof ConversationEntity
            || !$conversation->getWorkspace()->getId()->equals($workspace->getId())
        ) {
            throw new NotFoundException(param: 'cid');
        }

        $this->libraryAccess?->denyUnlessGranted(
            Permission::LIBRARY_ITEM_EDIT,
            $user,
            $conversation,
        );

        $payload = (object) ($request->getParsedBody() ?? []);
        $leafId = property_exists($payload, 'leaf_message_id')
            && is_string($payload->leaf_message_id)
            && Uuid::isValid($payload->leaf_message_id)
            ? $payload->leaf_message_id
            : null;
        $model = property_exists($payload, 'model')
            && is_string($payload->model)
            && trim($payload->model) !== ''
            ? trim($payload->model)
            : null;

        try {
            /** @var ConversationCompactionEntity|null $compaction */
            $compaction = $this->dispatcher->dispatch(
                new CompactConversationCommand(
                    $workspace,
                    $user,
                    $conversation,
                    $leafId,
                    $model,
                )
            );
        } catch (MessageNotFoundException $error) {
            throw new NotFoundException(param: 'leaf_message_id', previous: $error);
        }

        if ($compaction === null) {
            return new JsonResponse([
                'status' => 'not_needed',
                'compaction' => null,
            ], StatusCode::OK);
        }

        return new JsonResponse([
            'status' => 'compacted',
            'compaction' => new ConversationCompactionResource($compaction),
        ], StatusCode::CREATED);
    }
}
