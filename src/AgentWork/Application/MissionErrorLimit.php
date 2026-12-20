<?php

declare(strict_types=1);

namespace AgentWork\Application;

/**
 * Stops a mission cleanly when the exact same provider/worker error repeats consecutively,
 * instead of looping indefinitely in reconciliation (recette 08/12: 25+ min on anthropic_http_400).
 */
final class MissionErrorLimit
{
    public const DEFAULT_MAX_ATTEMPTS = 3;

    /** Financial or creation-confirmation reconciliation states that stay in reconciliation rather than auto-failing. */
    private const RECONCILIATION_ONLY = [
        'usage_pending',
        'attempt_cost_reconciliation_required',
        'session_creation_requires_reconciliation',
        'provider_resource_creation_requires_reconciliation',
        'tool_outcome_requires_reconciliation',
    ];

    /**
     * Records a caught error on the mission and decides whether the repeat threshold has been reached.
     *
     * @param ?callable(string, array<string,string|int>):string $translate
     * @return array{mission: array<string,mixed>, stopped: bool, count: int, readable: string}
     */
    public static function track(
        array $mission,
        string $reason,
        int $max = self::DEFAULT_MAX_ATTEMPTS,
        ?callable $translate = null,
    ): array {
        if (in_array($reason, self::RECONCILIATION_ONLY, true)) {
            return ['mission' => $mission, 'stopped' => false, 'count' => 0, 'readable' => ''];
        }
        // An empty service account does not heal by itself: stop at the first refusal (20/12).
        if ($reason === 'usage_limit_exceeded') {
            $max = 1;
        }
        $prev = (array) ($mission['payload']['repeated_error'] ?? []);
        $same = ($prev['code'] ?? '') === $reason;
        $count = $same ? ((int) ($prev['count'] ?? 0) + 1) : 1;
        $now = time();
        $mission['payload']['repeated_error'] = [
            'code' => $reason,
            'count' => $count,
            'first_at' => $same ? (int) ($prev['first_at'] ?? $now) : $now,
            'last_at' => $now,
        ];
        $stopped = $count >= max(1, $max);
        $readable = self::readable($reason, $count, $translate);
        if ($stopped) {
            $mission['payload']['failure_reason'] = $readable;
            $mission['payload']['stopped_on_repeated_error'] = true;
        }

        return ['mission' => $mission, 'stopped' => $stopped, 'count' => $count, 'readable' => $readable];
    }

    /** Clears the repeat streak once a provider pass succeeds normally. */
    public static function clear(array $mission): array
    {
        unset($mission['payload']['repeated_error'], $mission['payload']['stopped_on_repeated_error']);

        return $mission;
    }

    /**
     * Human-readable reason explaining why a repeated error stopped the mission.
     *
     * @param ?callable(string, array<string,string|int>):string $translate
     */
    public static function readable(string $code, int $count, ?callable $translate = null): string
    {
        $template = match (true) {
            // Said in plain words, without the code: the person can only call their admin (20/12).
            $code === 'usage_limit_exceeded'
                => 'The Agent’s service account has hit a usage or billing limit. '
                    . 'Your admin must check it before anything resumes.',
            preg_match('/^(anthropic|agents)_http_(400|422)$/', $code) === 1
                => 'The Agent’s engine refused the request :count times in a row (:code). The work was stopped.',
            preg_match('/^(anthropic|agents)_http_(401|403)$/', $code) === 1
                => 'The Agent’s engine refused access :count times in a row (:code). The work was stopped.',
            preg_match('/^(anthropic|agents)_http_(429|5\d\d)$|_timeout$|_unavailable$/', $code) === 1
                => 'The Agent’s service did not respond :count times in a row (:code). The work was stopped.',
            default => 'The work stopped after the same error occurred :count times in a row (:code).',
        };
        $params = [':count' => (string) $count, ':code' => $code];
        if ($translate !== null) {
            return (string) $translate($template, $params);
        }

        return function_exists('__') ? __($template, $params) : strtr($template, $params);
    }
}
