<?php

declare(strict_types=1);

namespace Microsoft\Application\Import;

use Ai\Domain\Embedding\VectorStoreInterface;
use Dataset\Application\Services\DataUnitCleanupService;
use Dataset\Domain\Entities\FileUnitEntity;
use Doctrine\ORM\EntityManagerInterface;
use Microsoft\Domain\Entities\SharePointDocumentProvenanceEntity;
use Microsoft\Domain\Entities\SharePointImportJobEntity;
use Throwable;
use WorkFolder\Domain\Entities\WorkFolderContextBlockEntity;
use WorkFolder\Domain\Repositories\WorkFolderLinkRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderLinkType;

/** Removes only derived artifacts created by the retired local SharePoint path. */
final readonly class PurgeLocalSharePointArtifactsService
{
    public function __construct(
        private EntityManagerInterface $em,
        private VectorStoreInterface $vectors,
        private WorkFolderLinkRepositoryInterface $links,
        private DataUnitCleanupService $units,
    ) {
    }

    /** @return array{blocks:int,units:int,links:int,jobs:int} */
    public function purge(bool $apply): array
    {
        /** @var list<WorkFolderContextBlockEntity> $blocks */
        $blocks = $this->em->getRepository(WorkFolderContextBlockEntity::class)->findBy([
            'sourceType' => 'sharepoint_import',
        ]);
        /** @var list<SharePointDocumentProvenanceEntity> $records */
        $records = $this->em->createQueryBuilder()
            ->select('provenance')
            ->from(SharePointDocumentProvenanceEntity::class, 'provenance')
            ->where('provenance.dataUnit IS NOT NULL')
            ->getQuery()
            ->getResult();

        $units = [];
        $links = [];
        $jobs = [];
        foreach ($records as $record) {
            $unit = $record->getDataUnit();
            if (!$unit instanceof FileUnitEntity) {
                continue;
            }
            $units[(string) $unit->getId()] = $unit;
            foreach ($this->links->filterByResource(WorkFolderLinkType::FILE, $unit->getId()) as $link) {
                $links[(string) $link->getId()] = $link;
            }
            foreach ($this->em->getRepository(SharePointImportJobEntity::class)->findBy(['dataUnit' => $unit]) as $job) {
                if ($job instanceof SharePointImportJobEntity) {
                    $jobs[(string) $job->getId()] = $job;
                }
            }
        }

        $summary = [
            'blocks' => count($blocks),
            'units' => count($units),
            'links' => count($links),
            'jobs' => count($jobs),
        ];
        if (!$apply) {
            return $summary;
        }

        foreach ($blocks as $block) {
            try {
                $this->vectors->remove($block->getId());
            } catch (Throwable) {
                // The vector may already be absent; the database copy must still be removed.
            }
            $this->em->remove($block);
        }
        foreach ($records as $record) {
            $record->detachLegacyDataUnit();
        }
        foreach ($jobs as $job) {
            $job->detachLegacyDataUnit();
        }
        foreach ($links as $link) {
            $this->links->remove($link);
        }
        $this->em->flush();
        foreach ($units as $unit) {
            $this->units->remove($unit);
        }
        $this->em->flush();

        return $summary;
    }
}
