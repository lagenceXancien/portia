<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders;

use Access\Domain\ValueObjects\AccessPolicyMode;
use Access\Domain\ValueObjects\ResourceType;
use Access\Infrastructure\AccessQueryScope;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Ramsey\Uuid\Uuid;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Every folder the viewer can read, with its path, in one answer: the
 * "Inside folder" and "Move to" pickers list them all, however many.
 */
#[Route(path: '/paths', method: RequestMethod::GET)]
final class ListWorkFolderPathsRequestHandler extends WorkFoldersApi implements RequestHandlerInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private ?AccessQueryScope $accessScope = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        $this->denyUnlessWorkFolderGranted(Permission::WORK_FOLDER_READ, $request, $workspace);

        $rows = $this->em->getConnection()->fetchAllAssociative(
            'SELECT id, parent_id, name, type FROM work_folder'
            . ' WHERE workspace_id = :workspace AND deleted_at IS NULL',
            ['workspace' => $workspace->getId()->getValue()->getBytes()],
        );
        $folders = [];
        foreach ($rows as $row) {
            $id = Uuid::fromBytes((string) $row['id'])->toString();
            $folders[$id] = [
                'id' => $id,
                'parent' => $row['parent_id'] === null ? null : Uuid::fromBytes((string) $row['parent_id'])->toString(),
                'name' => (string) $row['name'],
                'type' => (string) $row['type'],
            ];
        }

        $readable = null;
        $user = $request->getAttribute(UserEntity::class);
        $enforced = AccessPolicyMode::current() === AccessPolicyMode::ENFORCE;
        if ($enforced && $this->accessScope !== null && $user instanceof UserEntity) {
            $readable = array_flip(array_map(
                static fn($id): string => (string) $id,
                $this->accessScope->ids(ResourceType::WORK_FOLDER, $user, $workspace),
            ));
        }

        $data = [];
        foreach ($folders as $id => $folder) {
            if ($readable !== null && !isset($readable[$id])) {
                continue;
            }
            // The readable end of the path, as WorkFolderResource gives it: a
            // folder the viewer cannot read hides itself and what is above it.
            $names = [];
            $ancestorIds = [];
            $seen = [$id => true];
            $up = $folder['parent'];
            while ($up !== null && isset($folders[$up]) && !isset($seen[$up])) {
                $seen[$up] = true;
                if ($readable !== null && !isset($readable[$up])) {
                    break;
                }
                array_unshift($names, $folders[$up]['name']);
                array_unshift($ancestorIds, $up);
                $up = $folders[$up]['parent'];
            }
            $data[] = [
                'id' => $id,
                'name' => $folder['name'],
                'type' => $folder['type'],
                'path' => implode(' / ', [...$names, $folder['name']]),
                'ancestor_ids' => $ancestorIds,
            ];
        }
        usort($data, static fn(array $a, array $b): int => strcasecmp($a['path'], $b['path']));

        return new JsonResponse(['object' => 'list', 'data' => $data]);
    }
}
