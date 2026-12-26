<?php

declare(strict_types=1);

namespace AgentWork\Application;

use AgentWork\Domain\Provider;

/**
 * The person holds a work: the Agent stops where it is, and spends nothing more. Any gesture of theirs toward it (a
 * message, an answer, an approval, « Resume ») sets it going again.
 */
final class MissionPause
{
    public const STATUS = 'paused';

    /** What an Agent interrupted in the middle of a turn hears when nobody wrote it anything. */
    public const RESUME = 'Reprends ton travail là où il s’est arrêté.';

    /** Only what can be stopped in the middle and set going again without losing anything. */
    public static function possible(array $mission): bool
    {
        return Provider::mission($mission) === Provider::ANTHROPIC
            && !isset($mission['payload']['configuration']['dream']);
    }

    public static function begin(array $mission, string $actor): array
    {
        $mission['payload']['pause'] ??= ['by' => $actor, 'at' => time()];

        return $mission;
    }

    public static function over(array $mission): array
    {
        if (!isset($mission['payload']['pause'])) {
            return $mission;
        }
        if (!empty($mission['payload']['pause']['interrupted'])) {
            $mission['payload']['interrupted'] = true;
        }
        unset($mission['payload']['pause']);
        $mission['status'] = 'queued';
        $mission['payload']['execution_status'] = 'queued';

        return $mission;
    }
}
