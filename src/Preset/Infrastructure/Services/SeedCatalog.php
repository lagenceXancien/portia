<?php

declare(strict_types=1);

namespace Preset\Infrastructure\Services;

use Easy\Container\Attributes\Inject;
use InvalidArgumentException;
use RuntimeException;
use Shared\Infrastructure\Services\ModelRegistry;
use Symfony\Component\Yaml\Yaml;

/**
 * What the app ships and can import: the manifest, and the entries of each
 * set in it.
 *
 * Kept apart from SeedImporter because nothing here touches the database.
 * The installer asks what is on offer before it has written the database
 * credentials, when there is no connection to build an importer around.
 *
 * Most sets are YAML files under data/seeds. The `model` and `llm-server`
 * kinds are the exception: their entries come from the model registry's
 * import catalogs.
 *
 * Some entries can be listed but not imported yet -- a model on a server
 * the registry does not have. They carry `available: false`, are left out of
 * a set's total, and say what they need in `requires`.
 */
final class SeedCatalog
{
    /** The still on a template card, in the order they are looked for. */
    private const PREVIEW_EXTENSIONS = ['webp', 'png', 'jpg', 'gif'];

    public const PREVIEW_MIME = [
        'webp' => 'image/webp',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'gif' => 'image/gif',
    ];

    public function __construct(
        private ModelRegistry $registry,

        #[Inject('config.dirs.root')]
        private string $root,
    ) {}

    /**
     * @return array<int,array{
     *     key: string, label: string, description: string, kind: string,
     *     requires: string[], recommended: bool, total: int,
     *     unavailable: int
     * }>
     */
    public function sets(): array
    {
        $sets = [];

        foreach ($this->manifest() as $set) {
            $rows = $this->rows($set);
            $unavailable = count(array_filter(
                $rows,
                fn(array $row) => ($row['available'] ?? true) === false
            ));

            $sets[] = [
                'key' => $set['key'],
                'label' => $set['label'],
                'description' => $set['description'] ?? '',
                'kind' => $set['kind'],
                'requires' => $set['requires'] ?? [],
                'recommended' => (bool) ($set['recommended'] ?? false),
                'total' => count($rows) - $unavailable,
                'unavailable' => $unavailable,
            ];
        }

        return $sets;
    }

    /**
     * One set as the manifest spells it.
     *
     * @throws InvalidArgumentException on an unknown set key
     */
    public function set(string $key): array
    {
        foreach ($this->manifest() as $set) {
            if ($set['key'] === $key) {
                return $set;
            }
        }

        throw new InvalidArgumentException('Unknown seed set: ' . $key);
    }

    /** Every set in the manifest, in dependency order. */
    public function keys(): array
    {
        return array_column($this->manifest(), 'key');
    }

    /**
     * The entries of a set, shaped for listing rather than importing.
     *
     * @return array<int,array{
     *     id: string, title: string, description: ?string, group: ?string,
     *     has_preview: bool, icon: ?string, color: ?string,
     *     mask: ?string, available: bool,
     *     requires: null|array{type: string, name: string}
     * }>
     * @throws InvalidArgumentException on an unknown set key
     */
    public function entries(string $key): array
    {
        $set = $this->set($key);

        if ($set['kind'] === 'model') {
            return array_map(fn(array $model) => [
                'id' => $model['id'],
                'title' => $model['name'],
                'description' => $model['description'],
                'group' => $model['service_name'],
                'has_preview' => false,
                'icon' => null,
                'color' => null,
                'mask' => $model['icon'],
                'available' => $model['available'],
                'requires' => $model['requires'],
            ], $this->registry->importable());
        }

        if ($set['kind'] === 'llm-server') {
            return array_map(fn(array $server) => [
                'id' => $server['id'],
                'title' => $server['name'],
                'description' => $server['description'],
                'group' => null,
                'has_preview' => false,
                'icon' => null,
                'color' => null,
                'mask' => $server['icon'],
                'available' => true,
                'requires' => null,
            ], $this->registry->importableServers());
        }

        $categories = $set['kind'] === 'preset' ? $this->categoryTitles() : [];

        return array_map(fn(array $row) => [
            'id' => $row['id'],
            'title' => (string) ($row['title'] ?? $row['id']),
            'description' => $row['description'] ?? null,
            'group' => isset($row['category'])
                ? ($categories[$row['category']] ?? null)
                : null,
            'has_preview' => $set['kind'] === 'preset'
                && $this->previewPath($row['id']) !== null,
            // What a Writer template shows in place of artwork.
            'icon' => $row['image'] ?? null,
            'color' => $row['color'] ?? null,
            'mask' => null,
            'available' => true,
            'requires' => null,
        ], $this->rows($set));
    }

    /**
     * The rows of a set, as they are imported.
     *
     * For the `model` and `llm-server` kinds these are the registry's
     * importable models and servers, which carry an `id` like every other row.
     */
    public function rows(array $set): array
    {
        if ($set['kind'] === 'model') {
            return $this->registry->importable();
        }

        if ($set['kind'] === 'llm-server') {
            return $this->registry->importableServers();
        }

        $path = $this->path($set['file']);
        $rows = is_file($path) ? (Yaml::parseFile($path) ?: []) : [];

        // Two rows sharing an id would silently collapse into one on import:
        // the second upserts over the first, and the set quietly ships fewer
        // entries than it lists. Loud is better.
        $ids = array_column($rows, 'id');
        $duplicates = array_keys(array_filter(
            array_count_values($ids),
            fn(int $count) => $count > 1
        ));

        if ($duplicates) {
            throw new RuntimeException(sprintf(
                'Duplicate seed id(s) in %s: %s',
                $set['file'],
                implode(', ', $duplicates)
            ));
        }

        if (count($ids) !== count($rows)) {
            throw new RuntimeException(
                'Every seed entry needs an id: ' . $set['file']
            );
        }

        return $rows;
    }

    /** A category row by id, from whichever category set lists it. */
    public function category(string $id): ?array
    {
        foreach ($this->manifest() as $set) {
            if ($set['kind'] !== 'category') {
                continue;
            }

            foreach ($this->rows($set) as $row) {
                if ($row['id'] === $id) {
                    return $row;
                }
            }
        }

        return null;
    }

    /** The shipped still for a template, if there is one. */
    public function previewPath(string $id): ?string
    {
        foreach (self::PREVIEW_EXTENSIONS as $ext) {
            $path = $this->assetPath($id . '.' . $ext);

            if (is_file($path)) {
                return $path;
            }
        }

        return null;
    }

    /** Absolute path of a file shipped under data/seeds/assets. */
    public function assetPath(string $name): string
    {
        return $this->path('assets/' . ltrim($name, '/'));
    }

    private function manifest(): array
    {
        $path = $this->path('manifest.yml');

        if (!is_file($path)) {
            throw new RuntimeException('Seed manifest is missing: ' . $path);
        }

        return Yaml::parseFile($path);
    }

    /** @return array<string,string> category id => title */
    private function categoryTitles(): array
    {
        $titles = [];

        foreach ($this->manifest() as $set) {
            if ($set['kind'] !== 'category') {
                continue;
            }

            foreach ($this->rows($set) as $row) {
                $titles[$row['id']] = (string) $row['title'];
            }
        }

        return $titles;
    }

    /** Absolute, so the catalog works from any working directory. */
    private function path(string $relative): string
    {
        return $this->root . '/data/seeds/' . ltrim($relative, '/');
    }
}
