<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Services\Context\CompactionSnapshot;
use Ai\Application\Services\Context\ModelContextBudget;
use Ai\Application\Services\Context\TokenEstimator;
use Ai\Application\Services\Context\ToolOutputMicroCompactor;
use Ai\Application\Services\Context\WorkingContextBuilder;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Parts\PartCollection;
use Ai\Domain\ValueObjects\Parts\TextPart;
use Ai\Domain\ValueObjects\Parts\ToolPart;
use Billing\Domain\ValueObjects\CreditCount;
use PHPUnit\Framework\TestCase;
use Shared\Infrastructure\Services\ModelRegistry;
use Tests\Support\Fixtures;

final class WorkingContextBuilderTest extends TestCase
{
    public function testKeepsMoreThanTwentyMessagesWithinTokenBudget(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $model = new Model('big-context-model');

        $leaf = null;
        for ($i = 1; $i <= 35; $i++) {
            $leaf = MessageEntity::userMessage(
                $conversation,
                new Content("Turn $i short message"),
                $user,
                $model,
                new CreditCount(0),
                $leaf,
            );
        }

        $builder = new WorkingContextBuilder(
            budgets: new ModelContextBudget($this->registryWith('big-context-model', 200000, 16384)),
        );

        $context = $builder->build($leaf, model: $model);

        self::assertCount(35, $context->messages);
        self::assertSame('Turn 1 short message', $context->messages[0]->getText());
        self::assertSame('Turn 35 short message', $context->messages[34]->getText());
        self::assertFalse($context->droppedOlderMessages);
    }

    public function testAllThePicturesOfTheLastMessageThatHasSomeAreSeen(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $model = new Model('test-model');
        $photos = MessageEntity::userMessage($conversation, new Content('Compare'), $user, $model, new CreditCount(0));
        $answer = MessageEntity::assistantMessage($conversation, new Content('Done'), $photos, new CreditCount(0), $model);
        $leaf = MessageEntity::userMessage($conversation, new Content('And the third?'), $user, $model, new CreditCount(0), $answer);
        $builder = new WorkingContextBuilder(
            budgets: new ModelContextBudget($this->registryWith('test-model', 200000, 16384)),
        );
        self::assertSame(2, $builder->build($leaf, model: $model)->images());

        for ($i = 0; $i < 4; $i++) {
            $photos->addFile($this->createMock(\File\Domain\Entities\ImageFileEntity::class));
        }
        self::assertSame(4, $builder->build($leaf, model: $model)->images());
    }

    public function testBranchWalkStopsAtClosestCheckpointOnActiveBranchAndIgnoresSiblingBranch(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $model = new Model('test-model');

        $m1 = MessageEntity::userMessage($conversation, new Content('Initial goal'), $user, $model, new CreditCount(0));
        $m2 = MessageEntity::assistantMessage($conversation, new Content('Agreed plan'), $m1, new CreditCount(0), $model);
        $m3 = MessageEntity::userMessage($conversation, new Content('Step 1'), $user, $model, new CreditCount(0), $m2);

        // Branch A continues from m3
        $m4a = MessageEntity::assistantMessage($conversation, new Content('Branch A answer'), $m3, new CreditCount(0), $model);
        $m5a = MessageEntity::userMessage($conversation, new Content('Branch A follow-up'), $user, $model, new CreditCount(0), $m4a);

        // Branch B regenerates from m2 (sibling branch)
        $m3b = MessageEntity::userMessage($conversation, new Content('Branch B different path'), $user, $model, new CreditCount(0), $m2);

        $checkpointOnA = new CompactionSnapshot(
            id: 'cp-a',
            upToMessageId: (string) $m3->getId()->getValue(),
            summaryText: 'Summary up to m3 on Branch A',
            summaryTokens: 40,
            compactedMessageCount: 3,
        );

        $builder = new WorkingContextBuilder();

        $ctxA = $builder->build(
            $m5a,
            model: $model,
            checkpointsOverride: [(string) $m3->getId()->getValue() => $checkpointOnA],
        );
        self::assertNotNull($ctxA->checkpoint);
        self::assertSame('cp-a', $ctxA->checkpoint->id);
        self::assertCount(2, $ctxA->messages, 'Only messages strictly after up_to_message_id are replayed');
        self::assertSame('Branch A answer', $ctxA->messages[0]->getText());
        self::assertSame('Branch A follow-up', $ctxA->messages[1]->getText());
        self::assertStringContainsString('Summary up to m3 on Branch A', (string) $ctxA->formatCompactionBlock());

        // On sibling Branch B, checkpointOnA (anchored on m3) is NOT an ancestor -> ignored!
        $ctxB = $builder->build(
            $m3b,
            model: $model,
            checkpointsOverride: [(string) $m3->getId()->getValue() => $checkpointOnA],
        );
        self::assertNull($ctxB->checkpoint);
        self::assertCount(3, $ctxB->messages);
        self::assertSame('Initial goal', $ctxB->messages[0]->getText());
    }

