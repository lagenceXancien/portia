<?php

declare(strict_types=1);

namespace User\Domain\ValueObjects;

use JsonSerializable;
use Override;

/**
 * Class Preferences
 *
 * Represents the set of user preferences
 *
 * Implements JsonSerializable for easy conversion to JSON.
 */
class Preferences implements JsonSerializable
{
    /**
     * Whether the "Saved memories" feature is enabled for the user.
     */
    public readonly bool $memories;

    /**
     * Whether the "Chat history" feature is enabled for the user.
     */
    public readonly bool $history;

    /**
     * Tool keys the user has explicitly disabled (opt-out model).
     * Empty array = all plan-enabled tools active. Keys include web_search, web_read, web_extract, google_search,
     * youtube, web_scrap, generate_image, memory.
     * embedding_search is not toggleable.
     *
     * @var array<string>
     */
    public readonly array $disabledTools;

    /**
     * Default source selection by workspace and preset.
     *
     * @var array<string,array<string,string>>
     */
    public readonly array $templateSourceDefaults;

    /**
     * Preferences constructor.
     *
     * @param array{
     *     memories?: bool,
     *     history?: bool,
     *     disabled_tools?: array<string>,
     *     template_source_defaults?: array<string,array<string,string>>
     * }|null $data Optional associative array of user preferences.
     */
    public function __construct(?array $data = null)
    {
        $data = $data ?? [];

        $this->memories = (bool) ($data['memories'] ?? true);
        $this->history = (bool) ($data['history'] ?? true);
        $this->disabledTools = array_values(array_filter(
            (array) ($data['disabled_tools'] ?? []),
            fn(mixed $v): bool => is_string($v)
        ));
        $this->templateSourceDefaults = $this->normalizeTemplateSourceDefaults(
            $data['template_source_defaults'] ?? []
        );
    }

    /**
     * Specify data which should be serialized to JSON.
     *
     * @return array{
     *     memories: bool,
     *     history: bool,
     *     disabled_tools: array<string>,
     *     template_source_defaults: array<string,array<string,string>>
     * }
     */
    #[Override]
    public function jsonSerialize(): array
    {
        return [
            'memories' => $this->memories,
            'history' => $this->history,
            'disabled_tools' => $this->disabledTools,
            'template_source_defaults' => $this->templateSourceDefaults,
        ];
    }

    public function mergeWith(Preferences $preferences): static
    {
        return new static(array_merge(
            $this->jsonSerialize(),
            $preferences->jsonSerialize()
        ));
    }

    public function getTemplateSourceDefault(
        string $workspaceId,
        string $presetId
    ): ?string {
        $workspaceId = trim($workspaceId);
        $presetId = trim($presetId);

        if ($workspaceId === '' || $presetId === '') {
            return null;
        }

        $value = $this->templateSourceDefaults[$workspaceId][$presetId] ?? null;
        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    public function withTemplateSourceDefault(
        string $workspaceId,
        string $presetId,
        ?string $sourceId,
    ): static {
        $preferences = $this->jsonSerialize();
        $defaults = $preferences['template_source_defaults'] ?? [];

        $workspaceId = trim($workspaceId);
        $presetId = trim($presetId);
        $sourceId = $sourceId !== null ? trim($sourceId) : null;

        if ($workspaceId === '' || $presetId === '') {
            return new static($preferences);
        }

        if ($sourceId) {
            $defaults[$workspaceId] ??= [];
            $defaults[$workspaceId][$presetId] = $sourceId;
        } else {
            unset($defaults[$workspaceId][$presetId]);

            if (($defaults[$workspaceId] ?? []) === []) {
                unset($defaults[$workspaceId]);
            }
        }

        $preferences['template_source_defaults'] = $defaults;

        return new static($preferences);
    }

    /**
     * @param mixed $value
     * @return array<string,array<string,string>>
     */
    private function normalizeTemplateSourceDefaults(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $defaults = [];
        foreach ($value as $workspaceId => $presets) {
            if (!is_string($workspaceId) || trim($workspaceId) === '' || !is_array($presets)) {
                continue;
            }

            $workspaceId = trim($workspaceId);
            foreach ($presets as $presetId => $sourceId) {
                if (!is_string($presetId) || trim($presetId) === '' || !is_string($sourceId) || trim($sourceId) === '') {
                    continue;
                }

                $defaults[$workspaceId][trim($presetId)] = trim($sourceId);
            }
        }

        return $defaults;
    }
}
