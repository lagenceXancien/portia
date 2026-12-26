<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Services\Context\ConversationCompactionService;
use Ai\Application\Services\Context\ModelContextBudget;
use Ai\Application\Services\Context\TokenEstimator;
use Ai\Domain\Completion\TextCompletionResponse;
use Ai\Domain\Completion\TextCompletionServiceInterface;
use Ai\Domain\Entities\ConversationCompactionEntity;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\Repositories\ConversationCompactionRepositoryInterface;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Parts\PartCollection;
use Ai\Domain\ValueObjects\Parts\TextPart;
use Ai\Domain\ValueObjects\Parts\ToolPart;
use Billing\Domain\ValueObjects\CreditCount;
use PHPUnit\Framework\TestCase;
use Rag\Application\Security\ApprovedKnowledgeModelPolicy;
use Tests\Support\Fixtures;

final class ConversationCompactionServiceTest extends TestCase
{
    public function testManualCompactionCreatesStructuredCheckpointAndChainsRecursively(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $model = new Model('gpt-6-luna');

        $m1 = MessageEntity::userMessage($conversation, new Content('Build the Q4 roadmap'), $user, $model, new CreditCount(0));
        $m2 = MessageEntity::assistantMessage($conversation, new Content('We will focus on retention and speed.'), $m1, new CreditCount(0), $model);
        $m3 = MessageEntity::userMessage($conversation, new Content('Drop feature X because of cost'), $user, $model, new CreditCount(0), $m2);
        $m4 = MessageEntity::assistantMessage($conversation, new Content('Confirmed: feature X rejected.'), $m3, new CreditCount(0), $model);
        $m5 = MessageEntity::userMessage($conversation, new Content('Add milestone M1 in November'), $user, $model, new CreditCount(0), $m4);
        $m6 = MessageEntity::assistantMessage($conversation, new Content('Milestone M1 added.'), $m5, new CreditCount(0), $model);

        $promptsSeen = [];
        $completion = $this->createMock(TextCompletionServiceInterface::class);
        $completion->method('complete')->willReturnCallback(
            function (Model $m, string $sys, string $input, int $maxTokens) use (&$promptsSeen): TextCompletionResponse {
                $promptsSeen[] = $input;

                return new TextCompletionResponse(
                    "## 1. Objectif & contraintes\nQ4 roadmap.\n## 2. Décisions actées & pistes écartées\nFeature X rejected.",
                    new CreditCount(0.5),
                );
            }
        );

        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->method('create')->willReturn($completion);

        $repo = $this->inMemoryRepository();

        $service = new ConversationCompactionService(
            factory: $factory,
            compactions: $repo,
            estimator: new TokenEstimator(),
            configuredModel: 'gpt-6-luna',
            chargeForCompaction: false,
        );

        // First manual compaction: 6 messages -> keeps latest 2 (m5, m6), compacts m1..m4 (4 messages)
        $cp1 = $service->compactManually($conversation, $m6, $model, 'run-1');

        self::assertInstanceOf(ConversationCompactionEntity::class, $cp1);
        self::assertSame(ConversationCompactionEntity::TRIGGER_MANUAL, $cp1->getTriggerType());
        self::assertSame((string) $m4->getId()->getValue(), (string) $cp1->getUpToMessage()->getId()->getValue());
        self::assertSame(4, $cp1->getCompactedMessageCount());
        self::assertNull($cp1->getPreviousCompaction());
        // chargeForCompaction = false -> 0 billed to conversation
        self::assertEqualsWithDelta(0.0, (float) $cp1->getCost()->value, 0.0001);

        // Add 4 more messages -> total 6 uncompacted after cp1 (m5..m10)
        $m7 = MessageEntity::userMessage($conversation, new Content('Budget is 50k EUR'), $user, $model, new CreditCount(0), $m6);
        $m8 = MessageEntity::assistantMessage($conversation, new Content('Noted: 50k EUR budget.'), $m7, new CreditCount(0), $model);
        $m9 = MessageEntity::userMessage($conversation, new Content('Now draft exec summary'), $user, $model, new CreditCount(0), $m8);
        $m10 = MessageEntity::assistantMessage($conversation, new Content('Draft ready.'), $m9, new CreditCount(0), $model);

        $cp2 = $service->compactManually($conversation, $m10, $model, 'run-2');

        self::assertInstanceOf(ConversationCompactionEntity::class, $cp2);
        self::assertSame($cp1, $cp2->getPreviousCompaction());
        self::assertSame(8, $cp2->getCompactedMessageCount());
        self::assertStringContainsString('<previous_summary>', $promptsSeen[1]);
        self::assertStringContainsString('50k EUR', $promptsSeen[1]);
    }

