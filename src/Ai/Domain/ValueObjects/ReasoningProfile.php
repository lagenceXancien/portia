<?php

declare(strict_types=1);

namespace Ai\Domain\ValueObjects;

final class ReasoningProfile
{
    private const MODES = [
        'adaptive',
        'extended',
        'optional',
        'intrinsic',
    ];

    private const EFFORTS = [
        Effort::MINIMAL->value,
        Effort::LOW->value,
        Effort::MEDIUM->value,
        Effort::HIGH->value,
        Effort::XHIGH->value,
        Effort::MAX->value,
    ];

    /**
     * Normalizes a registry reasoning capability.
     *
     * `true` is kept for compatibility with legacy always-on profiles. Invalid
     * or incomplete structured profiles are returned as null so callers can
     * disable them instead of exposing a reasoning control that cannot work.
     *
     * @return array{mode:string,effort?:array{options:list<string>}}|true|null
     */
    public static function normalize(mixed $profile): array|bool|null
    {
        if ($profile === true) {
            return true;
        }

        if (is_object($profile)) {
            $profile = json_decode(json_encode($profile), true);
        }

        if (!is_array($profile)) {
            return null;
        }

        $mode = $profile['mode'] ?? null;
        if (!is_string($mode) || !in_array($mode, self::MODES, true)) {
            return null;
        }

        $normalized = ['mode' => $mode];
        // An always-thinking model may still take a level (Fable 5, Claude Opus via OpenRouter); without one it is just on.
        $tunable = $mode === 'intrinsic' && is_array($profile['effort'] ?? null);
        if (!in_array($mode, ['adaptive', 'extended'], true) && !$tunable) {
            return $normalized;
        }

        $effort = $profile['effort'] ?? null;
        if (is_object($effort)) {
            $effort = json_decode(json_encode($effort), true);
        }

        $options = is_array($effort) ? ($effort['options'] ?? null) : null;
        if (!is_array($options)) {
            return $tunable ? $normalized : null;
        }

        $selected = [];
        foreach ($options as $option) {
            if (is_string($option) && in_array($option, self::EFFORTS, true)) {
                $selected[$option] = true;
            }
        }

        $options = array_values(array_filter(
            self::EFFORTS,
            static fn(string $effort): bool => isset($selected[$effort])
        ));

        if ($options === []) {
            return $tunable ? $normalized : null;
        }

        $normalized['effort'] = ['options' => $options];
        // How the model turns thinking off: Claude Sonnet 5.5 refuses `disabled` and takes `between_tools` (09/10).
        if (in_array($profile['off'] ?? null, ['disabled', 'between_tools'], true)) {
            $normalized['off'] = $profile['off'];
        }

        return $normalized;
    }
}
