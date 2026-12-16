<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Microsoft;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Microsoft\Application\Write\SharePointFilingDestinations;
use Microsoft\Domain\Entities\SharePointDriveSelectionEntity;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkFolderAccessControl;
use Presentation\AccessControls\WorkspaceKnowledgeAccessControl;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use Throwable;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;

/**
 * « Ranger dans SharePoint » (24/11): the libraries this person can file
 * into, whether their Microsoft account is linked, and the default folder
 * of the Projet the item belongs to (?work_folder_id=).
 */
#[Route(path: '/filing', method: RequestMethod::GET)]
final class ReadFilingDestinationsRequestHandler extends MicrosoftWorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceKnowledgeAccessControl $knowledge,
        private WorkFolderAccessControl $folders,
        private WorkFolderRepositoryInterface $workFolders,
        private SharePointFilingDestinations $destinations,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $actor */
        $actor = $request->getAttribute(UserEntity::class);
        $workspace = $this->knowledge->getGrantedWorkspace(
            Permission::WORKSPACE_READ,
            $actor,
            (string) $request->getAttribute('workspace_id'),
        );
        $found = $this->destinations->libraries($workspace, $actor);
        $default = null;
        $folderId = $request->getQueryParams()['work_folder_id'] ?? null;
        if (is_string($folderId) && $folderId !== '') {
            try {
                $folder = $this->workFolders->ofId(new Id($folderId));
            } catch (Throwable) {
                $folder = null;
            }
            if (
                $folder !== null
                && $folder->getWorkspace()->getId()->equals($workspace->getId())
                && $this->folders->isGranted(Permission::WORK_FOLDER_READ, $actor, $folder)
            ) {
                $saved = $this->destinations->defaultFor($folder);
                $usable = array_filter(
                    $found['libraries'],
                    static fn (SharePointDriveSelectionEntity $drive): bool => $saved !== null
                        && $drive->getId()->equals($saved->getDrive()->getId()),
                );
                if ($saved !== null && $usable !== []) {
                    $default = [
                        'drive_id' => (string) $saved->getDrive()->getId(),
                        'folder_item_id' => $saved->getFolderItemId(),
                        'display_path' => $saved->getDisplayPath(),
                        'project_id' => (string) $saved->getWorkFolder()->getId(),
                    ];
                }
            }
        }

        return new JsonResponse([
            'linked' => $found['linked'],
            'libraries' => array_map(static fn (SharePointDriveSelectionEntity $drive): array => [
                'id' => (string) $drive->getId(),
                'name' => $drive->getDisplayName(),
                'site' => basename((string) parse_url($drive->getSite()->getWebUrl(), PHP_URL_PATH)) ?: $drive->getSite()->getHostname(),
            ], $found['libraries']),
            'default' => $default,
        ], headers: ['Cache-Control' => 'no-store']);
    }
}
