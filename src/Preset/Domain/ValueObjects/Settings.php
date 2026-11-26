<?php

declare(strict_types=1);

namespace Preset\Domain\ValueObjects;

use Ai\Domain\Services\SourceParamPolicy;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;
use Override;

/**
 * Everything an image/video preset carries beyond its prompt: the model
 * params its author pinned, how many input images it needs, and whether the
 * end user may append their own instructions.
 *
 * Stored as one JSON column rather than a column per setting because the
 * pinnable params are whatever the chosen model's registry entry declares in
 * `config.params[]` -- a set that changes with the registry, not with us.
 *
 * Writer presets leave this empty.
 */
#[ORM\Embeddable]
class Settings implements JsonSerializable
{
    #[ORM\Column(type: Types::JSON, name: 'settings', nullable: true)]
    public readonly ?array $data;

    public function __construct(?array $data = null)
    {
        $this->data = $data ?: null;
    }

    /**
     * Model params the admin pinned. On a locked preset these are both
     * forced onto the request and withheld from the client.
     *
     * @return array<string,scalar>
     */
    public function getParams(): array
    {
        $params = $this->data['params'] ?? null;

        if (!is_array($params)) {
            return [];
        }

        // A preset pins model settings, never a source file: the derived
        // `source_*` keys are the server's to write, from a checked id (R-A1).
        return SourceParamPolicy::withoutServerOnly(
            array_filter($params, fn($value) => is_scalar($value))
        );
    }

    public function getInputs(): InputRequirements
    {
        return InputRequirements::fromArray($this->data['inputs'] ?? null);
    }

    /**
     * With the prompt hidden and the model fixed, a locked preset that also
     * refused user input would leave nothing to do -- so this defaults on.
     */
    public function allowsExtraPrompt(): bool
    {
        return (bool) ($this->data['allow_extra_prompt'] ?? true);
    }

    #[Override]
    public function jsonSerialize(): ?array
    {
        if ($this->data === null) {
            return null;
        }

        return [
            // Cast, because an empty PHP array encodes as `[]` -- a JSON
            // array. The client writes pinned values into this by key, and
            // keys set on a JS array are silently dropped by JSON.stringify,
            // so an empty map would be a map nothing could ever be put into.
            'params' => (object) $this->getParams(),
            'inputs' => $this->getInputs(),
            'allow_extra_prompt' => $this->allowsExtraPrompt(),
        ];
    }
}
