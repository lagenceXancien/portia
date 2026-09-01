<?php

declare(strict_types=1);

namespace Preset\Application\Services;

use RuntimeException;
use Symfony\Component\Yaml\Yaml;

class SystemPresetCatalogService
{
    private ?array $legacyCatalog = null;
    private ?array $contentCatalog = null;
    private ?array $legacyTitleMap = null;
    private ?array $legacyCatalogByNormalizedTitle = null;
    private ?array $legacyTitleMapByNormalizedKey = null;

    public function getFamilies(): array
    {
        return $this->getContentCatalog()['families'] ?? [];
    }

    public function getSpecialFamily(): string
    {
        return $this->getContentCatalog()['special_family'] ?? 'Outils spéciaux de contenu';
    }

    public function getVisibleEntries(): array
    {
        $legacy = $this->getLegacyCatalogIndexedByTitle();
        $legacyNormalized = $this->getLegacyCatalogIndexedByNormalizedTitle();
        $entries = [];

        foreach ($this->getContentCatalog()['entries'] ?? [] as $entry) {
            $entry = (array) $entry;

            $source = null;
            foreach ($this->resolveLookupTitles($entry) as $lookupTitle) {
                if (isset($legacy[$lookupTitle])) {
                    $source = $legacy[$lookupTitle];
                    break;
                }

                $normalizedLookup = $this->normalizeLookupTitle($lookupTitle);
                if (isset($legacyNormalized[$normalizedLookup])) {
                    $source = $legacyNormalized[$normalizedLookup];
                    break;
                }
            }

            if (!$source && !isset($entry['template'])) {
                throw new RuntimeException(sprintf(
                    'Catalog entry "%s" is missing a source preset and an inline template.',
                    $entry['title'] ?? $entry['source_title'] ?? 'unknown'
                ));
            }

            $preset = [
                'type' => $source['type'] ?? 'completion',
                'status' => 1,
                'category' => $entry['family'],
                'title' => $entry['title'] ?? $source['title'] ?? '',
                'description' => $entry['description'] ?? $source['description'] ?? '',
                'color' => $entry['color'] ?? $source['color'] ?? '#111827',
                'image' => $entry['image'] ?? $source['image'] ?? 'sparkles',
                'template' => $entry['template'] ?? $source['template'] ?? '',
                'source_title' => $entry['source_title'] ?? null,
                'aliases' => array_values(array_filter(array_unique(array_merge(
                    isset($entry['source_title']) ? [$entry['source_title']] : [],
                    isset($entry['aliases']) && is_array($entry['aliases']) ? $entry['aliases'] : [],
                    isset($entry['title']) ? [$entry['title']] : []
                )))),
                'kind' => $entry['family'] === $this->getSpecialFamily() ? 'special' : 'core',
            ];

            $entries[] = $preset;
        }

        return $entries;
    }

    private function getLegacyCatalogIndexedByTitle(): array
    {
        $legacy = [];

        foreach ($this->getLegacyCatalog() as $preset) {
            $legacy[$preset['title']] = $preset;
        }

        return $legacy;
    }

    private function getLegacyCatalogIndexedByNormalizedTitle(): array
    {
        if ($this->legacyCatalogByNormalizedTitle !== null) {
            return $this->legacyCatalogByNormalizedTitle;
        }

        $legacy = [];
        foreach ($this->getLegacyCatalog() as $preset) {
            $legacy[$this->normalizeLookupTitle((string) ($preset['title'] ?? ''))] = $preset;
        }

        $this->legacyCatalogByNormalizedTitle = $legacy;
        return $this->legacyCatalogByNormalizedTitle;
    }

    private function resolveLookupTitles(array $entry): array
    {
        $titles = array_values(array_filter(array_unique(array_merge(
            isset($entry['source_title']) ? [$entry['source_title']] : [],
            isset($entry['aliases']) && is_array($entry['aliases']) ? $entry['aliases'] : [],
            isset($entry['title']) ? [$entry['title']] : []
        ))));

        $mappedTitles = [];
        foreach ($titles as $title) {
            $mappedTitle = $this->translateToLegacyTitle($title);
            if ($mappedTitle !== null) {
                $mappedTitles[] = $mappedTitle;
            }
        }

        return array_values(array_filter(array_unique(array_merge(
            $titles,
            $mappedTitles
        ))));
    }

