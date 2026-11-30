<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Services\Memory\MemoryIndexPresenter;
use Ai\Application\Services\Memory\MemoryIndexService;
use Ai\Application\Services\Memory\MemoryRankingService;
use Ai\Application\Services\Memory\MemoryRetrievalService;
use Ai\Application\Services\Memory\MemorySemanticSearchService;
use Ai\Domain\Embedding\VectorStoreInterface;
use Ai\Domain\Entities\MemoryEntity;
use Ai\Domain\Memory\MemoryText;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\MemoryKind;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Tests\Support\Fixtures;

final class MemoryTypedIndexTest extends TestCase
{
    public function testValidUntilExpirationNeverMarksMemoryAsTemporaryPrivateMode(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();

        $active = new MemoryEntity(
            $workspace,
            $user,
            new Content('Preparing Q4 board deck'),
            kind: MemoryKind::PROJECT_STATE,
            validUntil: new DateTimeImmutable('+7 days'),
        );
        $expired = new MemoryEntity(
            $workspace,
            $user,
            new Content('Preparing Q2 meeting'),
            kind: MemoryKind::PROJECT_STATE,
            validUntil: new DateTimeImmutable('-1 day'),
        );

        // Critical invariant: memory_valid_until must NEVER touch AbstractLibraryItemEntity::$expiresAt (isTemporary)
        self::assertFalse($active->isTemporary());
        self::assertNull($active->getExpiresAt());
        self::assertFalse($active->isExpired());
        self::assertSame(MemoryKind::PROJECT_STATE, $active->getKind());

        self::assertFalse($expired->isTemporary());
        self::assertNull($expired->getExpiresAt());
        self::assertTrue($expired->isExpired());
    }

    public function testRetrievalExcludesExpiredMemoriesAndBuildsDeterministicStaticIndexAboveThreshold(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();

        $memories = [];
        $pinned = new MemoryEntity($workspace, $user, new Content('Always answer in concise French.'), kind: MemoryKind::PREFERENCE);
        $pinned->pin();
        $memories[] = $pinned;

        $pref = new MemoryEntity($workspace, $user, new Content('Avoid bullet walls.'), kind: MemoryKind::PREFERENCE);
        $memories[] = $pref;

        $expired = new MemoryEntity(
            $workspace,
            $user,
            new Content('Expired temporary milestone'),
            kind: MemoryKind::PROJECT_STATE,
            validUntil: new DateTimeImmutable('-2 days'),
        );
        $memories[] = $expired;

        for ($i = 1; $i <= 5; $i++) {
            $memories[] = new MemoryEntity($workspace, $user, new Content("Durable fact #$i"), kind: MemoryKind::FACT);
        }

        $indexService = $this->createMock(MemoryIndexService::class);
        $indexService->method('candidates')->willReturn($memories);

        $retrieval = new MemoryRetrievalService(
            $indexService,
            new MemoryRankingService(new MemoryText()),
            new MemorySemanticSearchService(
                $this->createMock(AiServiceFactoryInterface::class),
                $this->createMock(VectorStoreInterface::class),
            ),
            billing: null,
            verbatimThreshold: 3,
        );

        $static1 = $retrieval->staticIndex($user, $workspace);
        $static2 = $retrieval->staticIndex($user, $workspace);

        self::assertNotNull($static1);
        self::assertSame($static1, $static2, 'Static memory index must be byte-identical across turns');
        self::assertStringContainsString('Always answer in concise French.', $static1);
        self::assertStringContainsString('Avoid bullet walls.', $static1);
        self::assertStringNotContainsString('Expired temporary milestone', $static1);
        self::assertStringContainsString('7 active memories', $static1);
    }

    public function testMemoryIndexPresenterReturnsNullForEmptyList(): void
    {
        self::assertNull((new MemoryIndexPresenter())->buildStaticIndex([]));
    }
}
