<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Entities\WebIngestionJobEntity;
use Ai\Domain\Repositories\WebIngestionJobRepositoryInterface;
use Doctrine\ORM\EntityManagerInterface;
use Throwable;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;

/**
 * Persists the crawl job and its reservation in one database transaction.
 */
final class WebIngestionCrawlAdmissionService
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private WebIngestionJobRepositoryInterface $jobs,
        private WebIngestionCrawlRequestService $requests,
        private WebIngestionCrawlLaunchService $launch,
    ) {
    }

    /**
     * @param array<string,mixed> $options
     */
    public function admit(
        WorkFolderEntity $folder,
        UserEntity $user,
        string $url,
        int $limit,
        array $options,
    ): WebIngestionJobEntity {
        return $this->entityManager
            ->getConnection()
            ->transactional(function () use (
                $folder,
                $user,
                $url,
                $limit,
                $options,
            ): WebIngestionJobEntity {
                $job = $this->requests->prepare(
                    $folder,
                    $user,
                    $url,
                    $limit,
                    $options,
                );
                $reservationId = $job->getCreditReservationId();
                if ($reservationId !== null) {
                    $existing = $this->jobs->ofCreditReservationId(
                        $reservationId,
                    );
                    if ($existing instanceof WebIngestionJobEntity) {
                        return $existing;
                    }
                }
                $this->jobs->add($job)->flush();

                return $job;
            });
    }

    /**
     * Admits a durable job, persists its LAUNCHING marker, then performs the
     * provider call outside the database transaction. The reservation is
     * claimed immediately before provider egress by the launch service.
     *
     * @param array<string,mixed> $options
     */
    public function admitAndLaunch(
        WorkFolderEntity $folder,
        UserEntity $user,
        string $url,
        int $limit,
        array $options,
    ): WebIngestionJobEntity {
        $job = $this->admit(
            $folder,
            $user,
            $url,
            $limit,
            $options,
        );

        if ($job->getStatus() !== WebIngestionJobEntity::STATUS_PENDING) {
            return $job;
        }
        $this->beginLaunch($job);

        try {
            $this->launch->complete($job);
            $this->jobs->flush();
            $this->launch->clear($job);
        } catch (Throwable $error) {
            $this->jobs->flush();
            // Acceptance is unknown after a transport/storage failure. Keep
            // LAUNCHING durable and return its id so the client can poll. A
            // retry may consume an already durable provider result, but an
            // executing claim without one stays fail-closed and never repeats
            // provider egress. Definitive rejections and invalid responses
            // mark the job failed and remain visible to the request handler.
            if ($this->isLaunchAcceptanceUnknown($job)) {
                return $job;
            }
            throw $error;
        }

        return $job;
    }

    private function beginLaunch(WebIngestionJobEntity $job): void
    {
        $this->entityManager
            ->getConnection()
            ->transactional(function () use ($job): void {
                $this->launch->begin($job);
                $this->jobs->flush();
            });
    }

    private function isLaunchAcceptanceUnknown(
        WebIngestionJobEntity $job,
    ): bool {
        return $job->isLaunching();
    }
}
