<?php

declare(strict_types=1);

namespace Watch\Application\Intelligence;

use Watch\Domain\Intelligence\CorroboratedWatchSignal;
use Watch\Domain\ValueObjects\WatchSignalDisposition;

final class WatchDigestSynthesizer
{
    /** @param list<CorroboratedWatchSignal> $signals */
    public function synthesize(string $watchName, array $signals): string
    {
        $digest = array_values(array_filter(
            $signals,
            static fn(CorroboratedWatchSignal $signal): bool => $signal->disposition === WatchSignalDisposition::DIGEST,
        ));
        if ($digest === []) {
            return sprintf('Aucun nouveau signal à synthétiser pour « %s ».', $watchName);
        }
        usort(
            $digest,
            static fn(CorroboratedWatchSignal $left, CorroboratedWatchSignal $right): int
                => $right->confidence <=> $left->confidence
        );
        $lines = [sprintf('Synthèse de veille — %s', $watchName)];
        foreach ($digest as $signal) {
            $lines[] = sprintf(
                '- [%s] %s (confiance %.0f %%, %d source%s)',
                mb_strtoupper($signal->severity->value),
                $signal->claim,
                $signal->confidence * 100,
                $signal->corroborationCount,
                $signal->corroborationCount > 1 ? 's' : '',
            );
        }
        return implode("\n", $lines);
    }
}
