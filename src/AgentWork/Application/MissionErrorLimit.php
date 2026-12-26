<?php

declare(strict_types=1);

namespace AgentWork\Application;

use AgentWork\Domain\MissionException;
use Doctrine\DBAL\Exception\ConnectionException;
use Doctrine\DBAL\Exception\RetryableException;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * Stops a mission cleanly when the exact same provider/worker error repeats consecutively,
 * instead of looping indefinitely in reconciliation (recette 08/12: 25+ min on anthropic_http_400).
 * An engine that does not answer is no such error: it is waited for (23/12: 15 seconds of outage ended a work).
 */
final class MissionErrorLimit
{
    public const DEFAULT_MAX_ATTEMPTS = 3;
    /** How long an engine that does not answer is waited for, in seconds. */
    public const PATIENCE = 900;

    /** Financial or creation-confirmation reconciliation states that stay in reconciliation rather than auto-failing. */
    private const RECONCILIATION_ONLY = [
        'usage_pending',
        'attempt_cost_reconciliation_required',
        'session_creation_requires_reconciliation',
        'provider_resource_creation_requires_reconciliation',
    ];

    /** Held until someone settles what is uncertain: it hears nothing meanwhile, however often it is looked at. */
    public static function isHeld(array $mission): bool
    {
        $error = $mission['payload']['error'] ?? '';

        // A cost that is late comes by itself.
        return $mission['status'] === 'reconciliation' && $error !== 'usage_pending'
            && in_array($error, self::RECONCILIATION_ONLY, true);
    }

    /** What went wrong, as a code: a cut on the way to the engine or to the database is no fault of the work. */
    public static function reason(\Throwable $error): string
    {
        return match (true) {
            $error instanceof MissionException => $error->reason,
            $error instanceof TransportExceptionInterface,
            $error instanceof ConnectionException,
            $error instanceof RetryableException => 'connection_timeout',
            default => 'provider_or_worker_unavailable',
        };
    }

    /** Nothing refused it, nobody answers for now: waiting is enough. */
    public static function isAway(string $code): bool
    {
        return preg_match('/^(anthropic|agents)_http_(408|429|5\d\d)$|_timeout$/', $code) === 1;
    }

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
            return ['mission' => self::clear($mission), 'stopped' => false, 'count' => 0, 'readable' => ''];
        }
        // An empty service account does not heal by itself: stop at the first refusal (20/12).
        if ($reason === 'usage_limit_exceeded') {
            $max = 1;
        }
        $prev = (array) ($mission['payload']['repeated_error'] ?? []);
        $isAway = self::isAway($reason);
        // One outage answers in several ways: refused, too late, not at all.
        $same = ($prev['code'] ?? '') === $reason || ($isAway && self::isAway((string) ($prev['code'] ?? '')));
        $count = $same ? ((int) ($prev['count'] ?? 0) + 1) : 1;
        $now = time();
        $first = $same ? (int) ($prev['first_at'] ?? $now) : $now;
        $mission['payload']['repeated_error'] = [
            'code' => $reason,
            'count' => $count,
            'first_at' => $first,
            'last_at' => $now,
        ];
        // Someone who asked it to stop waits for nothing more.
        $isPatient = $isAway && empty($mission['payload']['cancel_requested']) && $now - $first < self::PATIENCE;
        $stopped = $count >= max(1, $max) && !$isPatient;
        $readable = self::readable($reason, $translate);
        if ($stopped) {
            $mission['payload']['failure_reason'] = $readable;
            $mission['payload']['stopped_on_repeated_error'] = true;
        }

        return ['mission' => $mission, 'stopped' => $stopped, 'count' => $count, 'readable' => $readable];
    }

    /** Nothing failed in a whole pass: reading the session is not enough, its next request may be the one refused. */
    public static function clear(array $mission): array
    {
        unset($mission['payload']['repeated_error'], $mission['payload']['stopped_on_repeated_error']);

        return $mission;
    }

    /**
     * Human-readable reason explaining why a repeated error stopped the mission. Without its code: the person can
     * do nothing with it, and an admin reads it in the work's follow-up.
     *
     * @param ?callable(string, array<string,string|int>):string $translate
     */
    public static function readable(string $code, ?callable $translate = null): string
    {
        $template = match (true) {
            $code === 'usage_limit_exceeded'
                => 'The Agent’s service account has hit a usage or billing limit. '
                    . 'Your admin must check it before anything resumes.',
            preg_match('/^(anthropic|agents)_http_(400|422)$/', $code) === 1
                => 'The Agent’s engine refused the request several times in a row. The work was stopped.',
            preg_match('/^(anthropic|agents)_http_(401|403)$/', $code) === 1
                => 'This Agent’s engine refuses the connection. Your admin needs to check its key.',
            self::isAway($code) || str_ends_with($code, '_unavailable')
                => 'The Agent’s service no longer responds. The work was stopped; what it already made is kept.',
            default => 'The work stopped after the same error occurred several times in a row.',
        };
        if ($translate !== null) {
            return (string) $translate($template, []);
        }

        return function_exists('__') ? __($template) : $template;
    }
}
