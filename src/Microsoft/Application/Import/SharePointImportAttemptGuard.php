<?php

declare(strict_types=1);

namespace Microsoft\Application\Import;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use DomainException;
use Microsoft\Application\Graph\GraphClientException;
use Microsoft\Domain\Entities\SharePointImportJobEntity;
use Microsoft\Domain\ValueObjects\SharePointImportState;
use Microsoft\Domain\ValueObjects\SharePointResourceState;

/** Short publication/transition lock. Callbacks must never perform network I/O. */
final readonly class SharePointImportAttemptGuard
{
    public function __construct(private EntityManagerInterface $em) {}

    public function transition(SharePointImportJobEntity $job, int $attempt, SharePointImportState $expected, callable $change): mixed
    {
        $result = $this->em->wrapInTransaction(function () use ($job, $attempt, $expected, $change): array {
            $this->em->refresh($job, LockMode::PESSIMISTIC_WRITE);
            if (!$job->isCurrentAttempt($attempt, $expected)) {
                return ['error' => 'attempt'];
            }
            $binding = $job->getBinding();
            foreach ([$binding, $binding->getSite(), $binding->getDrive(), $binding->getSite()->getConnection()] as $resource) {
                $this->em->refresh($resource);
            }
            if (!$binding->getSite()->getConnection()->isActive()
                || !$binding->getSite()->isActive()
                || $binding->getDrive()->getState() !== SharePointResourceState::ACTIVE
                || $binding->getState() !== SharePointResourceState::ACTIVE
            ) {
                return ['error' => 'access'];
            }
            $value = $change();
            $this->em->flush();
            return ['value' => $value];
        });
        // Expected cancellation/revocation must not close Doctrine's EntityManager.
        if (($result['error'] ?? null) === 'attempt') {
            throw new DomainException('SharePoint import attempt is no longer active.');
        }
        if (($result['error'] ?? null) === 'access') {
            throw new GraphClientException('SHAREPOINT_SOURCE_ACCESS_REQUIRED', 'SharePoint import target is unavailable.');
        }
        return $result['value'];
    }
}