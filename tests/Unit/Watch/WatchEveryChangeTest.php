<?php

declare(strict_types=1);

namespace Tests\Unit\Watch;

use Ai\Domain\ValueObjects\Model;
use PHPUnit\Framework\TestCase;
use Watch\Application\Intelligence\WatchAlertPolicy;
use Watch\Application\Intelligence\WatchContentNormalizer;
use Watch\Application\Intelligence\WatchCorroborator;
use Watch\Application\Intelligence\WatchIntelligencePipeline;
use Watch\Application\Intelligence\WatchSemanticChangeDetector;
use Watch\Domain\Intelligence\WatchDocumentInput;
use Watch\Domain\Intelligence\WatchSignalExtractorInterface;
use Watch\Domain\ValueObjects\WatchSignalDisposition;

/** Trou n°14: with « report every change », a changed price alerts at once, without asking the AI. */
final class WatchEveryChangeTest extends TestCase
{
    public function testAChangedPassageBecomesAnImmediateSignalWithoutTheAi(): void
    {
        $extractor = $this->createMock(WatchSignalExtractorInterface::class);
        $extractor->expects(self::never())->method('extract');
        $pipeline = new WatchIntelligencePipeline(
            new WatchContentNormalizer(),
            new WatchSemanticChangeDetector(),
            $extractor,
            new WatchCorroborator(new WatchAlertPolicy()),
        );
        $before = "Tarifs\nMis à jour le 24 octobre 2026.\nL'offre Pro coûte 99 € par mois.";
        $after = "Tarifs\nMis à jour le 25 octobre 2026.\nL'offre Pro coûte 119 € par mois.";

        $result = $pipeline->analyze(
            [
                new WatchDocumentInput('https://tarifs.example', $after, 'text/plain', 'proof/now', previousContent: $before),
                new WatchDocumentInput('https://new.example', $after, 'text/plain', 'proof/first'),
            ],
            'Tarifs',
            new Model('none'),
            everyChange: true,
        );

        self::assertCount(1, $result->signals);
        self::assertSame(WatchSignalDisposition::IMMEDIATE, $result->signals[0]->disposition);
        self::assertStringContainsString('99 €', $result->signals[0]->claim);
        self::assertStringContainsString('119 €', $result->signals[0]->claim);
        self::assertSame(0, $result->aiRequests);
    }
}
