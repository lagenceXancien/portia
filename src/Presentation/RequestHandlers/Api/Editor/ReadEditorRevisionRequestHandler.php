<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Editor;

use Ai\Application\Services\EditorDocumentRevisionService;
use Ai\Domain\Entities\EditorDocumentRevisionEntity;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Presentation\Services\EditorAssetAccess;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;

/**
 * A version and the one before it (e20), so the page shows what it changed:
 * both as this person may see them, a media they cannot read held back.
 */
#[Route(path: '/[uuid:id]/revisions/[uuid:revisionId]', method: RequestMethod::GET)]
final class ReadEditorRevisionRequestHandler extends EditorApi implements RequestHandlerInterface
{
    public function __construct(
        private LibraryItemAccessControl $accessControl,
        private Dispatcher $dispatcher,
        private EntityManagerInterface $em,
        private EditorAssetAccess $assets,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $document = $this->document($request, $this->dispatcher, $this->accessControl, Permission::LIBRARY_ITEM_READ);
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);

        $revision = $this->em->getRepository(EditorDocumentRevisionEntity::class)
            ->find(new Id((string) $request->getAttribute('revisionId')));
        if (!$revision instanceof EditorDocumentRevisionEntity || !$revision->getDocument()->getId()->equals($document->getId())) {
            throw new NotFoundException(param: 'revisionId');
        }

        $previous = (new EditorDocumentRevisionService($this->em))->versions($document)
            ->andWhere('r.createdAt < :at OR (r.createdAt = :at AND r.id.value < :id)')
            ->setParameter('at', $revision->getCreatedAt())
            ->setParameter('id', $revision->getId()->getValue()->getBytes(), Types::BINARY)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        $shown = fn (EditorDocumentRevisionEntity $version): array => $this->assets
            ->forViewer(EditorDocumentRevisionService::shown($version), $user, $document)[0];

        return new JsonResponse([
            'id' => (string) $revision->getId(),
            'version' => $revision->getVersion(),
            'title' => $revision->getTitle(),
            'value' => $shown($revision),
            'previous' => $previous instanceof EditorDocumentRevisionEntity ? [
                'version' => $previous->getVersion(),
                'title' => $previous->getTitle(),
                'value' => $shown($previous),
            ] : null,
        ]);
    }
}
