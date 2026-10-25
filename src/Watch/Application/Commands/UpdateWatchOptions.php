<?php

declare(strict_types=1);

namespace Watch\Application\Commands;

use Watch\Domain\ValueObjects\WatchMode;

final readonly class UpdateWatchOptions
{
    public ?string $name;
    public ?WatchMode $mode;
    public ?string $topic;
    public ?int $frequencyMinutes;
    public ?string $timezone;
    public ?float $minConfidence;
    public ?float $minNovelty;
    public ?bool $notifyUrgent;
    public ?bool $digestEnabled;
    public ?string $digestTime;
    public ?string $status;
    /** @var array<string,mixed>|null */
    public ?array $config;
    public ?string $objective;
    /** @var list<string>|null who else is told, already checked (trou n°9) */
    public ?array $alertRecipients;
    /** « Report every change of the page » (trou n°14) */
    public ?bool $everyChange;

    /** @param array<string,mixed> $values */
    public function __construct(array $values = [])
    {
        $this->name = self::string($values, 'name');
        $this->mode = self::mode($values);
        $this->topic = self::string($values, 'topic');
        $this->frequencyMinutes = self::integer($values, 'frequency_minutes');
        $this->timezone = self::string($values, 'timezone');
        $this->minConfidence = self::decimal($values, 'min_confidence');
        $this->minNovelty = self::decimal($values, 'min_novelty');
        $this->notifyUrgent = self::boolean($values, 'notify_urgent');
        $this->digestEnabled = self::boolean($values, 'digest_enabled');
        $this->digestTime = self::string($values, 'digest_time');
        $this->status = self::string($values, 'status');
        $this->config = self::config($values);
        $this->objective = self::string($values, 'objective');
        $this->alertRecipients = is_array($values['alert_recipients'] ?? null) ? $values['alert_recipients'] : null;
        $this->everyChange = self::boolean($values, 'every_change');
    }

    /** @param array<string,mixed> $values */
    private static function string(array $values, string $key): ?string
    {
        return isset($values[$key]) ? (string) $values[$key] : null;
    }

    /** @param array<string,mixed> $values */
    private static function integer(array $values, string $key): ?int
    {
        return isset($values[$key]) ? (int) $values[$key] : null;
    }

    /** @param array<string,mixed> $values */
    private static function decimal(array $values, string $key): ?float
    {
        return isset($values[$key]) ? (float) $values[$key] : null;
    }

    /** @param array<string,mixed> $values */
    private static function boolean(array $values, string $key): ?bool
    {
        return isset($values[$key]) ? (bool) $values[$key] : null;
    }

    /** @param array<string,mixed> $values */
    private static function mode(array $values): ?WatchMode
    {
        return ($values['mode'] ?? null) instanceof WatchMode ? $values['mode'] : null;
    }

    /**
     * @param array<string,mixed> $values
     * @return array<string,mixed>|null
     */
    private static function config(array $values): ?array
    {
        return is_array($values['config'] ?? null) ? $values['config'] : null;
    }
}
