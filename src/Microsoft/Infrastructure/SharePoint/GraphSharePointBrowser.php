<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\SharePoint;

use DateTimeImmutable;
use Microsoft\Application\Graph\GraphCapability;
use Microsoft\Application\Graph\GraphClientException;
use Microsoft\Application\Graph\GraphClientInterface;
use Microsoft\Application\Graph\GraphRequest;
use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Application\SharePoint\SharePointBrowserInterface;
use Microsoft\Application\SharePoint\SharePointDrive;
use Microsoft\Application\SharePoint\SharePointItem;
use Microsoft\Application\SharePoint\SharePointPage;
use Microsoft\Application\SharePoint\SharePointUrlPolicy;
use Microsoft\Domain\Entities\SharePointDriveSelectionEntity;
use Microsoft\Domain\ValueObjects\GraphAccessMode;
use Microsoft\Domain\ValueObjects\SharePointResourceState;

final class GraphSharePointBrowser implements SharePointBrowserInterface
{
    /** The fields read for every item: enough for the lists, the live files and the sync. */
    private const ITEM_FIELDS = 'id,name,size,eTag,cTag,lastModifiedDateTime,lastModifiedBy,webUrl,'
        . 'parentReference,file,folder';

    public function __construct(private GraphClientInterface $graph, private SharePointUrlPolicy $urls)
    {
    }
    public function drives(GraphSecurityContext $context, string $siteId): array
    {
        $this->assertReadMode($context);
        $items = $this->graph->paginate($context, GraphCapability::BROWSE, new GraphRequest('GET', '/v1.0/sites/' . rawurlencode($siteId) . '/drives?$select=id,name,webUrl,driveType'), 20, 500);
        return array_map(function (array $item): SharePointDrive {
            $id = $item['id'] ?? null;
            $name = $item['name'] ?? null;
            $url = $item['webUrl'] ?? null;
            if (!is_string($id) || !is_string($name) || !is_string($url)) {
                throw new GraphClientException('SHAREPOINT_DRIVE_INVALID', 'Microsoft returned an invalid library.');
            }
            return new SharePointDrive($id, $name, $this->urls->canonicalize($url), is_string($item['driveType'] ?? null) ? $item['driveType'] : 'documentLibrary');
        }, $items);
    }
    public function root(GraphSecurityContext $context, SharePointDriveSelectionEntity $drive): SharePointItem
    {
        $this->assertReadMode($context);
        $this->assertOwnership($context, $drive);
        $payload = $this->graph->request(
            $context,
            GraphCapability::BROWSE,
            new GraphRequest(
                'GET',
                '/v1.0/drives/' . rawurlencode($drive->getDriveId())
                    . '/root?$select=' . self::ITEM_FIELDS,
            ),
        )->json();
        $item = $this->itemFromPayload($payload);
        if (!$item->folder) {
            throw new GraphClientException('SHAREPOINT_ROOT_INVALID', 'Microsoft returned an invalid library root.');
        }

        return $item;
    }
    public function children(
        GraphSecurityContext $context,
        SharePointDriveSelectionEntity $drive,
        ?string $parentItemId,
        ?string $continuation,
        int $limit = 50,
        ?string $boundaryRootItemId = null,
    ): SharePointPage {
        $this->assertReadMode($context);
        $this->assertOwnership($context, $drive);
        if ($limit < 1 || $limit > 200) {
            throw new GraphClientException('SHAREPOINT_PAGE_INVALID', 'Invalid SharePoint page size.');
        }
        $boundaryRoot = $boundaryRootItemId ?? $drive->getRootItemId();
        if ($boundaryRoot === null || $boundaryRoot === 'root') {
            // Legacy library selections may not persist an item id. Graph's
            // /root alias is a resource endpoint, not an /items/root item id.
            $boundaryRoot = $this->root($context, $drive)->id;
        }
        $parent = $parentItemId === null || $parentItemId === 'root' ? $boundaryRoot : $parentItemId;
        $this->assertItemDescendsFrom($context, $drive, $parent, $boundaryRoot);
        $target = $continuation !== null
            ? $this->decodeContinuation($continuation, $drive, $parent)
            : '/v1.0/drives/' . rawurlencode($drive->getDriveId())
                . '/items/' . rawurlencode($parent)
                . '/children?$select=' . self::ITEM_FIELDS
                . '&$top=' . $limit;
        $response = $this->graph->request($context, GraphCapability::BROWSE, new GraphRequest('GET', $target));
        $payload = $response->json();
        $values = $payload['value'] ?? null;
        if (!is_array($values) || count($values) > $limit) {
            throw new GraphClientException('SHAREPOINT_PAGE_INVALID', 'Microsoft returned an invalid page.');
        }
        $items = array_map(fn(array $value): SharePointItem => $this->itemFromPayload($value), $values);
        $next = $payload['@odata.nextLink'] ?? null;
        if ($next !== null && !is_string($next)) {
            throw new GraphClientException('SHAREPOINT_PAGE_INVALID', 'Microsoft returned an invalid continuation.');
        }
        return new SharePointPage($items, $next === null ? null : $this->encodeContinuation($next), $response->correlationId);
    }
    public function item(GraphSecurityContext $context, SharePointDriveSelectionEntity $drive, string $itemId): SharePointItem
    {
        $this->assertReadMode($context);
        $this->assertOwnership($context, $drive);
        $payload = $this->fetchItem($context, $drive, $itemId);
        $this->assertItemWithinRoot($context, $drive, $itemId, $payload);
        return $this->itemFromPayload($payload);
    }

