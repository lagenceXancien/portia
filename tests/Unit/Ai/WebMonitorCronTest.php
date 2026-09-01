<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Entities\WebMonitorEntity;
use Ai\Application\Services\WebIngestionService;
use Ai\Domain\Embedding\VectorStoreInterface;
use Ai\Domain\Repositories\WebMonitorRepositoryInterface;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Infrastructure\Listeners\CheckWebMonitors;
use Ai\Infrastructure\Services\WebResearch\WebResearchResponse;
use Ai\Infrastructure\Services\WebResearch\WebResearchUrlGuard;
use ArrayIterator;
use Cron\Domain\Events\CronEvent;
use Dataset\Domain\Entities\AbstractDataUnitEntity;
use Dataset\Domain\Exceptions\DataUnitNotFoundException;
use Dataset\Domain\Repositories\DataUnitRepositoryInterface;
use Dataset\Domain\ValueObjects\Scope;
use Dataset\Domain\ValueObjects\SortParameter;
use Dataset\Domain\ValueObjects\Type;
use Iterator;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\MaxResults;
use Shared\Domain\ValueObjects\SortDirection;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryWorkFolderLinkRepository;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;

require_once __DIR__ . '/RecordingWebResearchProvider.php';

final class WebMonitorCronTest extends TestCase
{
    public function testCronUpdatesMonitorHashSummaryAndFlushes(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $monitor = new WebMonitorEntity($workspace, $user, 'https://example.com/watch');
        $provider = new RecordingWebResearchProvider(
            scrapeResponse: new WebResearchResponse([
                'success' => true,
                'data' => ['summary' => 'New page summary'],
                'creditsUsed' => 4,
            ], creditsUsed: 4)
        );

        $repo = new class ($monitor) implements WebMonitorRepositoryInterface {
            public bool $flushed = false;

            public function __construct(private WebMonitorEntity $monitor)
            {
            }
            public function add(WebMonitorEntity $monitor): static
            {
                return $this;
            }
            public function remove(WebMonitorEntity $monitor): static
            {
                return $this;
            }
            public function ofId(Id $id): WebMonitorEntity
            {
                return $this->monitor;
            }
            public function dueActive(int $limit = 20): Iterator
            {
                yield $this->monitor;
            }
            public function filterByFolder(WorkFolderEntity $folder): static
            {
                return $this;
            }
            public function getIterator(): Iterator
            {
                yield $this->monitor;
            }
            public function slice(int $start, int $size = 20): static
            {
                return $this;
            }
            public function count(): int
            {
                return 1;
            }
            public function flush(): void
            {
                $this->flushed = true;
            }
            public function setMaxResults(\Shared\Domain\ValueObjects\MaxResults $maxResults): static
            {
                return $this;
            }
        };

        (new CheckWebMonitors($repo, $provider))(new CronEvent());

        self::assertTrue($repo->flushed);
        self::assertSame(hash('sha256', 'New page summary'), $monitor->getLastHash());
        self::assertSame('New page summary', $monitor->getLastSummary());
        self::assertSame(WebMonitorEntity::STATUS_ACTIVE, $monitor->getStatus());
    }

