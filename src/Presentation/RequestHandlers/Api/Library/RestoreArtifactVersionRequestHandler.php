<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Library;

use Ai\Application\Commands\ReadLibraryItemCommand;
use Ai\Application\Commands\RestoreArtifactVersionCommand;
use Ai\Domain\Entities\ArtifactEntity;
use Ai\Domain\Exceptions\ArtifactVersionNotFoundException;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Api\ArtifactResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;

#[Route(path: '/[uuid:id]/restore', method: RequestMethod::POST)]
class RestoreArtifactVersionRequestHandler extends LibraryApi implements
    RequestHandlerInterface
{
    public function __construct(
        private LibraryItemAccessControl $access,
        private Dispatcher $dispatcher,
        private Validator $validator,
        private ?\AgentWork\Application\DeliverableEdits $deliverableEdits = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'version' => 'required|integer',
        ]);

        $payload = (object) $request->getParsedBody();
        $user = $request->getAttribute(UserEntity::class);

        try {
            $artifact = $this->dispatcher->dispatch(new ReadLibraryItemCommand($request->getAttribute('id')));
            if (!$artifact instanceof ArtifactEntity) {
                throw new NotFoundException(param: 'id');
            }
            $this->access->denyUnlessGranted(Permission::LIBRARY_ITEM_EDIT, $user, $artifact);
            /** @var ArtifactEntity $artifact */
            $artifact = $this->dispatcher->dispatch(
                new RestoreArtifactVersionCommand($artifact, (int) $payload->version),
            );
        } catch (LibraryItemNotFoundException | ArtifactVersionNotFoundException $th) {
            throw new NotFoundException(param: 'id', previous: $th);
        }
        // An Agent's deliverable: the Library's document goes back to that version too.
        $this->deliverableEdits?->record($artifact, $user);

        // Every revision comes back, so the panel can move to the restored
        // state and keep stepping without another request.
        return new JsonResponse(new ArtifactResource($artifact, ['versions']));
    }
}
