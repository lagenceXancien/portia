<?php

declare(strict_types=1);

namespace Watch\Application\Intelligence;

use Ai\Domain\ValueObjects\Model;
use Watch\Domain\Intelligence\EvidenceBackedClaim;
use Watch\Domain\Intelligence\WatchAnalysisRequest;
use Watch\Domain\Intelligence\WatchClaimCandidate;
use Watch\Domain\Intelligence\WatchDocumentInput;
use Watch\Domain\Intelligence\WatchIntelligencePipelineResult;
use Watch\Domain\Intelligence\WatchSignalExtractorInterface;
use Shared\Infrastructure\I18n\LocaleTranslator;
use Watch\Domain\ValueObjects\WatchSignalSeverity;
use Watch\Domain\ValueObjects\WatchSourceAuthority;
use Watch\Domain\ValueObjects\WatchSourceProfile;

final class WatchIntelligencePipeline
{
    public function __construct(
        private WatchContentNormalizer $normalizer,
        private WatchSemanticChangeDetector $changes,
        private WatchSignalExtractorInterface $extractor,
        private WatchCorroborator $corroborator,
        private WatchPageChanges $pageChanges = new WatchPageChanges(),
        private ?LocaleTranslator $locales = null,
    ) {
    }

    /** @param list<WatchDocumentInput> $inputs */
    public function analyze(
        array $inputs,
        string $topic,
        Model $model,
        float $minConfidence = 0.85,
        float $minNovelty = 0.70,
        string $language = 'fr',
        bool $everyChange = false,
    ): WatchIntelligencePipelineResult {
        $documents = [];
        $claims = [];
        $requests = 0;
        $credits = 0.0;
        foreach ($inputs as $input) {
            $current = $this->normalizer->normalize($input->content, $input->contentType);
            $documents[$input->evidenceRef] = $current;
            $previous = $input->previousContent === null
                ? null
                : $this->normalizer->normalize($input->previousContent, $input->contentType);
            // « Report every change of the page » (trou n°14): the passages that changed, no AI sorting.
            if ($everyChange) {
                if ($previous !== null) {
                    array_push($claims, ...$this->pageClaims($input, $previous->text, $current->text, $language));
                }
                continue;
            }
            $semanticNovelty = $this->changes->novelty($current, $previous);
            if ($semanticNovelty === 0.0 || trim($current->text) === '') {
                continue;
            }
            $result = $this->extractor->extract(new WatchAnalysisRequest(
                $topic,
                $input->url,
                $current,
                $language,
            ), $model);
            $requests += $result->requests;
            $credits += $result->credits;
            foreach ($result->claims as $candidate) {
                // Re-wrapping grounds the model's novelty in the measured
                // change. Everything else must travel unchanged: dropping the
                // nature or the date here silently disarms the filters that
                // depend on them downstream.
                $grounded = new WatchClaimCandidate(
                    $candidate->claim,
                    $candidate->severity,
                    $candidate->confidence,
                    min($candidate->novelty, $semanticNovelty),
                    $candidate->sourceQuote,
                    $candidate->primaryOfficial
                        ? WatchSourceAuthority::PRIMARY
                        : WatchSourceAuthority::STANDARD,
                    $candidate->type,
                    $candidate->eventDate,
                );
                $claims[] = new EvidenceBackedClaim(
                    $grounded,
                    $input->evidenceRef,
                    $input->url,
                    new WatchSourceProfile(
                        $input->sourceReliability,
                        $input->sourcePrimary
                            ? WatchSourceAuthority::PRIMARY
                            : WatchSourceAuthority::STANDARD,
                    ),
                    $input->publishedAt,
                );
            }
        }

        return new WatchIntelligencePipelineResult(
            $this->corroborator->corroborate($claims, $minConfidence, $minNovelty),
            $documents,
            $requests,
            round($credits, 6),
        );
    }

    /**
     * One immediate signal per passage that changed: the page itself is the primary source,
     * so the alert policy lets it through at once, to the bell and by e-mail.
     *
     * @return list<EvidenceBackedClaim>
     */
    private function pageClaims(WatchDocumentInput $input, string $previous, string $current, string $language): array
    {
        $claims = [];
        foreach ($this->pageChanges->between($previous, $current) as $change) {
            $claim = new WatchClaimCandidate(
                $this->changeLine($change['before'], $change['after'], $language),
                WatchSignalSeverity::CRITICAL,
                1.0,
                1.0,
                $change['after'] !== '' ? $change['after'] : $change['before'],
                WatchSourceAuthority::PRIMARY,
            );
            $profile = new WatchSourceProfile($input->sourceReliability, WatchSourceAuthority::PRIMARY);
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
    private function changeLine(string $before, string $after, string $language): string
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
