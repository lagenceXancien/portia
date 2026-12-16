<?php

declare(strict_types=1);

namespace Import\Infrastructure\Adapters\ChatGpt;

use Doctrine\ORM\EntityManagerInterface;
use Import\Domain\Entities\ImportJobEntity;
use Import\Domain\Repositories\ImportJobRepositoryInterface;
use Import\Domain\ValueObjects\ImportSource;
use RuntimeException;

/**
 * Turns an import plan into an import job: the importable conversations are
 * archived in the private storage, and the job is queued for the scheduled
 * task that creates the conversations in batches.
 */
final class ChatGptImportPackager
{
    public function __construct(
        private ChatGptExportArchive $archive,
        private ImportJobRepositoryInterface $jobs,
        private EntityManagerInterface $entities,
    ) {
    }

    public function package(ChatGptImportPlan $plan): ImportJobEntity
    {
        if ($plan->importable() === []) {
            throw new RuntimeException('Nothing to import.');
        }
        $file = $this->archive->store($plan);
        $job = new ImportJobEntity($plan->workspace, $plan->user, new ImportSource(ChatGptExportReader::SOURCE), $file);
        $job->setTotalCount(count($plan->importable()));

        $this->entities->persist($file);
        $this->jobs->add($job);
        $this->entities->flush();

        return $job;
    }
}
