<?php

declare(strict_types=1);

namespace Watch\Application\Services;

use DateTimeImmutable;
use Option\Domain\Repositories\OptionRepositoryInterface;
use Option\Domain\ValueObjects\Key;
use Throwable;

final readonly class WatchSchedulerHealthProbe
{
    public function __construct(private OptionRepositoryInterface $options)
    {
    }

    /** @return array{health:string,last_run_at:?string,age_seconds:?int} */
    public function status(DateTimeImmutable $now): array
    {
        try {
            $value = $this->options->ofKey(new Key('cron'))->getValue()->value;
            $timestamp = self::timestamp($value);
        } catch (Throwable) {
            $timestamp = null;
        }
        if ($timestamp === null || $timestamp <= 0) {
            return ['health' => 'missing', 'last_run_at' => null, 'age_seconds' => null];
        }
        $age = max(0, $now->getTimestamp() - $timestamp);

        return [
            'health' => $age <= 120 ? 'healthy' : 'stale',
            'last_run_at' => (new DateTimeImmutable('@' . $timestamp))->format(DATE_ATOM),
            'age_seconds' => $age,
        ];
    }

    private static function timestamp(mixed $value): ?int
    {
        if (!is_string($value)) {
            return null;
        }
        $decoded = json_decode($value, true, flags: JSON_THROW_ON_ERROR);
        $candidate = is_array($decoded) ? ($decoded['last_run'] ?? null) : null;
        if (is_int($candidate)) {
            return $candidate;
        }

        return is_string($candidate) && ctype_digit($candidate) ? (int) $candidate : null;
    }
}
