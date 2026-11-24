<?php

declare(strict_types=1);

namespace Ai\Domain\ValueObjects;

/**
 * The names given to a meeting's voices, A => "Awa" (27/10), and the members
 * they are (A => user id, 29/10): the meta values kept as objects.
 */
final class SpeakerNames
{
    /** @var array<string,string> */
    public readonly array $names;

    public function __construct(mixed $value)
    {
        $names = [];
        foreach (is_array($value) || is_object($value) ? (array) $value : [] as $voice => $name) {
            $name = is_string($name) ? mb_substr(trim($name), 0, 120) : '';
            if ($name !== '' && mb_strlen((string) $voice) <= 16 && count($names) < 50) {
                $names[(string) $voice] = $name;
            }
        }

        $this->names = $names;
    }
}