    public function itemWithinRoot(
        GraphSecurityContext $context,
        SharePointDriveSelectionEntity $drive,
        string $itemId,
        string $rootItemId,
    ): SharePointItem {
        $this->assertReadMode($context);
        $this->assertOwnership($context, $drive);
        $payload = $this->fetchItem($context, $drive, $itemId);
        // A Graph item resolved through this drive already belongs to that drive.
        // Do not perform a parent-by-parent Graph traversal when the binding is
        // the library root: it adds avoidable network round trips before an
        // explicit import can even be queued.
        if ($drive->getRootItemId() === null || $drive->getRootItemId() === 'root'
            || hash_equals($drive->getRootItemId(), $rootItemId)
        ) {
            // A drive selection can itself be restricted to a subfolder.
            // Equality with its configured root is not proof of whole-library scope.
            if (hash_equals($this->root($context, $drive)->id, $rootItemId)) {
                return $this->itemFromPayload($payload);
            }
        }
        $this->assertItemDescendsFrom($context, $drive, $itemId, $rootItemId, $payload);
        return $this->itemFromPayload($payload);
    }

    public function breadcrumbs(
        GraphSecurityContext $context,
        SharePointDriveSelectionEntity $drive,
        string $itemId,
        ?string $boundaryRootItemId = null,
    ): array {
        $this->assertReadMode($context);
        $this->assertOwnership($context, $drive);
        $root = $boundaryRootItemId ?? $drive->getRootItemId();
        if ($root === null || $root === 'root') {
            $root = $this->root($context, $drive)->id;
        }
        if ($itemId === 'root') {
            $itemId = $root;
        }
        if ($root !== null) {
            $this->assertItemDescendsFrom($context, $drive, $itemId, $root);
        }
        $current = $itemId;
        $trail = [];
        for ($depth = 0; $depth < 64; $depth++) {
            $payload = $this->fetchItem($context, $drive, $current);
            $trail[] = $this->itemFromPayload($payload);
            if ($root !== null && hash_equals($root, $current)) {
                return array_reverse($trail);
            }
            $parent = $payload['parentReference']['id'] ?? null;
            if (!is_string($parent) || $parent === '') {
                return array_reverse($trail);
            }
            $current = $parent;
        }

        throw new GraphClientException(
            'SHAREPOINT_BREADCRUMB_INVALID',
            'SharePoint breadcrumb is unavailable.',
        );
    }

    /** @return array<string, mixed> */
    private function fetchItem(
        GraphSecurityContext $context,
        SharePointDriveSelectionEntity $drive,
        string $itemId,
    ): array {
        return $this->graph->request(
            $context,
            GraphCapability::BROWSE,
            new GraphRequest(
                'GET',
                '/v1.0/drives/' . rawurlencode($drive->getDriveId())
                    . '/items/' . rawurlencode($itemId)
                    . '?$select=' . self::ITEM_FIELDS,
            ),
        )->json();
    }

    /** @param array<string, mixed>|null $payload */
    private function assertItemWithinRoot(
        GraphSecurityContext $context,
        SharePointDriveSelectionEntity $drive,
        string $itemId,
        ?array $payload = null,
    ): void {
        $root = $drive->getRootItemId();
        if ($root === null) {
            return;
        }
        $this->assertItemDescendsFrom($context, $drive, $itemId, $root, $payload);
    }