    public function testKnowledgeConversationRefusesUnapprovedCompactionModelAndStripsRawPassages(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $conversation->addMeta('ax_brain_knowledge_used', true);

        $approvedModel = new Model('approved-eu-model');
        $m1 = MessageEntity::userMessage($conversation, new Content('What is our HR policy?'), $user, $approvedModel, new CreditCount(0));
        $m2 = MessageEntity::assistantMessage(
            $conversation,
            new PartCollection([
                new ToolPart('kb_1', 'search_workspace_knowledge', ['query' => 'HR'], 'result', '{"status":"sources_found","passages":[{"content":"RAW_RESTRICTED_TEXT"}]}'),
                new TextPart('Leave is 25 days [S1].'),
            ]),
            $m1,
            new CreditCount(0),
            $approvedModel,
        );
        $m3 = MessageEntity::userMessage($conversation, new Content('And remote work?'), $user, $approvedModel, new CreditCount(0), $m2);
        $m4 = MessageEntity::assistantMessage($conversation, new Content('Two days a week.'), $m3, new CreditCount(0), $approvedModel);
        $m5 = MessageEntity::userMessage($conversation, new Content('Summarize'), $user, $approvedModel, new CreditCount(0), $m4);
        $m6 = MessageEntity::assistantMessage($conversation, new Content('Done.'), $m5, new CreditCount(0), $approvedModel);

        $usedModel = null;
        $capturedTranscript = '';
        $completion = $this->createMock(TextCompletionServiceInterface::class);
        $completion->method('complete')->willReturnCallback(
            function (Model $m, string $sys, string $input) use (&$usedModel, &$capturedTranscript): TextCompletionResponse {
                $usedModel = $m->value;
                $capturedTranscript = $input;

                return new TextCompletionResponse('## 1. Objectif & contraintes\nHR Q&A.', new CreditCount(0));
            }
        );

        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->method('create')->willReturn($completion);

        $previousAllowlist = getenv('INTERNAL_KNOWLEDGE_MODELS');
        putenv('INTERNAL_KNOWLEDGE_MODELS=approved-eu-model');
        $_ENV['INTERNAL_KNOWLEDGE_MODELS'] = 'approved-eu-model';

        try {
            $service = new ConversationCompactionService(
                factory: $factory,
                compactions: $this->inMemoryRepository(),
                knowledgeModels: new ApprovedKnowledgeModelPolicy(),
                configuredModel: 'unapproved-external-model',
            );

            $cp = $service->compactManually($conversation, $m6, $approvedModel, 'run-kb');
        } finally {
            if ($previousAllowlist === false) {
                putenv('INTERNAL_KNOWLEDGE_MODELS');
                unset($_ENV['INTERNAL_KNOWLEDGE_MODELS']);
            } else {
                putenv('INTERNAL_KNOWLEDGE_MODELS=' . $previousAllowlist);
                $_ENV['INTERNAL_KNOWLEDGE_MODELS'] = $previousAllowlist;
            }
        }

        self::assertNotNull($cp);
        // Must fall back to the approved active model instead of calling the unapproved utility model
        self::assertSame('approved-eu-model', $usedModel);
        // Must NEVER pass raw search_workspace_knowledge JSON into the summary transcript
        self::assertStringNotContainsString('RAW_RESTRICTED_TEXT', $capturedTranscript);
        self::assertStringContainsString('Leave is 25 days', $capturedTranscript);
    }

