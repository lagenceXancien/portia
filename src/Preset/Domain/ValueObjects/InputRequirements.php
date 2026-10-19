<?php

declare(strict_types=1);

namespace Preset\Domain\ValueObjects;

use JsonSerializable;
use Override;

/**
 * How many input images a preset needs before it can run.
 *
 * Mirrors the shape the model registry uses for `config.images` (image
 * models) and `config.frames` (video models), so an admin's requirement and
 * the model's own limits can be compared without translation.
 */
class InputRequirements implements JsonSerializable
{
    public function __construct(
        public readonly bool $required = false,
        public readonly int $min = 0,
        public readonly ?int $max = null,
    ) {}

    public static function fromArray(?array $data): self
    {
        if (!$data) {
            return new self();
        }

        $required = (bool) ($data['required'] ?? false);
        $min = max(0, (int) ($data['min'] ?? 0));

        // A requirement that asks for nothing is not a requirement. Keeping
        // `min` at least 1 when required is set spares every caller from
        // having to special-case the pair.
        if ($required && $min < 1) {
            $min = 1;
        }

        $max = isset($data['max']) && $data['max'] !== null
            ? max($min, (int) $data['max'])
            : null;

        return new self($required, $min, $max);
    }

    /** Whether $count supplied files satisfies this requirement. */
    public function isSatisfiedBy(int $count): bool
    {
        if ($count < $this->min) {
            return false;
        }

        return $this->max === null || $count <= $this->max;
    }

    #[Override]
    public function jsonSerialize(): array
    {
        return [
            'required' => $this->required,
            'min' => $this->min,
            'max' => $this->max,
        ];
    }
}
