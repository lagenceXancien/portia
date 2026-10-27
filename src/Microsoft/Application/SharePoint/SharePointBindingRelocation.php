<?php

declare(strict_types=1);

namespace Microsoft\Application\SharePoint;

use Access\Application\Services\WorkFolderClosureService;
use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Domain\Entities\SharePointBindingEntity;
use Microsoft\Domain\Repositories\SharePointBindingRepositoryInterface;
use Throwable;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderPlacement;

/**
 * Where a bound folder now sits, when SharePoint moved it (AX Brain and
 * SharePoint, lot 7): under the bound folder that matches its new
 * SharePoint parent, when the workspace's placement rules allow it;
 * otherwise only the path shown changes.
 */
final class SharePointBindingRelocation
{
    public function __construct(
        private SharePointBindingRepositoryInterface $bindings,
        private SharePointBrowserInterface $browser,
        private ?WorkFolderClosureService $closure = null,
        private WorkFolderPlacement $placement = new WorkFolderPlacement(),
    ) {
    }

    /**
     * The folder's new parent path when SharePoint moved it, null when it
     * did not move; `rehomed` says whether the folder itself moved too.
     *
     * @return array{path: string, rehomed: bool}|null
     */
    public function move(
        SharePointBindingEntity $binding,
        WorkFolderEntity $folder,
        GraphSecurityContext $context,
        ?string $parentItemId,
    ): ?array {
        if ($parentItemId === null || $parentItemId === '') {
            return null;
        }
        $expected = $this->expectedParent($binding, $folder);
        if ($expected !== null && hash_equals($expected, $parentItemId)) {
            return null;
        }
        $target = $this->bindings->findActiveForDriveItem($binding->getDrive(), $parentItemId);
        if ($target !== null && $this->rehome($folder, $target)) {
            return ['path' => $target->getDisplayPath(), 'rehomed' => true];
        }
        $path = $this->pathChange($binding, $context, $parentItemId, $expected === null && $target === null);

        return $path === null ? null : ['path' => $path, 'rehomed' => false];
    }

    /** The SharePoint folder the workspace expects above this one: its parent folder's binding. */
    private function expectedParent(SharePointBindingEntity $binding, WorkFolderEntity $folder): ?string
    {
        $parent = $folder->getParent();
        if ($parent === null) {
            return null;
        }
        $workspaceId = $binding->getWorkspace()->getId();

        return $this->bindings->findForWorkspaceWorkFolder($workspaceId, $parent)?->getFolderItemId();
    }

    /** Puts the folder under the bound folder when the workspace's placement rules allow it. */
    private function rehome(WorkFolderEntity $folder, SharePointBindingEntity $target): bool
    {
        $home = $target->getWorkFolder();
        if ($home->isTrashed() || !$this->placement->allows($folder->getType(), $home->getType())) {
            return false;
        }
        $folder->setParent($home);
        $this->closure?->rebuildWorkspace($folder->getWorkspace());

        return true;
    }

    /**
     * The parent path to show when the folder stays where it is. With
     * nothing bound above it before or after, the path alone tells whether
     * it moved at all.
     */
    private function pathChange(
        SharePointBindingEntity $binding,
        GraphSecurityContext $context,
        string $parentItemId,
        bool $unbound,
    ): ?string {
        $path = $this->pathOf($binding, $context, $parentItemId);
        $previous = self::parentPath($binding->getDisplayPath());
        if ($unbound) {
            return $path === null || $path === $previous ? null : $path;
        }

        return $path ?? $previous;
    }

    /** The path of a SharePoint folder below the library root, asked to SharePoint. */
    private function pathOf(SharePointBindingEntity $binding, GraphSecurityContext $context, string $itemId): ?string
    {
        try {
            $trail = $this->browser->breadcrumbs($context, $binding->getDrive(), $itemId);
        } catch (Throwable) {
            return null;
        }
        array_shift($trail);
        $names = array_map(static fn ($item): string => $item->displayName, $trail);

        return '/' . implode('/', $names);
    }

    public static function lastSegment(string $path): string
    {
        $segments = self::segments($path);

        return $segments === [] ? '' : (string) end($segments);
    }

    public static function parentPath(string $path): string
    {
        $segments = self::segments($path);
        array_pop($segments);

        return '/' . implode('/', $segments);
    }

    /** @return list<string> */
    private static function segments(string $path): array
    {
        return array_values(array_filter(explode('/', $path), static fn (string $part): bool => $part !== ''));
    }
}
