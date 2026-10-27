<?php

declare(strict_types=1);

namespace Watch\Application\Intelligence;

use Shared\Infrastructure\I18n\LocaleTranslator;
use Watch\Domain\Intelligence\EvidenceBackedClaim;
use Watch\Domain\Intelligence\WatchClaimCandidate;
use Watch\Domain\Intelligence\WatchDocumentInput;
use Watch\Domain\Intelligence\WatchIntelligencePipelineResult;
use Watch\Domain\ValueObjects\WatchSignalSeverity;
use Watch\Domain\ValueObjects\WatchSourceAuthority;
use Watch\Domain\ValueObjects\WatchSourceProfile;

/**
 * « Report every change of the page » (trou n°14): in place of the AI's reading, one immediate
 * signal per passage that changed since the last reading. The page itself is the primary source,
 * so the alert policy lets each through at once, to the bell and by e-mail. No AI call.
 */
final class WatchPageChangeSignals
{
    public function __construct(
        private WatchContentNormalizer $normalizer,
        private WatchCorroborator $corroborator,
        private WatchPageChanges $pageChanges = new WatchPageChanges(),
        private ?LocaleTranslator $locales = null,
    ) {
    }

    /** @param list<WatchDocumentInput> $inputs */
    public function analyze(array $inputs, string $language = 'fr'): WatchIntelligencePipelineResult
    {
        $documents = [];
        $claims = [];
        foreach ($inputs as $input) {
            $current = $this->normalizer->normalize($input->content, $input->contentType);
            $documents[$input->evidenceRef] = $current;
            // A page read for the first time has nothing to compare with.
            if ($input->previousContent !== null) {
                $previous = $this->normalizer->normalize($input->previousContent, $input->contentType);
                array_push($claims, ...$this->claims($input, $previous->text, $current->text, $language));
            }
        }

        return new WatchIntelligencePipelineResult($this->corroborator->corroborateEach($claims), $documents, 0, 0.0);
    }

    /** @return list<EvidenceBackedClaim> */
    private function claims(WatchDocumentInput $input, string $previous, string $current, string $language): array
    {
        $claims = [];
        $profile = new WatchSourceProfile($input->sourceReliability, WatchSourceAuthority::PRIMARY);
        foreach ($this->pageChanges->between($previous, $current) as $change) {
            $claim = new WatchClaimCandidate(
                $this->line($change['before'], $change['after'], $language),
                WatchSignalSeverity::CRITICAL,
                1.0,
                1.0,
                $change['after'] !== '' ? $change['after'] : $change['before'],
                WatchSourceAuthority::PRIMARY,
            );
            $claims[] = new EvidenceBackedClaim(
                $claim,
                $input->evidenceRef,
                $input->url,
                $profile,
                $input->publishedAt,
            );
        }

        return $claims;
    }

    /** « Changed: “before” → “after” », in the language of the watch's owner. */
    private function line(string $before, string $after, string $language): string
    {
        $cut = static fn (string $text): string => mb_strlen($text) > 400 ? mb_substr($text, 0, 399) . '…' : $text;
        $line = static fn (): string => match (true) {
            $before === '' => __('Added on the page: “:after”', [':after' => $cut($after)]),
            $after === '' => __('Removed from the page: “:before”', [':before' => $cut($before)]),
            default => __('Changed on the page: “:before” → “:after”', [
                ':before' => $cut($before), ':after' => $cut($after),
            ]),
        };

        return $this->locales === null ? $line() : $this->locales->within($language, $line);
    }
}
