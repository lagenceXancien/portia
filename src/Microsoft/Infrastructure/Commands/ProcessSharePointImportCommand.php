<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Commands;

use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Application\Import\SharePointImportService;
use Microsoft\Domain\Repositories\SharePointImportJobRepositoryInterface;
use Microsoft\Domain\ValueObjects\GraphAccessMode;
use Shared\Domain\ValueObjects\Id;
use Doctrine\ORM\EntityManagerInterface;

final class ProcessSharePointImportCommand
{
    public function __construct(
        private SharePointImportJobRepositoryInterface $jobs,
        private SharePointImportService $imports,
        private EntityManagerInterface $em,
    ) {
    }

    public function recoverInterrupted(\Microsoft\Domain\Entities\SharePointImportJobEntity $job, \DateTimeImmutable $now, \DateTimeImmutable $cutoff): bool
    {
        return $this->imports->recoverInterrupted($job, $now, $cutoff);
    }
    public function __invoke(string $jobId): void
    {
        $job = $this->jobs->findProcessable(new Id($jobId));
        if ($job === null) {
            return;
        }
        $connection = $job->getBinding()->getSite()->getConnection();
        $clientId = $connection->getServiceClientId();
        if ($clientId === null || !$connection->isActive()) {
            $this->em->wrapInTransaction(function () use ($job, $connection): void {
                $this->em->refresh($job, \Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE);
                $this->em->refresh($connection);
                if ((!$connection->isActive() || $connection->getServiceClientId() === null)
                    && in_array($job->getState(), [\Microsoft\Domain\ValueObjects\SharePointImportState::QUEUED, \Microsoft\Domain\ValueObjects\SharePointImportState::RETRY_WAIT], true)
                ) { $job->fail('SERVICE_ACCESS_UNAVAILABLE'); }
            });
            return;
        }
        $this->imports->process($job, new GraphSecurityContext(
            $job->getWorkspace()->getId(),
            $connection->getId(),
            $connection->getTenantId(),
            $clientId,
            GraphAccessMode::SERVICE,
            'import',
        ));
    }
}
