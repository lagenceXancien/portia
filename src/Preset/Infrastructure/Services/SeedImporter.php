<?php

declare(strict_types=1);

namespace Preset\Infrastructure\Services;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Ramsey\Uuid\Uuid;
use Shared\Infrastructure\Services\ModelRegistry;
use Throwable;

/**
 * Imports the data the app ships with -- Writer prompts, image templates, the
 * categories they file under and the model catalog -- into a running
 * installation. What is on offer is SeedCatalog's business; this writes it.
 *
 * Two things shape this.
 *
 * **Every seed row carries a fixed id.** Importing the same set twice updates
 * those rows instead of creating a second copy, so an admin can re-import
 * after an upgrade to pick up new entries without tidying up afterwards. It
 * also means "which presets came from us" is answerable by listing the ids in
 * these files, so nothing extra has to be stored on the row to mark it.
 *
 * **The writes go through DBAL, not the repositories.** Upserting on a known
 * primary key is not something the entity layer offers -- a repository would
 * insert a new row with a new id -- and the ORM has nothing to add here
 * besides a slower path through the identity map.
 *
 * The SQL stays portable: MySQL's ON DUPLICATE KEY UPDATE and SQLite's UPSERT
 * spell the same idea differently, so this reads first and then writes.
 *
 * Models are the exception to all of the above: they live in the registry
 * file, and ModelRegistry::import() adds the missing ones without touching
 * those already there.
 */
final class SeedImporter
{
    private Connection $connection;

    public function __construct(
        private EntityManagerInterface $em,
        private PresetPreviewStore $previews,
        private SeedCatalog $catalog,
        private ModelRegistry $registry,
        private SeedSourceRegistry $sources,
    ) {
        // Taken off the EntityManager rather than injected: the container has
        // no binding for DBAL's Connection on its own.
        $this->connection = $em->getConnection();
    }

    /**
     * The importable sets, each with how many entries it holds and how many of
     * them this installation already has. Sets plugins add come last.
     *
     * `bulk` is false for those: they are browsed and picked from, never
     * imported whole.
     *
     * @return array<int,array{
     *     key: string, label: string, description: string, kind: string,
     *     requires: string[], recommended: bool, total: int,
     *     unavailable: int, imported: int, bulk: bool
     * }>
     */
    public function sets(): array
    {
        $sets = array_map(
            fn(array $set) => $set + [
                'imported' => count($this->importedIds(
                    $this->catalog->set($set['key'])
                )),
                'bulk' => true,
            ],
            $this->catalog->sets()
        );

        foreach ($this->sources->all() as $source) {
            $entries = $source->entries();
            $unavailable = count(array_filter(
                $entries,
                fn(array $entry) => ($entry['available'] ?? true) === false
            ));

            $sets[] = [
                'key' => $source->key(),
                'label' => $source->label(),
                'description' => $source->description(),
                'kind' => 'source',
                'requires' => [],
                'recommended' => false,
                'total' => count($entries) - $unavailable,
                'unavailable' => $unavailable,
                'imported' => count($source->importedIds()),
                'bulk' => false,
            ];
        }

        return $sets;
    }

    /** One set, refreshed -- what an import returns so the page can update. */
    public function set(string $key): ?array
    {
        foreach ($this->sets() as $set) {
            if ($set['key'] === $key) {
                return $set;
            }
        }

        return null;
    }

    /**
     * What a set holds, each entry marked with whether it is already here.
     *
     * @return array<int,array{
     *     id: string, title: string, description: ?string, group: ?string,
     *     has_preview: bool, imported: bool
     * }>
     * @throws InvalidArgumentException on an unknown set key
     */
    public function entries(string $key): array
    {
        $source = $this->sources->get($key);

        if ($source) {
            $imported = array_flip($source->importedIds());

            return array_map(
                fn(array $entry) => $entry + [
                    'has_preview' => false,
                    'icon' => null,
                    'color' => null,
                    'mask' => null,
                    'image' => null,
                    'available' => true,
                    'requires' => null,
                    'imported' => isset($imported[$entry['id']]),
                ],
                $source->entries()
            );
        }

        $imported = array_flip($this->importedIds($this->catalog->set($key)));

        return array_map(
            fn(array $entry) => $entry + [
                'imported' => isset($imported[$entry['id']]),
            ],
            $this->catalog->entries($key)
        );
    }

    /**
     * The ids of a set's entries this installation already has.
     *
     * @return string[]
     * @throws InvalidArgumentException on an unknown set key
     */
    public function importedEntryIds(string $key): array
    {
        $source = $this->sources->get($key);

        if ($source) {
            return $source->importedIds();
        }

        return $this->importedIds($this->catalog->set($key));
    }

    /**
     * Every set in the manifest, in dependency order -- what "import
     * everything" covers. Sets plugins add are left out on purpose.
     */
    public function keys(): array
    {
        return $this->catalog->keys();
    }

