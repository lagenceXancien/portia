<?php

declare(strict_types=1);

namespace Microsoft\Application\TreeImport;

use InvalidArgumentException;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

/**
 * Reads the JSON file of a validated tree:
 *
 *   { "site": "...", "drive": "...", "folders": [
 *       { "name": "Orange", "type": "client", "sharepoint_path": "/Clients/Orange",
 *         "children": [ { "name": "Tabaski 2026", "sharepoint_path": "/Clients/Orange/Tabaski 2026" } ] } ] }
 *
 * The first level is made of clients, everything below is a project; the
 * type may be left out, and a wrong one is refused. Two folders of the
 * same parent cannot share a name, two folders cannot map the same
 * SharePoint path.
 */
final class TreeDefinitionReader
{
    private const MAX_NAME = 255;

    /** @var array<string, array{0: string, 1: string}> Lowercase SharePoint path to the folder name and the path as written */
    private array $paths = [];

    /** @throws InvalidArgumentException when the file is not a usable tree */
    public function read(string $path): TreeDefinition
    {
        if (!is_file($path)) {
            throw new InvalidArgumentException('The tree file does not exist: ' . $path);
        }
        $data = json_decode((string) file_get_contents($path), true);
        if (!is_array($data) || !is_array($data['folders'] ?? null) || $data['folders'] === []) {
            throw new InvalidArgumentException('The tree file must hold an object with a non-empty "folders" list.');
        }
        $this->paths = [];
        $folders = [];
        $names = [];
        foreach ($data['folders'] as $index => $raw) {
            $node = $this->node($raw, 1, (string) $index);
            $this->assertUniqueName($names, $node, '');
            $folders[] = $node;
        }

        return new TreeDefinition(
            trim((string) ($data['site'] ?? '')),
            trim((string) ($data['drive'] ?? '')),
            $folders,
        );
    }

    private function node(mixed $raw, int $level, string $position): TreeNode
    {
        if (!is_array($raw)) {
            throw new InvalidArgumentException('Folder ' . $position . ' is not an object.');
        }
        $name = trim((string) ($raw['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > self::MAX_NAME) {
            throw new InvalidArgumentException('Folder ' . $position . ' needs a name of 1 to 255 characters.');
        }
        $type = $this->type($raw['type'] ?? null, $level, $name);
        $sharePointPath = $this->sharePointPath($raw['sharepoint_path'] ?? null, $name);

        $children = [];
        $names = [];
        foreach (is_array($raw['children'] ?? null) ? $raw['children'] : [] as $index => $child) {
            $node = $this->node($child, $level + 1, $name . ' > ' . $index);
            $this->assertUniqueName($names, $node, $name);
            $children[] = $node;
        }

        return new TreeNode($name, $type, $sharePointPath, $children);
    }

    private function type(mixed $raw, int $level, string $name): WorkFolderType
    {
        $expected = $level === 1 ? WorkFolderType::CLIENT : WorkFolderType::PROJECT;
        if ($raw === null || $raw === '') {
            return $expected;
        }
        $type = match (strtolower(trim((string) $raw))) {
            'client' => WorkFolderType::CLIENT,
            'project' => WorkFolderType::PROJECT,
            default => null,
        };
        if ($type !== $expected) {
            throw new InvalidArgumentException(sprintf(
                'Folder "%s" must be of type "%s": only the first level holds clients, everything below is a project.',
                $name,
                $expected->value,
            ));
        }

        return $type;
    }

    private function sharePointPath(mixed $raw, string $name): string
    {
        $path = '/' . trim(str_replace('\\', '/', trim((string) $raw)), '/');
        $path = (string) preg_replace('#/{2,}#', '/', $path);
        if ($path === '/' || str_contains($path, '/../') || str_ends_with($path, '/..')) {
            throw new InvalidArgumentException(
                sprintf('Folder "%s" needs a SharePoint path below the library root.', $name),
            );
        }
        $key = mb_strtolower($path);
        if (isset($this->paths[$key])) {
            throw new InvalidArgumentException(sprintf(
                'Folders "%s" and "%s" map the same SharePoint path %s.',
                $this->paths[$key][0],
                $name,
                $this->paths[$key][1],
            ));
        }
        $this->paths[$key] = [$name, $path];

        return $path;
    }

    /** @param array<string, true> $names */
    private function assertUniqueName(array &$names, TreeNode $node, string $parent): void
    {
        $key = mb_strtolower($node->name);
        if (isset($names[$key])) {
            throw new InvalidArgumentException(sprintf(
                'Two folders named "%s" under %s: names are matched without case.',
                $node->name,
                $parent !== '' ? '"' . $parent . '"' : 'the root',
            ));
        }
        $names[$key] = true;
    }
}
