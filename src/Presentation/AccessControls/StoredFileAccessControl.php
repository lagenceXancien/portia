<?php

declare(strict_types=1);

namespace Presentation\AccessControls;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Shared\Domain\ValueObjects\Id;
use Throwable;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Role;

/**
 * Decides who may read a stored file from its object key (US-072).
 *
 * A file has no owner of its own: it belongs to the library items, messages,
 * sources, presets or import jobs that reference it. It is readable by a
 * user who may read one of them. An object without any file record is
 * refused by default (C2-05); the only exception is a site asset, an image
 * written at the root of the storage by the administration (logo, cover
 * image, avatar), which is public by nature.
 */
class StoredFileAccessControl
{
    /**
     * The site assets: an image at the root of the storage, named by the
     * application (uuid and extension), without any directory. Everything
     * else without a file record (provider inputs under provider-input/,
     * storage probes under .storage-check/, forgotten uploads) stays
     * reachable with a signed URL only.
     */
    private const SITE_ASSET = '/\A[A-Za-z0-9][A-Za-z0-9._-]{0,127}\.(png|jpe?g|gif|webp|avif|ico|svg)\z/i';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private LibraryItemAccessControl $items,
        private SourceAccessControl $sources,
        private PresetAccessControl $presets,
    ) {
    }

    public function canRead(?UserEntity $user, string $objectKey): bool
    {
        $files = $this->fileIds($objectKey);
        if ($files === []) {
            return $this->isSiteAsset($objectKey);
        }

        if ($user === null) {
            return false;
        }

        if ($user->getRole() === Role::ADMIN) {
            return true;
        }

        return $this->readsLibraryItem($user, $files)
            || $this->readsSource($user, $files)
            || $this->readsPreset($user, $files)
            || $this->ownsImport($user, $files);
    }

    /**
     * Whether the file is one of the workspace's own: a library item or a
     * source of this workspace references it (C2-32). A public presentation
     * may only serve the files of the workspace that published it.
     */
    public function isOwnedByWorkspace(Id $workspace, string $objectKey): bool
    {
        $files = $this->fileIds($objectKey);
        if ($files === []) {
            return false;
        }

        $parameters = ['workspace' => $workspace->getValue()->getBytes(), 'files' => $files];
        $types = ['files' => ArrayParameterType::BINARY];
        $connection = $this->connection();

        $items = (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM library_item WHERE workspace_id = :workspace'
            . ' AND (output_file_id IN (:files) OR input_file_id IN (:files) OR cover_image_file_id IN (:files))',
            $parameters,
            $types,
        );
        $sources = (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM data_unit WHERE workspace_id = :workspace AND file_id IN (:files)',
            $parameters,
            $types,
        );

        return $items + $sources > 0;
    }

    /** Whether an object without a file record is a public site asset (C2-05). */
    public function isSiteAsset(string $objectKey): bool
    {
        return preg_match(self::SITE_ASSET, ltrim($objectKey, '/')) === 1;
    }

    /** @return list<string> Binary identifiers of the files stored under this key. */
    private function fileIds(string $objectKey): array
    {
        $key = ltrim($objectKey, '/');

        return array_map($this->bytes(...), $this->connection()->fetchFirstColumn(
            'SELECT id FROM file WHERE object_key IN (:keys)',
            ['keys' => [$key, '/' . $key]],
            ['keys' => ArrayParameterType::STRING],
        ));
    }

    /** @param list<string> $files */
    private function readsLibraryItem(UserEntity $user, array $files): bool
    {
        $items = array_merge(
            $this->references(
                'SELECT id FROM library_item WHERE output_file_id IN (:files)'
                . ' OR input_file_id IN (:files) OR cover_image_file_id IN (:files)',
                $files,
            ),
            $this->references(
                'SELECT conversation_id FROM message WHERE speech_file_id IN (:files)',
                $files,
            ),
            $this->references(
                'SELECT m.conversation_id FROM message_file mf'
                . ' INNER JOIN message m ON m.id = mf.message_id WHERE mf.file_id IN (:files)',
                $files,
            ),
        );

        return $this->grantsOne(
            $items,
            fn (string $id): bool => $this->items->isGranted(Permission::LIBRARY_ITEM_READ, $user, $id),
        );
    }

    /** @param list<string> $files */
    private function readsSource(UserEntity $user, array $files): bool
    {
        return $this->grantsOne(
            $this->references('SELECT id FROM data_unit WHERE file_id IN (:files)', $files),
            fn (string $id): bool => $this->sources->isGranted(Permission::READ, $user, $id),
        );
    }

    /** @param list<string> $files */
    private function readsPreset(UserEntity $user, array $files): bool
    {
        return $this->grantsOne(
            $this->references('SELECT preset_id FROM preset_output_template WHERE file_id IN (:files)', $files),
            fn (string $id): bool => $this->presets->isGranted(Permission::PRESET_READ, $user, $id),
        );
    }

    /** @param list<string> $files */
    private function ownsImport(UserEntity $user, array $files): bool
    {
        $owners = $this->references('SELECT user_id FROM import_job WHERE file_id IN (:files)', $files);

        return in_array((string) $user->getId()->getValue(), $owners, true);
    }

    /**
     * @param list<string> $identifiers
     * @param callable(string): bool $grants
     */
    private function grantsOne(array $identifiers, callable $grants): bool
    {
        foreach (array_unique($identifiers) as $identifier) {
            try {
                if ($grants($identifier)) {
                    return true;
                }
            } catch (Throwable) {
                // A reference that cannot be loaded grants nothing.
                continue;
            }
        }

        return false;
    }

    /**
     * @param list<string> $files
     * @return list<string> Identifiers in their text form.
     */
    private function references(string $sql, array $files): array
    {
        $rows = $this->connection()->fetchFirstColumn(
            $sql,
            ['files' => $files],
            ['files' => ArrayParameterType::BINARY],
        );

        $identifiers = [];
        foreach ($rows as $row) {
            $bytes = $this->bytes($row);
            if (strlen($bytes) === 16) {
                $identifiers[] = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
            }
        }

        return $identifiers;
    }

    private function bytes(mixed $value): string
    {
        if (is_resource($value)) {
            return (string) stream_get_contents($value);
        }

        return (string) $value;
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}
