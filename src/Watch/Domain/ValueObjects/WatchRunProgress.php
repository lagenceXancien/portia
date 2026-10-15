<?php

declare(strict_types=1);

namespace Watch\Domain\ValueObjects;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Embeddable]
final class WatchRunProgress
{
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $summary = null;

    /** @var null|list<string> */
    #[ORM\Column(type: Types::JSON, name: 'follow_ups', nullable: true)]
    private ?array $followUps = null;

    #[ORM\Column(type: Types::STRING, length: 32)]
    private string $stage = 'planning';

    #[ORM\Column(type: Types::INTEGER, name: 'documents_discovered')]
    private int $documentsDiscovered = 0;

    #[ORM\Column(type: Types::INTEGER, name: 'documents_collected')]
    private int $documentsCollected = 0;

    #[ORM\Column(type: Types::INTEGER, name: 'signals_created')]
    private int $signalsCreated = 0;

    public function update(string $stage, int $discovered, int $collected, int $signals): void
    {
        $this->stage = mb_substr(trim($stage), 0, 32);
        $this->documentsDiscovered = max($this->documentsDiscovered, $discovered);
        $this->documentsCollected = max($this->documentsCollected, $collected);
        $this->signalsCreated = max($this->signalsCreated, $signals);
    }

    /** @param list<string> $followUps */
    public function summarize(?string $summary, array $followUps): void
    {
        $summary = $summary === null ? null : trim($summary);
        $this->summary = $summary === '' ? null : $summary;
        $questions = array_values(array_filter(
            array_map(static fn(mixed $question): string => trim((string) $question), $followUps),
            static fn(string $question): bool => $question !== '',
        ));
        $this->followUps = $questions === [] ? null : $questions;
    }

    public function stage(): string
    {
        return $this->stage;
    }

    public function documentsDiscovered(): int
    {
        return $this->documentsDiscovered;
    }

    public function documentsCollected(): int
    {
        return $this->documentsCollected;
    }

    public function signalsCreated(): int
    {
        return $this->signalsCreated;
    }

    public function summary(): ?string
    {
        return $this->summary;
    }

    /** @return list<string> */
    public function followUps(): array
    {
        return $this->followUps ?? [];
    }
}
