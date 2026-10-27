<?php

declare(strict_types=1);

namespace Microsoft\Application\Write;

use Microsoft\Application\Graph\DelegatedWriteContextFactory;
use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Application\SharePoint\SharePointBrowserInterface;
use Microsoft\Application\SharePoint\SharePointConnectionService;
use Microsoft\Domain\Entities\SharePointBindingEntity;
use Microsoft\Domain\Repositories\SharePointBindingRepositoryInterface;
use Microsoft\Domain\ValueObjects\SharePointWriteState;
use Throwable;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;

/**
 * A folder made in the workspace under a bound folder is made in
 * SharePoint too, and bound to it (AX Brain and SharePoint, lot 6). Best
 * effort: the workspace folder exists whatever SharePoint answers, and the
 * answer says what happened.
 */
final class SharePointFolderMirror
{
    public const BOUND = 'bound';
    public const SKIPPED = 'skipped';

    public function __construct(
        private SharePointBindingRepositoryInterface $bindings,
        private DelegatedWriteContextFactory $contexts,
        private SharePointWriteService $writes,
        private SharePointBrowserInterface $browser,
        private SharePointConnectionService $connections,
    ) {
    }

    /** @return array{state: string, reason?: string, path?: string}|null null when the parent is not bound */
    public function mirror(WorkFolderEntity $folder, UserEntity $actor): ?array
    {
        $parent = $folder->getParent();
        if ($parent === null) {
            return null;
        }
        $workspaceId = $folder->getWorkspace()->getId();
        $binding = $this->bindings->findForWorkspaceWorkFolder($workspaceId, $parent);
        if ($binding === null) {
            return null;
        }
        try {
            $context = $this->contexts->create($workspaceId, $binding, $actor);
            $itemId = $this->createOrFind($actor, $binding, $context, $folder->getName());
            if ($itemId === null) {
                return ['state' => self::SKIPPED, 'reason' => 'sharepoint_refused'];
            }
            $path = rtrim($binding->getDisplayPath(), '/') . '/' . $folder->getName();
            $this->connections->bind($actor, $folder, $binding->getDrive(), $context, $itemId, $path, false);

            return ['state' => self::BOUND, 'path' => $path];
        } catch (Throwable) {
            return ['state' => self::SKIPPED, 'reason' => 'sharepoint_refused'];
        }
    }

    /** The new SharePoint folder's id, or the existing one's when the name is already taken. */
    private function createOrFind(
        UserEntity $actor,
        SharePointBindingEntity $binding,
        GraphSecurityContext $context,
        string $name,
    ): ?string {
        $key = 'mirror-' . bin2hex(random_bytes(12));
        $operation = $this->writes->mirrorFolder($actor, $binding, $context, $name, $key);
        if ($operation->getState() === SharePointWriteState::SUCCEEDED) {
            return $operation->getResultItemId();
        }
        if ($operation->getState() !== SharePointWriteState::CONFLICT) {
            return null;
        }
        $continuation = null;
        do {
            $root = $binding->getFolderItemId();
            $page = $this->browser->children($context, $binding->getDrive(), $root, $continuation, 200);
            foreach ($page->items as $item) {
                if ($item->folder && mb_strtolower(trim($item->displayName)) === mb_strtolower(trim($name))) {
                    return $item->id;
                }
            }
            $continuation = $page->continuation;
        } while ($continuation !== null);

        return null;
    }
}
