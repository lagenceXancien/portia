<?php

declare(strict_types=1);

namespace Ai\Domain\ValueObjects;

/**
 * The names given to a meeting's voices, A => "Awa" (27/10): the only meta
 * value kept as an object, it used to be dropped, silently.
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
