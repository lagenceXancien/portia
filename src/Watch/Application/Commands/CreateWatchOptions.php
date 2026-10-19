<?php

declare(strict_types=1);

namespace Watch\Application\Commands;

final readonly class CreateWatchOptions
{
    public int $frequencyMinutes;
    public string $timezone;
    public float $minConfidence;
    public float $minNovelty;
    public bool $notifyUrgent;
    public bool $digestEnabled;
    public string $digestTime;
    /** @var array<string,mixed> */
    public array $config;
    public ?string $objective;

    /** @param array<string,mixed> $values */
    public function __construct(array $values = [])
    {
        $this->frequencyMinutes = (int) ($values['frequency_minutes'] ?? 1440);
        $this->timezone = (string) ($values['timezone'] ?? 'UTC');
        $this->minConfidence = (float) ($values['min_confidence'] ?? 0.85);
        $this->minNovelty = (float) ($values['min_novelty'] ?? 0.70);
        $this->notifyUrgent = ($values['notify_urgent'] ?? true) === true;
        $this->digestEnabled = ($values['digest_enabled'] ?? true) === true;
        $this->digestTime = (string) ($values['digest_time'] ?? '08:00');
        $this->config = is_array($values['config'] ?? null) ? $values['config'] : [];
        $this->objective = isset($values['objective']) ? (string) $values['objective'] : null;
    }
}