    public function testAgedToolOutputsAreMicroCompactedInProjectionWithoutMutatingEntity(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $model = new Model('test-model');

        $hugePayload = str_repeat('Detailed scraped page body. ', 200);
        $toolPart = new ToolPart('call_old', 'web_read', ['url' => 'https://example.test/report'], 'result', $hugePayload);

        $m1 = MessageEntity::userMessage($conversation, new Content('Read that URL'), $user, $model, new CreditCount(0));
        $m2 = MessageEntity::assistantMessage(
            $conversation,
            new PartCollection([$toolPart, new TextPart('Here is the summary.')]),
            $m1,
            new CreditCount(0),
            $model,
        );

        // Add 4 newer turns so m2 is at distance >= 4 from leaf
        $cursor = $m2;
        for ($i = 1; $i <= 4; $i++) {
            $cursor = MessageEntity::userMessage($conversation, new Content("Follow-up $i"), $user, $model, new CreditCount(0), $cursor);
        }

        $builder = new WorkingContextBuilder(compactor: new ToolOutputMicroCompactor(recentTurns: 4, maxAgedResultChars: 1500));
        $ctx = $builder->build($cursor, model: $model);

        $projected = $ctx->projectToolResult($m2, $toolPart);
        self::assertNotNull($projected);
        self::assertStringContainsString('[Tool output compacted: web_read(url=https://example.test/report)', $projected);
        self::assertSame(1, $ctx->microCompactedToolCount);
        // Persisted entity stays completely untouched
        self::assertSame($hugePayload, $m2->getParts()->findToolById('call_old')?->result);
    }

    public function testFlagsAutoAndCriticalCompactionWhenBudgetThresholdIsExceeded(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $model = new Model('small-model');

        $leaf = null;
        for ($i = 1; $i <= 10; $i++) {
            $leaf = MessageEntity::userMessage(
                $conversation,
                new Content(str_repeat("word$i ", 120)),
                $user,
                $model,
                new CreditCount(0),
                $leaf,
            );
        }

        $builder = new WorkingContextBuilder(estimator: new TokenEstimator());
        $ctx = $builder->build($leaf, model: $model, maxContextTokens: 1200);

        self::assertTrue($ctx->shouldAutoCompact);
        self::assertTrue($ctx->shouldCriticalCompact);
        self::assertTrue($ctx->droppedOlderMessages);
    }

    private function registryWith(string $modelKey, int $contextWindow, int $maxOutput): ModelRegistry
    {
        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetExists')->with('directory')->willReturn(true);
        $registry->method('offsetGet')->with('directory')->willReturn([[
            'key' => 'openai',
            'models' => [[
                'key' => $modelKey,
                'type' => 'llm',
                'specs' => [
                    'context_window' => $contextWindow,
                    'max_output_tokens' => $maxOutput,
                ],
            ]],
        ]]);

        return $registry;
    }
}
