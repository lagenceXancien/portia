<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Ai\Infrastructure\Repositories\DoctrineOrm\LibraryItemRepository;
use Tests\Support\Fixtures;

/**
 * A project lists the pages filed in it by their meta (`work_folder_id`). MySQL keeps a JSON column in its own
 * spelling, a space after each colon: the LIKE written for the compact spelling found nothing, and every project
 * read « No creation yet » (seen 16/12 on the local stack, PR 3).
 */
final class LibraryItemMetaValueTest extends MySqlTestCase
{
    public function testAPageIsFoundByItsProjectAsMySqlSpellsItsMeta(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $filed = Fixtures::document($workspace, $user, 'Devis Martin');
        $filed->addMeta('work_folder_id', '01a27f9f-4dcf-71f0-af48-abba189105fe');
        $child = Fixtures::document($workspace, $user, 'Sous-projet');
        $child->addMeta('work_folder_id', '01a27f93-8a13-71e0-bb60-3ce8ff6fedad')
            ->addMeta('work_folder_parent_id', '01a27f9f-4dcf-71f0-af48-abba189105fe');
        $entityManager = $this->entityManager();
        $entityManager->persist($user);
        $entityManager->persist($filed);
        $entityManager->persist($child);
        $entityManager->flush();
        $entityManager->clear();

        $titles = [];
        $repository = new LibraryItemRepository($entityManager);
        $filtered = $repository->filterByWorkspace($workspace)
            ->filterByMetaValue('work_folder_id', '01a27f9f-4dcf-71f0-af48-abba189105fe');
        foreach ($filtered as $item) {
            $titles[] = $item->getTitle()->value;
        }

        self::assertSame(['Devis Martin'], $titles, 'its own page, not the page of a project under it');
    }
}
