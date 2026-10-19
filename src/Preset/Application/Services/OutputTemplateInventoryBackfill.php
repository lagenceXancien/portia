<?php

declare(strict_types=1);

namespace Preset\Application\Services;

use Doctrine\ORM\EntityManagerInterface;
use File\Infrastructure\FileService;
use Preset\Domain\Entities\PresetOutputTemplateEntity;
use Shared\Infrastructure\Documents\Templates\OutputTemplateInventory;
use Throwable;

/**
 * Reads again any template whose inventory predates the current reader.
 *
 * Analysis happens at upload, so this runs once per template per version of
 * the reader and then never again. It covers templates uploaded before the
 * inventory existed at all, and those read by a version that did not yet know
 * what to look for — a template stored before sections were understood was
 * never checked for them, and would otherwise keep that free pass forever.
 *
 * A template that cannot be read stores an empty inventory rather than staying
 * null: the alternative is fetching the same broken file from the CDN on every
 * listing, forever.
 */
class OutputTemplateInventoryBackfill
{
    public function __construct(
        private FileService $files,
        private OutputTemplateInventory $inventory,
        private EntityManagerInterface $em,
    ) {
    }

    /**
     * @param iterable<PresetOutputTemplateEntity> $templates
     */
    public function backfill(iterable $templates): void
    {
        $analysed = false;

        foreach ($templates as $template) {
            if (($template->getInventory()['version'] ?? 0) >= OutputTemplateInventory::VERSION) {
                continue;
            }

            $inventory = $this->analyze($template);

            if ($inventory !== null) {
                $template->setInventory($inventory);
                $analysed = true;
            }
        }

        if ($analysed) {
            $this->em->flush();
        }
    }

    /**
     * A file that is read and refused gets an empty inventory, so it is not
     * fetched again on every listing. One that could not be fetched at all —
     * storage down, a timeout — keeps what it had and is tried next time:
     * stored as empty, it would lose its fields for good.
     *
     * @return null|array{fields: array<int,string>, collections: array<string,array<int,string>>}
     */
    private function analyze(PresetOutputTemplateEntity $template): ?array
    {
        try {
            $contents = $this->files->getFileContents($template->getFile());
        } catch (Throwable) {
            return null;
        }

        try {
            return $this->inventory->analyze($contents, $template->getFormat());
        } catch (Throwable) {
            return OutputTemplateInventory::empty();
        }
    }
}
