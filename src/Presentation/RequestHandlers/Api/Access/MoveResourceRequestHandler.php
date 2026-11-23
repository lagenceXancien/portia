<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Access;

use Access\Application\Services\ResourceMoveService;
use Access\Domain\Services\AccessDecisionService;
use Access\Domain\Services\AccessResourceDescriptorFactory;
use Access\Domain\ValueObjects\AccessCapability;
use Access\Infrastructure\AccessResourceResolver;
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Presentation\Services\ProjectFiling;
use Presentation\Validation\ValidationException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;

#[Route(path: '/[:resource_type]/[uuid:resource_id]/move', method: RequestMethod::POST)]
final class MoveResourceRequestHandler extends AccessApi implements RequestHandlerInterface
{
    public function __construct(
        private AccessResourceResolver $resolver,
        private AccessResourceDescriptorFactory $descriptors,
        private AccessDecisionService $access,
        private ResourceMoveService $moves,
        private WorkFolderRepositoryInterface $folders,
        private ?ProjectFiling $filing = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        [$actor, $resource] = $this->accessContext(
            $request,
            $this->resolver,
            $this->descriptors,
            $this->access,
            AccessCapability::MOVE,
        );
        $payload = (array) $request->getParsedBody();
        $fingerprint = $payload['fingerprint'] ?? null;
        if (!is_string($fingerprint) || trim($fingerprint) === '') {
            throw new ValidationException('A confirmed move preview is required.', 'fingerprint');
        }

        $destination = $this->destination($payload);
        try {
            $result = $this->moves->move(
                $actor,
                $resource,
                $destination,
                $fingerprint,
            );
        } catch (\DomainException $exception) {
            throw new ValidationException(
                'The move could not be confirmed. Preview the move again.',
                'fingerprint',
                previous: $exception,
            );
        }

        // « Ranger » (lot 2): an item's link follows it, so its new project lists it and its Routines hear of it.
        if ($resource instanceof AbstractLibraryItemEntity && $actor instanceof UserEntity) {
            $this->filing?->moved($resource, $destination, $actor);
        }

        return new JsonResponse($result);
    }

    /** @param array<string,mixed> $payload */
    private function destination(array $payload): ?WorkFolderEntity
    {
        if (
            !array_key_exists('folder_id', $payload)
            || $payload['folder_id'] === null
            || $payload['folder_id'] === ''
        ) {
            return null;
        }
        if (!is_string($payload['folder_id'])) {
            throw new ValidationException('Invalid destination folder.', 'folder_id');
        }
        try {
            return $this->folders->ofId(new Id($payload['folder_id']));
        } catch (\Throwable $exception) {
            throw new NotFoundException(previous: $exception);
        }
    }
}
