<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use AgentWork\Application\MissionPreparations;
use Ai\Domain\Entities\ConversationCompactionEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Model;
use Billing\Domain\ValueObjects\CreditCount;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use Tests\Support\Fixtures;

final class MissionPreparationCompactedContextTest extends TestCase
{
    public function testConversationContextIncludesActiveCompactionCheckpointAndExcludesSiblingBranches(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $model = new Model('gpt-6-luna');

        $m1 = MessageEntity::userMessage($conversation, new Content('Old discarded request'), $user, $model, new CreditCount(0));
        $m2 = MessageEntity::assistantMessage($conversation, new Content('Old answer'), $m1, new CreditCount(0), $model);
        // Sibling branch that was abandoned
        MessageEntity::userMessage($conversation, new Content('ABANDONED_BRANCH_TEXT'), $user, $model, new CreditCount(0), $m1);

        // Active branch continues from m2 and gets compacted at m2
        new ConversationCompactionEntity(
            conversation: $conversation,
            upToMessage: $m2,
            summaryText: 'COMPACTED_GOAL: Deliver executive market report for ACME.',
            summaryTokens: 30,
            compactedMessageCount: 2,
            model: $model,
        );

        $m3 = MessageEntity::userMessage($conversation, new Content('Now generate the final PDF'), $user, $model, new CreditCount(0), $m2);

        $preparations = (new ReflectionClass(MissionPreparations::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(MissionPreparations::class, 'conversationContext');
        $context = $method->invoke($preparations, $conversation);

        self::assertStringContainsString('COMPACTED_GOAL: Deliver executive market report for ACME.', $context);
        self::assertStringContainsString('Now generate the final PDF', $context);
        self::assertStringNotContainsString('ABANDONED_BRANCH_TEXT', $context);
        self::assertStringNotContainsString('Old discarded request', $context);
    }
}
