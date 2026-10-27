<?php

declare(strict_types=1);

namespace Microsoft\Application\SharePoint;

use DateInterval;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Microsoft\Application\Graph\GraphClientException;
use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Domain\Entities\SharePointBindingEntity;
use Microsoft\Domain\Repositories\SharePointBindingRepositoryInterface;
use Microsoft\Domain\ValueObjects\GraphAccessMode;
use Microsoft\Domain\ValueObjects\SharePointResourceState;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use Throwable;

/**
 * Follows what SharePoint does to the bound folders (AX Brain and
 * SharePoint, lot 7): a folder renamed there is renamed here; a folder
 * moved under another bound folder moves here too; a folder that is gone
 * is marked so, and the owner decides. SharePoint is read with the
 * Service application, so it needs no one's session. Nothing is deleted
 * or renamed in SharePoint, ever.
 *
 * @SuppressWarnings(PHPMD.StaticAccess) the path helpers of the relocation are pure functions
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) the binding, its folder, the library and what each can say
 */
final class SharePointBindingFollower
{
    public const UNCHANGED = 'unchanged';
    public const RENAMED = 'renamed';
    public const MOVED = 'moved';
    public const RELOCATED = 'relocated';
    public const MISSING = 'missing';
    public const SKIPPED = 'skipped';

    private const MISSING_CODES = ['GRAPH_NOT_FOUND', 'SHAREPOINT_ITEM_UNAVAILABLE'];

    public function __construct(
        private SharePointBindingRepositoryInterface $bindings,
        private SharePointBrowserInterface $browser,
        private EntityManagerInterface $entities,
        private SharePointBindingRelocation $relocation,
        private ?SecurityAuditTrail $audit = null,
    ) {
    }

    /**
     * The bindings SharePoint has not been asked about for `$minimumAge`,
     * the longest-waiting first.
     *
     * @return array<string, int> How many bindings had each outcome
     */
    public function followBatch(int $limit, string $minimumAge = 'PT1H'): array
    {
        $since = (new DateTimeImmutable())->sub(new DateInterval($minimumAge));
        $counts = [];
        foreach ($this->bindings->listToFollow($since, $limit) as $binding) {
            $outcome = $this->follow($binding);
            $counts[$outcome] = ($counts[$outcome] ?? 0) + 1;
        }

        return $counts;
    }

    /** One binding: what SharePoint says about its folder, applied. */
    public function follow(SharePointBindingEntity $binding): string
    {
        $context = $this->context($binding);
        if ($context === null || $binding->getWorkFolder()->isTrashed()) {
            return $this->done($binding, self::SKIPPED);
        }
        try {
            $item = $this->browser->item($context, $binding->getDrive(), $binding->getFolderItemId());
        } catch (GraphClientException $error) {
            return $this->done($binding, $this->missing($error) ? $this->lost($binding) : self::SKIPPED);
        } catch (Throwable) {
            return $this->done($binding, self::SKIPPED);
        }
        if (!$item->folder) {
            $binding->markStale();

            return $this->done($binding, self::MISSING);
        }

        return $this->done($binding, $this->apply($binding, $context, $item));
    }

    /** The folder exists: its name and its place follow SharePoint's. */
    private function apply(
        SharePointBindingEntity $binding,
        GraphSecurityContext $context,
        SharePointItem $item,
    ): string {
        $folder = $binding->getWorkFolder();
        $previous = SharePointBindingRelocation::lastSegment($binding->getDisplayPath());
        $name = trim($item->displayName) !== '' ? trim($item->displayName) : $previous;
        $outcome = $name === $previous ? self::UNCHANGED : self::RENAMED;
        if ($outcome === self::RENAMED) {
            $folder->setName($name);
        }
        $move = $this->relocation->move($binding, $folder, $context, $item->parentId);
        if ($move !== null) {
            $outcome = $move['rehomed'] ? self::MOVED : self::RELOCATED;
        }
        $parentPath = $move['path'] ?? SharePointBindingRelocation::parentPath($binding->getDisplayPath());
        $path = rtrim($parentPath, '/') . '/' . $name;
        if ($path !== $binding->getDisplayPath()) {
            $binding->relocate($path);
        }

        return $outcome;
    }

    private function missing(GraphClientException $error): bool
    {
        return $error->httpStatus === 404 || in_array($error->publicCode, self::MISSING_CODES, true);
    }

    private function lost(SharePointBindingEntity $binding): string
    {
        $binding->markDeleted();

        return self::MISSING;
    }

    private function context(SharePointBindingEntity $binding): ?GraphSecurityContext
    {
        $site = $binding->getSite();
        $connection = $site->getConnection();
        $clientId = $connection->getServiceClientId();
        $driveActive = $binding->getDrive()->getState() === SharePointResourceState::ACTIVE;
        if ($clientId === null || !$connection->isActive() || !$site->isActive() || !$driveActive) {
            return null;
        }

        return new GraphSecurityContext(
            $binding->getWorkspace()->getId(),
            $connection->getId(),
            $connection->getTenantId(),
            $clientId,
            GraphAccessMode::SERVICE,
            'binding_follow',
        );
    }

    private function done(SharePointBindingEntity $binding, string $outcome): string
    {
        $binding->recordFollow();
        $this->entities->flush();
        if ($outcome !== self::UNCHANGED && $outcome !== self::SKIPPED) {
            $this->audit?->recordBestEffort(
                'microsoft.sharepoint.binding_' . $outcome,
                'success',
                'system',
                null,
                'sharepoint_binding',
                (string) $binding->getId(),
                (string) $binding->getWorkspace()->getId(),
                ['path' => $binding->getDisplayPath()],
            );
        }

        return $outcome;
    }
}