    public function testCronCreatesFolderSourceWhenTrackedPageChanges(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Research', $user);
        $monitor = new WebMonitorEntity(
            $workspace,
            $user,
            'https://example.com/watch',
            frequencyMinutes: 60,
            folder: $folder
        );
        $monitor->markChecked('previous-hash', 'Previous summary');

        $provider = new RecordingWebResearchProvider(
            scrapeResponse: new WebResearchResponse([
                'success' => true,
                'data' => [
                    'summary' => '',
                    'metadata' => ['title' => 'Changed page'],
                ],
                'creditsUsed' => 2,
            ], creditsUsed: 2)
        );

        $links = new InMemoryWorkFolderLinkRepository();
        $dataUnits = new WebMonitorCronDataUnitRepository();
        $ingestion = new WebIngestionService(
            $provider,
            new WebResearchUrlGuard(),
            $dataUnits,
            $links,
            $this->createMock(AiServiceFactoryInterface::class),
            $this->createMock(VectorStoreInterface::class),
            $this->createMock(EventDispatcherInterface::class),
        );

        $repo = new class ($monitor) implements WebMonitorRepositoryInterface {
            public function __construct(private WebMonitorEntity $monitor)
            {
            }
            public function add(WebMonitorEntity $monitor): static
            {
                return $this;
            }
            public function remove(WebMonitorEntity $monitor): static
            {
                return $this;
            }
            public function ofId(Id $id): WebMonitorEntity
            {
                return $this->monitor;
            }
            public function dueActive(int $limit = 20): Iterator
            {
                yield $this->monitor;
            }
            public function filterByFolder(WorkFolderEntity $folder): static
            {
                return $this;
            }
            public function getIterator(): Iterator
            {
                yield $this->monitor;
            }
            public function slice(int $start, int $size = 20): static
            {
                return $this;
            }
            public function count(): int
            {
                return 1;
            }
            public function flush(): void
            {
            }
            public function setMaxResults(MaxResults $maxResults): static
            {
                return $this;
            }
        };

        (new CheckWebMonitors($repo, $provider, $ingestion))(new CronEvent());

        self::assertSame(1, $links->count());
        self::assertSame(1, $dataUnits->count());

        $link = iterator_to_array($links->getIterator(), false)[0];
        self::assertSame('web_monitor', $link->getMetadata()['origin']);
        self::assertSame((string) $monitor->getId(), $link->getMetadata()['monitor_id']);
    }
}

// phpcs:disable PSR1.Classes.ClassDeclaration.MultipleClasses
final class WebMonitorCronDataUnitRepository implements DataUnitRepositoryInterface
{
    /** @var array<string,AbstractDataUnitEntity> */
    private array $units = [];

    public function add(AbstractDataUnitEntity $unit): static
    {
        $this->units[$this->key($unit->getId())] = $unit;

        return $this;
    }

    public function remove(AbstractDataUnitEntity $unit): static
    {
        unset($this->units[$this->key($unit->getId())]);

        return $this;
    }

    public function isInUse(Id|AbstractDataUnitEntity $unit): bool
    {
        return false;
    }

    public function ofId(Id $id): AbstractDataUnitEntity
    {
        $key = $this->key($id);
        if (!isset($this->units[$key])) {
            throw new DataUnitNotFoundException($id);
        }

        return $this->units[$key];
    }

    public function filterByUser(Id|UserEntity $user): static
    {
        return $this;
    }
    public function filterByWorkspace(Id|WorkspaceEntity $workspace): static
    {
        return $this;
    }
    public function filterByAccessScope(Scope $scope, null|Id|UserEntity $user = null, null|Id|WorkspaceEntity $workspace = null): static
    {
        return $this;
    }
    public function filterByType(Type $type): static
    {
        return $this;
    }
    public function search(string $terms): static
    {
        return $this;
    }
    public function sort(SortDirection $dir, ?SortParameter $param = null): static
    {
        return $this;
    }
    public function startingAfter(AbstractDataUnitEntity $cursor): Iterator
    {
        return new ArrayIterator([]);
    }
    public function endingBefore(AbstractDataUnitEntity $cursor): Iterator
    {
        return new ArrayIterator([]);
    }
    public function getIterator(): Iterator
    {
        return new ArrayIterator(array_values($this->units));
    }
    public function slice(int $start, int $size = 20): static
    {
        return $this;
    }
    public function count(): int
    {
        return count($this->units);
    }
    public function flush(): void
    {
    }
    public function setMaxResults(MaxResults $maxResults): static
    {
        return $this;
    }

    private function key(Id $id): string
    {
        return (string) $id->getValue();
    }
}