    public function testAutoCompactionTriggersOnlyAboveCriticalBudgetAndGracefullySurvivesErrors(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $model = new Model('tiny-model');

        $cursor = null;
        for ($i = 1; $i <= 12; $i++) {
            $cursor = MessageEntity::userMessage(
                $conversation,
                new Content(str_repeat("detailed context block $i ", 80)),
                $user,
                $model,
                new CreditCount(0),
                $cursor,
            );
        }

        $completion = $this->createMock(TextCompletionServiceInterface::class);
        $completion->method('complete')->willThrowException(new \RuntimeException('Provider timeout'));

        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->method('create')->willReturn($completion);

        $service = new ConversationCompactionService(
            factory: $factory,
            compactions: $this->inMemoryRepository(),
            budgets: new ModelContextBudget(operationalCap: 4000),
            estimator: new TokenEstimator(),
        );

        self::assertTrue($service->needsAutoCompaction($conversation, $cursor, $model));
        // Auto-compaction failure must return null instead of throwing and aborting the user's chat turn
        self::assertNull($service->compactIfNeeded($conversation, $cursor, $model, 'run-err'));
    }

    public function testALongConversationIsReadToItsEndInSeveralPasses(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $model = new Model('gpt-6-luna');
        $cursor = null;
        // Five messages of 70,000 characters, one of 350,000: each ends with a figure nobody may lose.
        foreach ([70_000, 70_000, 70_000, 350_000, 70_000, 70_000, 10, 10] as $place => $length) {
            $words = str_repeat('é', $length) . ' montant ' . $place . '.';
            $cursor = MessageEntity::userMessage($conversation, new Content($words), $user, $model, new CreditCount(0), $cursor);
        }
        $read = [];
        $completion = $this->createMock(TextCompletionServiceInterface::class);
        $completion->method('complete')->willReturnCallback(
            static function (Model $m, string $sys, string $input) use (&$read): TextCompletionResponse {
                $read[] = $input;

                return new TextCompletionResponse('Résumé ' . count($read) . '.', new CreditCount(2));
            }
        );
        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->method('create')->willReturn($completion);
        $service = new ConversationCompactionService(
            factory: $factory,
            compactions: $this->inMemoryRepository(),
            configuredModel: 'gpt-6-luna',
            chargeForCompaction: true,
        );

        $checkpoint = $service->compactManually($conversation, $cursor, $model, 'run-long');

        self::assertGreaterThan(1, count($read));
        foreach (range(0, 5) as $place) {
            self::assertStringContainsString("montant {$place}.", implode("\n", $read));
        }
        self::assertStringNotContainsString('<previous_summary>', $read[0]);
        foreach (array_slice($read, 1) as $before => $input) {
            self::assertStringStartsWith("<previous_summary>\nRésumé " . ($before + 1) . '.', $input);
        }
        self::assertSame('Résumé ' . count($read) . '.', $checkpoint?->getSummaryText());
        self::assertEqualsWithDelta(2.0 * count($read), (float) $checkpoint->getCost()->value, 0.0001);
    }

    private function inMemoryRepository(): ConversationCompactionRepositoryInterface
    {
        return new class implements ConversationCompactionRepositoryInterface {
            /** @var list<ConversationCompactionEntity> */
            private array $items = [];

            public function add(ConversationCompactionEntity $compaction): self
            {
                $this->items[] = $compaction;
                return $this;
            }

            public function findByConversation(ConversationEntity $conversation): array
            {
                $cid = (string) $conversation->getId()->getValue();
                return array_values(array_filter(
                    $this->items,
                    static fn(ConversationCompactionEntity $c): bool =>
                        (string) $c->getConversation()->getId()->getValue() === $cid,
                ));
            }

            public function forConversation(ConversationEntity $conversation): array
            {
                $map = [];
                foreach ($this->findByConversation($conversation) as $c) {
                    $snap = $c->toSnapshot();
                    $map[$snap->upToMessageId] = $snap;
                }
                return $map;
            }

            public function flush(): void {}
        };
    }
}