    private function translateToLegacyTitle(string $title): ?string
    {
        $map = $this->getLegacyTitleMap();
        if (isset($map[$title])) {
            return $map[$title];
        }

        $normalizedKey = $this->normalizeLookupTitle($title);
        return $this->getLegacyTitleMapByNormalizedKey()[$normalizedKey] ?? null;
    }

    private function getLegacyCatalog(): array
    {
        if ($this->legacyCatalog !== null) {
            return $this->legacyCatalog;
        }

        $jsonPath = $this->projectPath('data/writer-system-presets-source.json');
        if (file_exists($jsonPath)) {
            $catalog = json_decode((string) file_get_contents($jsonPath), true);
        } else {
            $path = $this->projectPath('data/presets.yml');
            $catalog = Yaml::parseFile($path);
        }

        if (!is_array($catalog)) {
            throw new RuntimeException('Unable to read legacy preset catalog.');
        }

        $this->legacyCatalog = array_map(
            static fn(array $preset) => $preset,
            $catalog
        );

        return $this->legacyCatalog;
    }

    private function getContentCatalog(): array
    {
        if ($this->contentCatalog !== null) {
            return $this->contentCatalog;
        }

        $path = $this->projectPath('data/writer-content-library.php');
        $catalog = require $path;

        if (!is_array($catalog)) {
            throw new RuntimeException('Unable to read writer content catalog.');
        }

        $this->contentCatalog = $catalog;
        return $this->contentCatalog;
    }

    private function getLegacyTitleMap(): array
    {
        if ($this->legacyTitleMap !== null) {
            return $this->legacyTitleMap;
        }

        $path = $this->projectPath('data/writer-content-legacy-title-map.php');
        if (!file_exists($path)) {
            $this->legacyTitleMap = [];
            return $this->legacyTitleMap;
        }

        $map = require $path;
        $this->legacyTitleMap = is_array($map) ? $map : [];

        return $this->legacyTitleMap;
    }

    private function getLegacyTitleMapByNormalizedKey(): array
    {
        if ($this->legacyTitleMapByNormalizedKey !== null) {
            return $this->legacyTitleMapByNormalizedKey;
        }

        $normalized = [];
        foreach ($this->getLegacyTitleMap() as $key => $value) {
            $normalized[$this->normalizeLookupTitle((string) $key)] = $value;
        }

        $this->legacyTitleMapByNormalizedKey = $normalized;
        return $this->legacyTitleMapByNormalizedKey;
    }

    private function normalizeLookupTitle(string $title): string
    {
        $value = trim($this->repairEncodingArtifacts($title));
        $value = str_replace(
            ['’', '`', '´', '–', '—', "\u{00A0}"],
            ["'", "'", "'", '-', '-', ' '],
            $value
        );
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;

        return mb_strtolower($value, 'UTF-8');
    }

    private function repairEncodingArtifacts(string $value): string
    {
        return strtr($value, [
            'Ã€' => 'À',
            'Ã‚' => 'Â',
            'Ã„' => 'Ä',
            'Ã‡' => 'Ç',
            'Ãˆ' => 'È',
            'Ã‰' => 'É',
            'ÃŠ' => 'Ê',
            'Ã‹' => 'Ë',
            'ÃŽ' => 'Î',
            'Ã"' => 'Ï',
            'Ã”' => 'Ô',
            'Ã–' => 'Ö',
            'Ã™' => 'Ù',
            'Ã›' => 'Û',
            'Ãœ' => 'Ü',
            'Ã ' => 'à',
            'Ã¢' => 'â',
            'Ã¤' => 'ä',
            'Ã§' => 'ç',
            'Ã¨' => 'è',
            'Ã©' => 'é',
            'Ãª' => 'ê',
            'Ã«' => 'ë',
            'Ã®' => 'î',
            'Ã¯' => 'ï',
            'Ã´' => 'ô',
            'Ã¶' => 'ö',
            'Ã¹' => 'ù',
            'Ã»' => 'û',
            'Ã¼' => 'ü',
            'Å“' => 'œ',
            'Å’' => 'Œ',
            'â€™' => '’',
            'â€˜' => '‘',
            'â€œ' => '“',
            'â€' => '”',
            'â€“' => '–',
            'â€”' => '—',
            'â€¦' => '…',
            'â„¢' => '™',
        ]);
    }

    private function projectPath(string $path): string
    {
        return dirname(__DIR__, 4) . DIRECTORY_SEPARATOR . ltrim($path, '\\/');
    }
}
