<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Temporal\Execute;

use DateTimeImmutable;
use Throwable;
use ValueError;
use Watch\Domain\ValueObjects\WatchSignalAssessment;
use Watch\Domain\ValueObjects\WatchSignalDisposition;
use Watch\Domain\ValueObjects\WatchSignalEvidence;
use Watch\Domain\ValueObjects\WatchSignalSeverity;
use Watch\Domain\ValueObjects\WatchSignalType;
use Watch\Domain\ValueObjects\WatchSourceAuthority;

final class WatchSignalRowDecoder
{
    /** @param array<string,mixed> $row */
    public function decode(array $row): WatchSignalHydration
    {
        $assessment = new WatchSignalAssessment(
            $this->severity((string) ($row['severity'] ?? 'info')),
            (float) ($row['confidence'] ?? 0),
            (float) ($row['novelty'] ?? 0),
            (int) ($row['corroboration_count'] ?? 0),
            ($row['primary_official'] ?? false) === true
                ? WatchSourceAuthority::PRIMARY
                : WatchSourceAuthority::STANDARD,
        );
        $evidence = new WatchSignalEvidence(
            (string) ($row['semantic_key'] ?? ''),
            $this->strings($row['evidence_refs'] ?? []),
            $this->strings($row['source_domains'] ?? []),
            $this->date($row['published_at'] ?? null),
            $this->signalType((string) ($row['signal_type'] ?? '')),
            $this->date($row['event_date'] ?? null),
            $this->strings($row['source_urls'] ?? []),
            (string) ($row['source_quote'] ?? ''),
        );

        return new WatchSignalHydration(
            (string) ($row['claim'] ?? ''),
            $assessment,
            $evidence,
            $this->disposition((string) ($row['disposition'] ?? 'digest')),
        );
    }

    private function disposition(string $value): WatchSignalDisposition
    {
        return match ($value) {
            'review' => WatchSignalDisposition::REVIEW,
            'digest' => WatchSignalDisposition::DIGEST,
            'immediate' => WatchSignalDisposition::IMMEDIATE,
            'dismissed' => WatchSignalDisposition::DISMISSED,
            default => throw new ValueError(sprintf(
                '"%s" is not a valid backing value for enum %s',
                $value,
                WatchSignalDisposition::class,
            )),
        };
    }

    private function severity(string $value): WatchSignalSeverity
    {
        return match ($value) {
            'info' => WatchSignalSeverity::INFO,
            'low' => WatchSignalSeverity::LOW,
            'medium' => WatchSignalSeverity::MEDIUM,
            'high' => WatchSignalSeverity::HIGH,
            'critical' => WatchSignalSeverity::CRITICAL,
            default => throw new ValueError(sprintf(
                '"%s" is not a valid backing value for enum %s',
                $value,
                WatchSignalSeverity::class,
            )),
        };
    }

    private function signalType(string $value): ?WatchSignalType
    {
        return match ($value) {
            'announcement' => WatchSignalType::ANNOUNCEMENT,
            'decision' => WatchSignalType::DECISION,
            'publication' => WatchSignalType::PUBLICATION,
            'incident' => WatchSignalType::INCIDENT,
            'figure' => WatchSignalType::FIGURE,
            'background' => WatchSignalType::BACKGROUND,
            default => null,
        };
    }

    /** @return list<string> */
    private function strings(mixed $value): array
    {
        return array_values(array_filter(array_map(
            'strval',
            is_array($value) ? $value : [],
        )));
    }

    private function date(mixed $value): ?DateTimeImmutable
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        try {
            return new DateTimeImmutable($value);
        } catch (Throwable) {
            return null;
        }
    }
}
