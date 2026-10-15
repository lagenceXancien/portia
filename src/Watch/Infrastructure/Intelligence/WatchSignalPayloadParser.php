<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Intelligence;

use Ai\Domain\Exceptions\ApiException;
use DateTimeImmutable;
use Throwable;
use Watch\Domain\Intelligence\WatchClaimCandidate;
use Watch\Domain\ValueObjects\WatchSignalSeverity;
use Watch\Domain\ValueObjects\WatchSignalType;
use Watch\Domain\ValueObjects\WatchSourceAuthority;

final class WatchSignalPayloadParser
{
    public function __construct(private WatchJsonPayloadDecoder $decoder)
    {
    }

    /** @return list<WatchClaimCandidate> */
    public function parse(string $json, string $sourceText): array
    {
        $payload = $this->decoder->decode(
            $json,
            64,
            'The AI provider returned invalid watch analysis JSON.',
        );
        if (
            !is_array($payload)
            || !is_array($payload['signals'] ?? null)
        ) {
            throw new ApiException(
                'The AI provider returned an invalid watch analysis schema.',
            );
        }

        $claims = [];
        foreach (array_slice($payload['signals'], 0, 20) as $row) {
            $candidate = is_array($row)
                ? $this->candidate($row, $sourceText)
                : null;
            if ($candidate !== null) {
                $claims[] = $candidate;
            }
        }

        return $claims;
    }

    /** @param array<string,mixed> $row */
    private function candidate(
        array $row,
        string $sourceText,
    ): ?WatchClaimCandidate {
        $claim = trim((string) ($row['claim'] ?? ''));
        $quote = trim((string) ($row['source_quote'] ?? ''));
        $severity = $this->severity(
            strtolower((string) ($row['severity'] ?? '')),
        );
        if (
            $claim === ''
            || $quote === ''
            || $severity === null
            || mb_stripos($sourceText, $quote) === false
        ) {
            return null;
        }
        $confidence = $this->score($row['confidence'] ?? null);
        $novelty = $this->score($row['novelty'] ?? null);
        if ($confidence === null || $novelty === null) {
            return null;
        }

        return new WatchClaimCandidate(
            mb_substr($claim, 0, 4000),
            $severity,
            $confidence,
            $novelty,
            mb_substr($quote, 0, 1000),
            ($row['primary_official'] ?? false) === true
                ? WatchSourceAuthority::PRIMARY
                : WatchSourceAuthority::STANDARD,
            $this->signalType(
                strtolower((string) ($row['signal_type'] ?? '')),
            ),
            $this->eventDate($row['event_date'] ?? null),
        );
    }

    private function score(mixed $value): ?float
    {
        $score = filter_var($value, FILTER_VALIDATE_FLOAT);
        if ($score === false || $score < 0 || $score > 1) {
            return null;
        }

        return (float) $score;
    }

    private function severity(string $value): ?WatchSignalSeverity
    {
        return match ($value) {
            'info' => WatchSignalSeverity::INFO,
            'low' => WatchSignalSeverity::LOW,
            'medium' => WatchSignalSeverity::MEDIUM,
            'high' => WatchSignalSeverity::HIGH,
            'critical' => WatchSignalSeverity::CRITICAL,
            default => null,
        };
    }

    private function signalType(string $value): WatchSignalType
    {
        return match ($value) {
            'decision' => WatchSignalType::DECISION,
            'publication' => WatchSignalType::PUBLICATION,
            'incident' => WatchSignalType::INCIDENT,
            'figure' => WatchSignalType::FIGURE,
            'background' => WatchSignalType::BACKGROUND,
            default => WatchSignalType::ANNOUNCEMENT,
        };
    }

    private function eventDate(mixed $value): ?DateTimeImmutable
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        try {
            return new DateTimeImmutable(trim($value));
        } catch (Throwable) {
            return null;
        }
    }
}
