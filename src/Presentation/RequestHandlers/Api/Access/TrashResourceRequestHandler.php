<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Access;

use Access\Application\Services\ResourceTrashService;
use Access\Domain\Services\AccessDecisionService;
use Access\Domain\Services\AccessResourceDescriptorFactory;
use Access\Domain\ValueObjects\AccessCapability;
use Access\Infrastructure\AccessResourceResolver;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\EmptyResponse;
use Presentation\Validation\ValidationException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Route(path: '/[:resource_type]/[uuid:resource_id]/trash', method: RequestMethod::POST)]
final class TrashResourceRequestHandler extends AccessApi implements RequestHandlerInterface
{
    public function __construct(
        private AccessResourceResolver $resolver,
        private AccessResourceDescriptorFactory $descriptors,
        private AccessDecisionService $access,
        private ResourceTrashService $trash,
        private ?\Presentation\Services\ProcessRuns $runs = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        [$actor, $resource] = $this->accessContext(
            $request,
            $this->resolver,
            $this->descriptors,
            $this->access,
            AccessCapability::TRASH,
        );
        try {
            $this->trash->trash($actor, $resource);
        } catch (\DomainException $exception) {
            throw new ValidationException(
                'This resource cannot be moved to trash.',
                'resource_id',
                previous: $exception,
            );
        }
        // A folder's runs under way wait with it (18/12), whichever door sent it to the trash.
        if ($resource instanceof \WorkFolder\Domain\Entities\WorkFolderEntity) {
            $this->runs?->pauseUnder($resource, $actor);
        }

        return new EmptyResponse();
    }
}