    /** @param array<string, mixed>|null $payload */
    private function assertItemDescendsFrom(
        GraphSecurityContext $context,
        SharePointDriveSelectionEntity $drive,
        string $itemId,
        string $root,
        ?array $payload = null,
    ): void {
        if (hash_equals($root, $itemId)) {
            return;
        }

        $current = $itemId;
        $currentPayload = $payload;
        for ($depth = 0; $depth < 64; $depth++) {
            $currentPayload ??= $this->fetchItem($context, $drive, $current);
            $parent = $currentPayload['parentReference']['id'] ?? null;
            if (!is_string($parent) || $parent === '') {
                break;
            }
            if (hash_equals($root, $parent)) {
                return;
            }
            $current = $parent;
            $currentPayload = null;
        }

        throw new GraphClientException(
            'SHAREPOINT_ITEM_UNAVAILABLE',
            'SharePoint item is unavailable.',
        );
    }
    private function itemFromPayload(array $value): SharePointItem
    {
        foreach (['id','name','webUrl'] as $key) {
            if (!is_string($value[$key] ?? null)) {
                throw new GraphClientException('SHAREPOINT_ITEM_INVALID', 'Microsoft returned an invalid item.');
            }
        }
        $modified = $this->text($value['lastModifiedDateTime'] ?? null);

        return new SharePointItem(
            $value['id'],
            $value['name'],
            isset($value['folder']),
            is_numeric($value['size'] ?? null) ? (int) $value['size'] : 0,
            $this->text($value['eTag'] ?? null),
            $this->text($value['cTag'] ?? null),
            $modified === null ? null : new DateTimeImmutable($modified),
            $this->urls->canonicalize($value['webUrl']),
            $this->text($value['parentReference']['id'] ?? null),
            $this->text($value['file']['mimeType'] ?? null),
            // Who last touched it, for the live files of a folder (AX Brain and SharePoint, lot 5).
            $this->text($value['lastModifiedBy']['user']['displayName'] ?? null),
        );
    }

    private function text(mixed $raw): ?string
    {
        return is_string($raw) ? $raw : null;
    }
    private function assertOwnership(GraphSecurityContext $context, SharePointDriveSelectionEntity $drive): void
    {
        if (!$drive->getSite()->isActive()
            || !$drive->getSite()->getConnection()->isActive()
            || $drive->getState() !== SharePointResourceState::ACTIVE
            || !$drive->getWorkspace()->getId()->equals($context->workspaceId) || !$drive->getSite()->getConnection()->getId()->equals($context->connectionId) || !$drive->getSite()->getConnection()->getTenantId()->equals($context->tenantId)) {
            throw new GraphClientException('SHAREPOINT_DRIVE_UNAVAILABLE', 'SharePoint library is unavailable.');
        }
    }
    private function assertReadMode(GraphSecurityContext $context): void
    {
        if (!in_array($context->mode, [GraphAccessMode::DELEGATED, GraphAccessMode::SERVICE], true)) {
            throw new GraphClientException('SHAREPOINT_READ_CONTEXT_REQUIRED', 'SharePoint read access is unavailable.');
        }
    }
    private function encodeContinuation(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
    private function decodeContinuation(
        string $value,
        SharePointDriveSelectionEntity $drive,
        string $expectedParentId,
    ): string {
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);
        if (!is_string($decoded) || $decoded === '') {
            throw new GraphClientException('SHAREPOINT_CONTINUATION_INVALID', 'Invalid SharePoint continuation.');
        }
        $path = parse_url($decoded, PHP_URL_PATH);
        $expected = '/v1.0/drives/' . $drive->getDriveId() . '/items/';
        if (!is_string($path) || !str_starts_with(rawurldecode($path), $expected)) {
            throw new GraphClientException(
                'SHAREPOINT_CONTINUATION_INVALID',
                'Invalid SharePoint continuation.',
            );
        }
        $decodedPath = rawurldecode($path);
        if (
            preg_match('#/items/([^/]+)/children$#', $decodedPath, $matches) !== 1
            || !hash_equals($expectedParentId, $matches[1])
        ) {
            throw new GraphClientException(
                'SHAREPOINT_CONTINUATION_INVALID',
                'Invalid SharePoint continuation.',
            );
        }

        return $decoded;
    }
}