    /**
     * Import one set, or the chosen entries of it.
     *
     * @param null|string[] $ids entry ids to import; null for the whole set
     * @return array{
     *     created: int, updated: int, skipped: int, unavailable: int,
     *     failed: int, error: ?string
     * }
     * @throws InvalidArgumentException on an unknown set key
     */
    public function import(string $key, ?array $ids = null): array
    {
        $source = $this->sources->get($key);

        if ($source) {
            return $source->import($ids) + [
                'created' => 0,
                'updated' => 0,
                'skipped' => 0,
                'unavailable' => 0,
                'failed' => 0,
                'error' => null,
            ];
        }

        $set = $this->catalog->set($key);
        $result = [
            'created' => 0,
            'updated' => 0,
            'skipped' => 0,
            'unavailable' => 0,
            'failed' => 0,

            // Why the first failed entry failed. Failures tend to share one
            // cause, and a bare count leaves nothing to go on.
            'error' => null,
        ];

        if ($set['kind'] === 'model') {
            return $this->registry->import($ids) + $result;
        }

        if ($set['kind'] === 'llm-server') {
            return $this->registry->importServers($ids) + $result;
        }

        $rows = $this->catalog->rows($set);

        if ($ids !== null) {
            $wanted = array_flip($ids);
            $rows = array_filter(
                $rows,
                fn(array $row) => isset($wanted[$row['id']])
            );
        }

        foreach ($rows as $row) {
            try {
                $existed = $set['kind'] === 'category'
                    ? $this->upsertCategory($row)
                    : $this->upsertPreset($row);

                $result[$existed ? 'updated' : 'created']++;
            } catch (Throwable $th) {
                // One malformed entry should not abandon the other 136.
                $result['failed']++;
                $result['error'] ??= sprintf(
                    '%s: %s',
                    $row['title'] ?? $row['id'],
                    $th->getMessage()
                );
            }
        }

        return $result;
    }

    // -- writing -------------------------------------------------------------

    /** @return bool whether the row already existed */
    private function upsertCategory(array $row): bool
    {
        $id = $this->bytes($row['id']);
        $exists = $this->exists('category', $id);

        if ($exists) {
            $this->connection->update(
                'category',
                ['title' => $row['title'], 'updated_at' => $this->now()],
                ['id' => $id],
                ['id' => ParameterType::BINARY]
            );

            return true;
        }

        $this->connection->insert('category', [
            'id' => $id,
            'title' => $row['title'],
            'created_at' => $this->now(),
        ], ['id' => ParameterType::BINARY]);

        return false;
    }

    /** @return bool whether the row already existed */
    private function upsertPreset(array $row): bool
    {
        $id = $this->bytes($row['id']);
        $exists = $this->exists('preset', $id);

        if (isset($row['category'])) {
            $this->ensureCategory($row['category']);
        }

        $data = [
            'type' => $row['type'],
            'status' => (int) ($row['status'] ?? 1),
            'title' => $row['title'],
            'description' => $row['description'] ?? null,
            'template' => $row['template'] ?? null,
            'image' => $row['image'] ?? null,
            'color' => $row['color'] ?? null,
            // Avatawork already stored a preset's recommended model in default_model.
            'default_model' => $row['model'] ?? null,
            'settings' => isset($row['settings'])
                ? json_encode($row['settings'])
                : null,

            // NOT NULL with no database default, so it has to be stated.
            // Shipped templates are unlocked: locking pins a template to one
            // model, and we cannot know which providers an installation runs.
            'is_locked' => (int) (bool) ($row['is_locked'] ?? false),
            'category_id' => isset($row['category'])
                ? $this->bytes($row['category'])
                : null,
        ];

        $types = [
            'id' => ParameterType::BINARY,
            'category_id' => ParameterType::BINARY,
        ];

        if ($exists) {
            // `position`, `is_locked` and the artwork are left alone on
            // purpose: an admin may have reordered the list, locked a
            // template or replaced a preview, and an upgrade should not
            // undo any of that.
            unset($data['is_locked']);
            $data['updated_at'] = $this->now();

            $this->connection->update(
                'preset',
                $data,
                ['id' => $id],
                $types
            );
        } else {
            $data['id'] = $id;
            $data['created_at'] = $this->now();

            // Ordered by the file, which is the order the artwork and the
            // prompts were authored in. placeBetween()'s fractional scheme is
            // for presets an admin drags around later.
            $data['position'] = $this->nextPosition();

            $this->connection->insert('preset', $data, $types);
        }

        $this->attachPreview($row['id'], $id);

        return $exists;
    }

