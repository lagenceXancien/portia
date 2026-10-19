<?php

declare(strict_types=1);

namespace Watch\Domain\Entities\Traits;

use DateTimeZone;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;
use Throwable;
use Watch\Domain\ValueObjects\WatchConfiguration;
use Watch\Domain\ValueObjects\WatchMode;

trait WatchDefinitionState
{
    #[ORM\Column(type: Types::STRING, length: 160)]
    private string $name;

    #[ORM\Column(type: Types::STRING, length: 16, enumType: WatchMode::class)]
    private WatchMode $mode;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $topic;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $objective = null;

    #[ORM\Column(type: Types::INTEGER, name: 'frequency_minutes')]
    private int $frequencyMinutes;

    #[ORM\Column(type: Types::STRING, length: 64)]
    private string $timezone;

    /** @var array<string,mixed> */
    #[ORM\Column(type: Types::JSON)]
    private array $config;

    protected function initializeDefinition(
        string $name,
        WatchMode $mode,
        WatchConfiguration $configuration,
    ): void {
        $this->applyDefinition($name, $mode, $configuration->topic, $configuration->objective);
        $this->frequencyMinutes = $this->normalizeFrequency($configuration->frequencyMinutes);
        $this->timezone = $this->normalizeTimezone($configuration->timezone);
        $this->config = $configuration->provider;
    }

    protected function applyDefinition(
        ?string $name,
        ?WatchMode $mode,
        ?string $topic,
        ?string $objective,
    ): void {
        if ($name !== null) {
            $name = trim($name);
            if ($name === '') {
                throw new InvalidArgumentException('Le nom de la veille ne peut pas être vide.');
            }
            $this->name = mb_substr($name, 0, 160);
        }
        $nextMode = $mode ?? $this->mode;
        $nextTopic = $topic === null && isset($this->topic) ? $this->topic : trim((string) $topic);
        if ($nextMode !== WatchMode::URL && $nextTopic === '') {
            throw new InvalidArgumentException('Une veille par sujet ou hybride exige un sujet.');
        }
        $this->mode = $nextMode;
        $this->topic = $nextTopic === '' ? null : $nextTopic;
        if ($objective !== null) {
            $this->objective = $this->normalizeObjective($objective);
        }
    }

    protected function replaceFrequency(int $minutes): void
    {
        $this->frequencyMinutes = $this->normalizeFrequency($minutes);
    }

    protected function replaceTimezone(string $timezone): void
    {
        $this->timezone = $this->normalizeTimezone($timezone);
    }

    /** @param array<string,mixed> $config */
    protected function replaceProviderConfig(array $config): void
    {
        $this->config = $config;
    }

    private function normalizeFrequency(int $minutes): int
    {
        return max(15, min($minutes, 43200));
    }

    private function normalizeObjective(?string $objective): ?string
    {
        $objective = trim((string) $objective);
        return $objective === '' ? null : mb_substr($objective, 0, 600);
    }

    private function normalizeTimezone(string $timezone): string
    {
        $timezone = trim($timezone) ?: 'UTC';
        try {
            return (new DateTimeZone($timezone))->getName();
        } catch (Throwable) {
            throw new InvalidArgumentException('Le fuseau horaire de la veille est invalide.');
        }
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getMode(): WatchMode
    {
        return $this->mode;
    }

    public function getTopic(): ?string
    {
        return $this->topic;
    }

    public function getObjective(): ?string
    {
        return $this->objective;
    }

    public function getFrequencyMinutes(): int
    {
        return $this->frequencyMinutes;
    }

    public function getTimezone(): string
    {
        return $this->timezone;
    }

    /** @return array<string,mixed> */
    public function getConfig(): array
    {
        return $this->config;
    }
}
