<?php

declare(strict_types=1);

namespace Microsoft\Application\TreeImport;

use Microsoft\Application\SharePoint\SharePointWorkFolderAlreadyBoundException;
use Microsoft\Domain\Entities\SharePointBindingEntity;
use Microsoft\Domain\Repositories\SharePointBindingRepositoryInterface;
use Throwable;
use WorkFolder\Domain\Entities\WorkFolderEntity;

/**
 * Decides, for one folder, what to do with its SharePoint binding: keep the
 * one it has when it maps the same path, refuse when another binding of
 * the site already imports that path (a binding that takes its subfolders
 * covers everything below it, as the test folder « Veilles » bound to the
 * root does), otherwise bind, and sync when asked. Portia alone only
 * checks the overlap of its own folders; the paths are checked here so
 * that the dry run shows the duplicates before anything is imported.
 */
final class TreeBindingPlanner
{
    public function __construct(private SharePointBindingRepositoryInterface $bindings)
    {
    }

    /**
     * @return array{0: string, 1: string} The binding status of the line and its detail
     */
    public function plan(
        TreeNode $node,
        ?WorkFolderEntity $folder,
        SharePointTreeGatewayInterface $gateway,
        TreeImportMode $mode,
    ): array {
        $own = $this->own($folder);
        if ($own !== null) {
            return $this->samePath($own->getDisplayPath(), $node->sharePointPath)
                ? [TreeImportLine::BINDING_ALREADY, $own->includesSubfolders() ? 'binding takes its subfolders' : '']
                : [TreeImportLine::BINDING_BLOCKED, 'folder already bound to ' . $own->getDisplayPath()];
        }
        $covering = $this->covering($node->sharePointPath, $gateway->existingBindings());
        if ($covering !== null) {
            return [TreeImportLine::BINDING_BLOCKED, sprintf(
                'path already imported by the folder "%s" bound to %s%s',
                $covering->getWorkFolder()->getName(),
                $covering->getDisplayPath(),
                $covering->includesSubfolders() ? ' with its subfolders' : '',
            )];
        }
        try {
            $itemId = $gateway->folderItemId($node->sharePointPath);
        } catch (Throwable $exception) {
            return [TreeImportLine::BINDING_ERROR, $exception->getMessage()];
        }
        if ($mode === TreeImportMode::DRY_RUN || $folder === null) {
            return [TreeImportLine::BINDING_TO_BIND, ''];
        }

        return $this->bind($node, $folder, $itemId, $gateway, $mode);
    }

    private function own(?WorkFolderEntity $folder): ?SharePointBindingEntity
    {
        if ($folder === null) {
            return null;
        }

        return $this->bindings->findForWorkspaceWorkFolder($folder->getWorkspace()->getId(), $folder);
    }

    /** @return array{0: string, 1: string} */
    private function bind(
        TreeNode $node,
        WorkFolderEntity $folder,
        string $itemId,
        SharePointTreeGatewayInterface $gateway,
        TreeImportMode $mode,
    ): array {
        try {
            $binding = $gateway->bind($folder, $itemId, $node->sharePointPath);
        } catch (SharePointWorkFolderAlreadyBoundException) {
            return [TreeImportLine::BINDING_BLOCKED, 'a folder above or below it already imports these files'];
        } catch (Throwable $exception) {
            return [TreeImportLine::BINDING_ERROR, $exception->getMessage()];
        }
        if ($mode !== TreeImportMode::APPLY_AND_SYNC) {
            return [TreeImportLine::BINDING_BOUND, ''];
        }
        try {
            $source = $gateway->synchronize($binding, $node->name);

            return [TreeImportLine::BINDING_BOUND, 'source ' . $source->getState()->value];
        } catch (Throwable $exception) {
            return [TreeImportLine::BINDING_BOUND, 'bound, but the sync failed: ' . $exception->getMessage()];
        }
    }

    /** @param list<SharePointBindingEntity> $bindings */
    private function covering(string $path, array $bindings): ?SharePointBindingEntity
    {
        foreach ($bindings as $binding) {
            $bound = $binding->getDisplayPath();
            if ($this->samePath($bound, $path) || ($binding->includesSubfolders() && $this->isBelow($path, $bound))) {
                return $binding;
            }
        }

        return null;
    }

    private function samePath(string $first, string $second): bool
    {
        return $this->normalize($first) === $this->normalize($second);
    }

    private function isBelow(string $path, string $ancestor): bool
    {
        $ancestor = $this->normalize($ancestor);

        return $ancestor === '/' || str_starts_with($this->normalize($path), $ancestor . '/');
    }

    private function normalize(string $path): string
    {
        return '/' . trim(mb_strtolower($path), '/');
    }
}