    /**
     * Upload the artwork shipped alongside a template, if any.
     *
     * Only when the slot is empty: replacing a preview an admin uploaded, or
     * re-uploading the same bytes on every import, would both be wrong.
     */
    private function attachPreview(string $uuid, string $id): void
    {
        foreach (
            [
            'preview_file_id' => ['webp', 'png', 'jpg', 'gif'],
            'hover_file_id' => ['mp4', 'webm'],
            ] as $column => $extensions
        ) {
            $current = $this->connection->fetchOne(
                "SELECT {$column} FROM preset WHERE id = ?",
                [$id],
                [ParameterType::BINARY]
            );

            if ($current) {
                continue;
            }

            foreach ($extensions as $ext) {
                $path = $this->catalog->assetPath($uuid . '.' . $ext);

                if (!is_file($path)) {
                    continue;
                }

                try {
                    $contents = (string) file_get_contents($path);

                    $file = $column === 'hover_file_id'
                        ? $this->previews->storeMotionContents($contents, basename($path))
                        : $this->previews->storeStillContents($contents, basename($path));

                    $this->em->persist($file);
                    $this->em->flush();

                    $this->connection->update(
                        'preset',
                        [$column => $file->getId()->getValue()->getBytes()],
                        ['id' => $id],
                        [$column => ParameterType::BINARY, 'id' => ParameterType::BINARY]
                    );
                } catch (Throwable) {
                    // A missing preview leaves a plain card, which is a much
                    // smaller problem than a failed import.
                }

                break;
            }
        }
    }

    // -- helpers -------------------------------------------------------------

    private function exists(string $table, string $id): bool
    {
        return (bool) $this->connection->fetchOne(
            "SELECT 1 FROM {$table} WHERE id = ?",
            [$id],
            [ParameterType::BINARY]
        );
    }

    /**
     * The ids of a set's entries this installation already has.
     *
     * @return string[]
     */
    private function importedIds(array $set): array
    {
        $rows = $this->catalog->rows($set);

        // Models and servers know for themselves whether they are here. Only
        // available ones count, so the imported count never runs past a
        // total that leaves the unavailable out.
        if ($set['kind'] === 'model' || $set['kind'] === 'llm-server') {
            return array_column(
                array_filter(
                    $rows,
                    fn(array $row) => $row['imported'] && ($row['available'] ?? true)
                ),
                'id'
            );
        }

        if ($rows === []) {
            return [];
        }

        $table = $set['kind'] === 'category' ? 'category' : 'preset';
        $bytes = array_map(fn(string $id) => $this->bytes($id), array_column($rows, 'id'));

        try {
            // Chunked: an installation shipping thousands of seeds would
            // otherwise build a placeholder list long enough to upset the
            // driver.
            $ids = [];
            foreach (array_chunk($bytes, 500) as $chunk) {
                $placeholders = implode(',', array_fill(0, count($chunk), '?'));

                $found = $this->connection->fetchFirstColumn(
                    "SELECT id FROM {$table} WHERE id IN ({$placeholders})",
                    $chunk,
                    array_fill(0, count($chunk), ParameterType::BINARY)
                );

                foreach ($found as $id) {
                    $ids[] = Uuid::fromBytes($id)->toString();
                }
            }

            return $ids;
        } catch (Throwable) {
            // A database without the schema yet has nothing imported, which is
            // exactly what an empty list says.
            return [];
        }
    }

    /**
     * Make sure the category a preset files under exists.
     *
     * Importing a handful of Writer templates, or the Writer set without the
     * categories, would otherwise fail on the foreign key. Only inserts: a
     * category the admin has renamed stays renamed.
     */
    private function ensureCategory(string $uuid): void
    {
        if ($this->exists('category', $this->bytes($uuid))) {
            return;
        }

        $row = $this->catalog->category($uuid);

        if ($row) {
            $this->upsertCategory($row);
        }
    }

    /**
     * New presets go to the end of the list, in file order.
     *
     * Stepped the way placeBetween() places a preset after another, not by
     * counting up: `position` is DECIMAL(21, 20), which stops short of 10, so
     * +1 per row overflowed on the tenth insert. MySQL rejects that; SQLite
     * lets it through.
     *
     * An installation already near that ceiling -- one that imported with the
     * old stepping -- is scaled down first rather than asking anyone to fix
     * it by hand. Dividing every position by the same factor keeps the order.
     */
    private function nextPosition(): float
    {
        $max = (float) $this->connection->fetchOne('SELECT MAX(position) FROM preset');

        if ($max <= 0) {
            return 1.0;
        }

        if ($max * 1.001 >= 9) {
            $this->connection->executeStatement('UPDATE preset SET position = position / 10');
            $max /= 10;
        }

        return $max * 1.001;
    }

    private function bytes(string $uuid): string
    {
        return Uuid::fromString($uuid)->getBytes();
    }

    private function now(): string
    {
        return (new \DateTimeImmutable())->format('Y-m-d H:i:s');
    }
}
