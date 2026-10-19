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
use Watch\Domain\ValueObjects\WatchSourceAuthority;
use Watch\Domain\ValueObjects\WatchSourceProfile;

final class WatchIntelligencePipeline
{
    public function __construct(
        private WatchContentNormalizer $normalizer,
        private WatchSemanticChangeDetector $changes,
        private WatchSignalExtractorInterface $extractor,
        private WatchCorroborator $corroborator,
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
}
