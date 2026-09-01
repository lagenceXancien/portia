<?php

declare(strict_types=1);

namespace Tests\Unit\WorkFolder;

use Ai\Application\Services\WebIngestionService;
use Ai\Domain\Embedding\VectorStoreInterface;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Infrastructure\Services\WebResearch\WebResearchResponse;
use Ai\Infrastructure\Services\WebResearch\WebResearchUrlGuard;
use ArrayIterator;
use Dataset\Domain\Entities\AbstractDataUnitEntity;
use Dataset\Domain\Entities\LinkUnitEntity;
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
use Tests\Unit\Ai\RecordingWebResearchProvider;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderLinkType;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;

require_once dirname(__DIR__) . '/Ai/RecordingWebResearchProvider.php';

final class WorkFolderWebImportTest extends TestCase
{
    public function testPreviewMapsWebsiteUrlsWithControlledOptions(): void
    {
        $provider = new RecordingWebResearchProvider(
            mapResponse: new WebResearchResponse([
                'success' => true,
                'links' => [
                    ['url' => 'https://example.com/a', 'title' => 'A'],
                    'https://example.com/b',
                ],
                'creditsUsed' => 1,
            ], creditsUsed: 1)
        );

        $service = $this->service($provider);

        $preview = $service->preview('https://example.com', [
            'search' => 'blog',
            'limit' => 50,
            'sitemap' => true,
            'include_subdomains' => true,
            'ignore_query_parameters' => true,
        ]);

        self::assertSame('https://example.com', $provider->lastMapPayload['url']);
        self::assertSame('blog', $provider->lastMapPayload['search']);
        self::assertTrue($provider->lastMapPayload['sitemap']);
        self::assertTrue($provider->lastMapPayload['includeSubdomains']);
        self::assertTrue($provider->lastMapPayload['ignoreQueryParameters']);
        self::assertSame('https://example.com/a', $preview['links'][0]['url']);
        self::assertSame('https://example.com/b', $preview['links'][1]['url']);
    }

    public function testImportsSelectedUrlAsFolderSourceAndDeduplicates(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Research', $user);
        $provider = new RecordingWebResearchProvider(
            scrapeResponse: new WebResearchResponse([
                'success' => true,
                'data' => [
                    'metadata' => ['title' => 'Imported page'],
                    'summary' => '',
                ],
                'creditsUsed' => 2,
            ], creditsUsed: 2)
        );
        $links = new InMemoryWorkFolderLinkRepository();

        $dataUnits = new InMemoryWebImportDataUnitRepository();

        $service = $this->service($provider, $dataUnits, $links);
        $results = $service->importUrls($folder, $user, ['https://example.com/page']);

        self::assertSame('created', $results[0]['status']);
        self::assertSame('Imported page', $results[0]['title']);
        self::assertSame(1, $dataUnits->count());
        self::assertSame(1, $dataUnits->flushes);
        self::assertSame(1, $links->count());

        $link = iterator_to_array($links->getIterator(), false)[0];
        self::assertSame(WorkFolderLinkType::SOURCE, $link->getType());
        self::assertSame('https://example.com/page', $link->getMetadata()['source_url']);

        $duplicate = $service->importUrls($folder, $user, ['https://example.com/page?utm_source=test']);
        self::assertSame('already_linked', $duplicate[0]['status']);
        self::assertSame(2, $dataUnits->flushes);
        self::assertSame(1, $links->count());
    }

    private function service(
        RecordingWebResearchProvider $provider,
        ?DataUnitRepositoryInterface $dataUnits = null,
        ?InMemoryWorkFolderLinkRepository $links = null,
    ): WebIngestionService {
        return new WebIngestionService(
            $provider,
            new WebResearchUrlGuard(),
            $dataUnits ?? $this->createMock(DataUnitRepositoryInterface::class),
            $links ?? new InMemoryWorkFolderLinkRepository(),
            $this->createMock(AiServiceFactoryInterface::class),
            $this->createMock(VectorStoreInterface::class),
            $this->createMock(EventDispatcherInterface::class),
        );
    }
}

// phpcs:disable PSR1.Classes.ClassDeclaration.MultipleClasses
final class InMemoryWebImportDataUnitRepository implements DataUnitRepositoryInterface
{
    /** @var array<string,AbstractDataUnitEntity> */
    private array $units = [];

    public int $flushes = 0;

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
        $this->flushes++;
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
