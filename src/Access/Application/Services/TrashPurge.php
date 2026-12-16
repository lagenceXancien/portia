<?php

declare(strict_types=1);

namespace Access\Application\Services;

use Ai\Application\CommandHandlers\DeleteLibraryItemCommandHandler;
use Ai\Application\Commands\DeleteLibraryItemCommand;
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use DateTimeImmutable;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Shared\Infrastructure\Audit\SecurityAuditTrail;

/**
 * Empties the trash of what reached its purge date, 30 days after it went in.
 *
 * Library items leave one by one through their delete command, like expired private items: a bare SQL delete drops
 * the row and leaves the item's files on the storage (a meeting's audio) and its vectors in the index (26/11). The
 * other resources keep their SQL delete.
 */
final class TrashPurge
{
    /** Library items per run: each takes its files with it. The rest waits for the next run. */
    private const ITEM_BATCH = 50;

    /** @var array<string,string> */
    private const TABLE_TYPES = [
        'assistant' => 'assistant',
        'preset' => 'preset',
        'visual_studio_project' => 'visual_studio_project',
        'voice' => 'voice',
        'data_unit' => 'data_unit',
        'client_presentation' => 'client_presentation',
    ];

    public function __construct(
        private EntityManagerInterface $em,
        private DeleteLibraryItemCommandHandler $deleteItem,
        private SecurityAuditTrail $audit,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /** @return array<string,int> What was purged, by resource type. */
    public function due(): array
    {
        $connection = $this->em->getConnection();
        $counts = $connection->transactional(function () use ($connection): array {
            $counts = ['library_item' => $this->purgeItems(
                $this->items()
                    ->where('item.purgeAt IS NOT NULL')
                    ->andWhere('item.purgeAt <= :now')
                    ->setParameter('now', new DateTimeImmutable())
                    ->setMaxResults(self::ITEM_BATCH)
                    ->getQuery()
                    ->getResult(),
            )];
            foreach (self::TABLE_TYPES as $table => $type) {
                $ids = $connection->fetchFirstColumn(
                    'SELECT id FROM ' . $table . ' WHERE purge_at IS NOT NULL AND purge_at <= CURRENT_TIMESTAMP'
                );
                foreach ($ids as $id) {
                    $this->deleteGrants($type, (string) $id);
                    $connection->delete($table, ['id' => $id], ['id' => ParameterType::BINARY]);
                }
                $counts[$type] = count($ids);
            }

            $roots = $connection->fetchFirstColumn(
                'SELECT id FROM work_folder WHERE purge_at IS NOT NULL AND purge_at <= CURRENT_TIMESTAMP'
            );
            $purgedFolders = [];
            foreach ($roots as $root) {
                $descendants = $connection->fetchFirstColumn(
                    'SELECT descendant_folder_id FROM work_folder_closure '
                    . 'WHERE ancestor_folder_id = :root ORDER BY depth DESC',
                    ['root' => $root],
                    ['root' => ParameterType::BINARY],
                );
                if ($descendants === []) {
                    $descendants = [$root];
                }
                foreach ($descendants as $folderId) {
                    $key = bin2hex((string) $folderId);
                    if (isset($purgedFolders[$key])) {
                        continue;
                    }
                    $this->purgeItems(
                        $this->items()
                            ->where('item.workFolder = :folder')
                            ->setParameter('folder', $folderId, ParameterType::BINARY)
                            ->getQuery()
                            ->getResult(),
                    );
                    foreach (
                        [
                        'visual_studio_project' => 'visual_studio_project',
                        'client_presentation' => 'client_presentation',
                        ] as $table => $type
                    ) {
                        $folderColumn = $table === 'client_presentation' ? 'folder_id' : 'work_folder_id';
                        $contained = $connection->fetchFirstColumn(
                            'SELECT id FROM ' . $table . ' WHERE ' . $folderColumn . ' = :folder',
                            ['folder' => $folderId],
                            ['folder' => ParameterType::BINARY],
                        );
                        foreach ($contained as $containedId) {
                            $this->deleteGrants($type, (string) $containedId);
                        }
                        $connection->executeStatement(
                            'DELETE FROM ' . $table . ' WHERE ' . $folderColumn . ' = :folder',
                            ['folder' => $folderId],
                            ['folder' => ParameterType::BINARY],
                        );
                    }
                    $linkIds = $connection->fetchFirstColumn(
                        'SELECT id FROM work_folder_link WHERE folder_id = :folder',
                        ['folder' => $folderId],
                        ['folder' => ParameterType::BINARY],
                    );
                    foreach ($linkIds as $linkId) {
                        $connection->delete('resource_access_grant', [
                            'origin_key' => 'work_folder_link:' . $this->uuid((string) $linkId),
                        ]);
                    }
                    $this->deleteGrants('work_folder', (string) $folderId);
                    $connection->delete('work_folder', ['id' => $folderId], ['id' => ParameterType::BINARY]);
                    $purgedFolders[$key] = true;
                }
            }
            $counts['work_folder'] = count($purgedFolders);

            return $counts;
        });

        $total = array_sum($counts);
        if ($total === 0) {
            // Every cron run asks: an empty trash leaves no trace in the audit trail.
            return $counts;
        }
        $this->audit->recordBestEffort(
            'access.trash_auto_purge',
            'success',
            'system',
            null,
            'trash',
            null,
            null,
            ['resources' => $total, 'folders' => $counts['work_folder']],
        );
        $this->logger?->info('access_trash_purge_total', [
            'metric' => 'access_trash_purge_total',
            'resources' => $total,
            'folders' => $counts['work_folder'],
        ]);

        return $counts;
    }

    private function items(): \Doctrine\ORM\QueryBuilder
    {
        return $this->em->createQueryBuilder()->select('item')->from(AbstractLibraryItemEntity::class, 'item');
    }

    /** @param list<AbstractLibraryItemEntity> $items */
    private function purgeItems(array $items): int
    {
        foreach ($items as $item) {
            $this->deleteGrants('library_item', $item->getId()->getValue()->getBytes());
            $this->deleteItem->handle(new DeleteLibraryItemCommand($item));
        }
        // Gone before their folder row: the SQL that follows must not find them.
        $this->em->flush();

        return count($items);
    }

    private function deleteGrants(string $type, string $id): void
    {
        $this->em->getConnection()->executeStatement(
            'DELETE FROM resource_access_grant WHERE resource_type = :type AND resource_id = :id',
            ['type' => $type, 'id' => $id],
            ['type' => ParameterType::STRING, 'id' => ParameterType::BINARY],
        );
    }

    private function uuid(string $bytes): string
    {
        $hex = bin2hex($bytes);
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4)
            . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20, 12);
    }
}
