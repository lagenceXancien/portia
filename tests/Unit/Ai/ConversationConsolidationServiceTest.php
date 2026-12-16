<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Services\Memory\ConversationConsolidationService;
use Ai\Application\Services\Memory\MemoryQuotaService;
use Ai\Application\Services\Memory\MemorySaveResult;
use Ai\Application\Services\Memory\MemoryUsage;
use Ai\Application\Services\Memory\MemoryWriteService;
use Ai\Domain\Completion\TextCompletionResponse;
use Ai\Domain\Completion\TextCompletionServiceInterface;
use Ai\Domain\Entities\ConversationSummaryEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\Repositories\ConversationSummaryRepositoryInterface;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\MemoryKind;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\PrivateSessionId;
use Billing\Domain\ValueObjects\CreditCount;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Shared\Domain\ValueObjects\Id;
use Tests\Support\Fixtures;

final class ConversationConsolidationServiceTest extends TestCase
{
    public function testTemporaryConversationIsNeverConsolidated(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $conversation->markTemporary(new DateTimeImmutable('+1 day'), PrivateSessionId::generate());

        $model = new Model('gpt-6-luna');
        $cursor = null;
        for ($i = 1; $i <= 5; $i++) {
            $cursor = MessageEntity::userMessage($conversation, new Content("Private msg $i"), $user, $model, new CreditCount(0), $cursor);
        }

        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->expects(self::never())->method('create');

        $summaries = $this->createMock(ConversationSummaryRepositoryInterface::class);
        $summaries->expects(self::never())->method('save');

        $service = new ConversationConsolidationService($factory, $summaries);

        self::assertNull($service->consolidate($conversation));
    }

    public function testConsolidatesSummaryAndRespectsAsyncMemoryFlagAndIdempotency(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $model = new Model('gpt-6-luna');

        $m1 = MessageEntity::userMessage($conversation, new Content('Je préfère toujours des réponses courtes en français.'), $user, $model, new CreditCount(0));
        $m2 = MessageEntity::assistantMessage($conversation, new Content('Compris, je serai concis.'), $m1, new CreditCount(0), $model);
        $m3 = MessageEntity::userMessage($conversation, new Content('Nous préparons le lancement V5.'), $user, $model, new CreditCount(0), $m2);
        $m4 = MessageEntity::assistantMessage($conversation, new Content('Très bien, listons les étapes V5.'), $m3, new CreditCount(0), $model);

        $calls = 0;
        $completion = $this->createMock(TextCompletionServiceInterface::class);
        $completion->method('complete')->willReturnCallback(function () use (&$calls): TextCompletionResponse {
            $calls++;
            if ($calls === 1) {
                return new TextCompletionResponse(
                    '{"summary":"Planification du lancement V5 et préférences de concision.","keywords":"v5, lancement, concision"}',
                    new CreditCount(0),
                );
            }

            return new TextCompletionResponse(
                '[{"content":"Préfère toujours des réponses courtes en français.","kind":"preference","valid_until_days":null}]',
                new CreditCount(0),
            );
        });

        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->method('create')->willReturn($completion);

        $stored = null;
        $summaries = $this->createMock(ConversationSummaryRepositoryInterface::class);
        $summaries->method('findByConversationId')->willReturnCallback(function (Id $id) use (&$stored): ?ConversationSummaryEntity {
            return $stored;
        });
        $summaries->expects(self::once())->method('save')->willReturnCallback(function (ConversationSummaryEntity $s) use (&$stored): void {
            $stored = $s;
        });

        $savedKind = null;
        $writer = $this->createMock(MemoryWriteService::class);
        $writer->expects(self::once())
            ->method('save')
            ->with(
                $user,
                $workspace,
                'Préfère toujours des réponses courtes en français.',
                [],
                self::callback(function (?MemoryKind $k) use (&$savedKind): bool {
                    $savedKind = $k;
                    return $k === MemoryKind::PREFERENCE;
                }),
                null,
            )
            ->willReturn(new MemorySaveResult(MemorySaveResult::CREATED));

        $quota = $this->createMock(MemoryQuotaService::class);
        $quota->method('isAutoSaveEnabled')->willReturn(true);
        $quota->method('usageFor')->willReturn(new MemoryUsage(10, 200));

        $service = new ConversationConsolidationService(
            factory: $factory,
            summaries: $summaries,
            memoryWriter: $writer,
            memoryQuota: $quota,
            memoryFeatureEnabled: true,
            asyncConsolidationEnabled: true,
        );

        $summary = $service->consolidate($conversation);
        self::assertNotNull($summary);
        self::assertSame('Planification du lancement V5 et préférences de concision.', $summary->getSummaryText());
        self::assertSame('v5, lancement, concision', $summary->getKeywords());
        self::assertNotNull($summary->getMemoryConsolidatedAt());
        self::assertSame(MemoryKind::PREFERENCE, $savedKind);

        // Second call with no new messages is an idempotent no-op (zero LLM calls)
        $callsBefore = $calls;
        $again = $service->consolidate($conversation);
        self::assertSame($summary, $again);
        self::assertSame($callsBefore, $calls);
    }

    public function testAsyncMemoryExtractionStaysOffWhenFeatureFlagIsFalse(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $model = new Model('gpt-6-luna');

        $cursor = null;
        for ($i = 1; $i <= 4; $i++) {
            $cursor = MessageEntity::userMessage($conversation, new Content("Msg $i"), $user, $model, new CreditCount(0), $cursor);
        }

        $completion = $this->createMock(TextCompletionServiceInterface::class);
        $completion->expects(self::once())
            ->method('complete')
            ->willReturn(new TextCompletionResponse('{"summary":"Short summary.","keywords":"test"}', new CreditCount(0)));

        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->method('create')->willReturn($completion);

        $summaries = $this->createMock(ConversationSummaryRepositoryInterface::class);
        $summaries->method('findByConversationId')->willReturn(null);
        $summaries->expects(self::once())->method('save');

        $writer = $this->createMock(MemoryWriteService::class);
        $writer->expects(self::never())->method('save');

        $service = new ConversationConsolidationService(
            factory: $factory,
            summaries: $summaries,
            memoryWriter: $writer,
            memoryFeatureEnabled: true,
            asyncConsolidationEnabled: false,
        );

        $summary = $service->consolidate($conversation);
        self::assertNotNull($summary);
        self::assertNull($summary->getMemoryConsolidatedAt());
    }
}
