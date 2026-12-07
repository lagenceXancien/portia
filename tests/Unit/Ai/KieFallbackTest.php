<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\State;
use Ai\Infrastructure\Services\FalAi\Client as FalClient;
use Ai\Infrastructure\Services\FalAi\ImageWebhookProcessor;
use Ai\Infrastructure\Services\FalAi\QueueItemSynchronizer;
use Ai\Infrastructure\Services\FalAi\VideoWebhookProcessor;
use Ai\Infrastructure\Services\Kie\Client as KieClient;
use Ai\Infrastructure\Services\Kie\KieRelay;
use Ai\Domain\Exceptions\ApiException;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Laminas\Diactoros\Response;
use PHPUnit\Framework\TestCase;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/** When kie.ai does not deliver, fal gets the same request, once, and the user never sees it (06/12). */
final class KieFallbackTest extends TestCase
{
    public function testAFailedKieTaskGoesToFalWithTheSameRequest(): void
    {
        $workspace = $this->createMock(WorkspaceEntity::class);
        $workspace->expects(self::never())->method('unallocate');
        $item = $this->heldByKie($workspace);

        $fal = $this->createMock(FalClient::class);
        $fal->expects(self::once())->method('sendRequest')
            ->with('POST', '/fal-ai/nano-banana-pro', ['prompt' => 'A fox', 'num_images' => 1], [])
            ->willReturn($this->falQueued());

        $this->synchronizer($fal, $this->kieAnswering((object) ['state' => 'fail', 'failCode' => '500']))->sync($item);

        self::assertSame('request-9', $item->getMeta('falai_id'));
        self::assertFalse($item->hasMeta(KieRelay::TASK));
        self::assertFalse($item->hasMeta(KieRelay::FALLBACK));
        self::assertSame(State::QUEUED, $item->getState());
    }

    public function testWhenFalRefusesTooTheCreditComesBack(): void
    {
        $workspace = $this->createMock(WorkspaceEntity::class);
        $workspace->expects(self::once())->method('unallocate');
        $item = $this->heldByKie($workspace);

        $fal = $this->createMock(FalClient::class);
        $fal->method('sendRequest')->willThrowException(new ApiException('fal is down'));

        $this->synchronizer($fal, $this->kieAnswering((object) ['state' => 'fail']))->sync($item);

        self::assertSame(State::FAILED, $item->getState());
    }

    public function testAnOutputThatCannotBeStoredAlsoGoesToFal(): void
    {
        $item = $this->heldByKie($this->createMock(WorkspaceEntity::class));
        $fal = $this->createMock(FalClient::class);
        $fal->expects(self::once())->method('sendRequest')->willReturn($this->falQueued());

        $processor = $this->getMockBuilder(ImageWebhookProcessor::class)->disableOriginalConstructor()->onlyMethods(['__invoke'])->getMock();
        $processor->method('__invoke')->willThrowException(new ApiException('Provider asset did not pass the network security policy.'));

        $kie = $this->kieAnswering((object) ['state' => 'success', 'resultJson' => '{"resultUrls":["https://elsewhere.test/a.png"]}']);
        $this->synchronizer($fal, $kie, $processor)->sync($item);

        self::assertSame('request-9', $item->getMeta('falai_id'));
    }

    public function testASuccessIsStoredWithoutCallingFal(): void
    {
        $item = $this->heldByKie($this->createMock(WorkspaceEntity::class));
        $fal = $this->createMock(FalClient::class);
        $fal->expects(self::never())->method('sendRequest');

        $processor = $this->getMockBuilder(ImageWebhookProcessor::class)->disableOriginalConstructor()->onlyMethods(['__invoke'])->getMock();
        $processor->expects(self::once())->method('__invoke')
            ->with($item, self::callback(fn (\stdClass $p) => $p->payload->images[0]->url === 'https://tempfile.aiquickdraw.com/a.png'));

        $kie = $this->kieAnswering((object) ['state' => 'success', 'resultJson' => '{"resultUrls":["https://tempfile.aiquickdraw.com/a.png"]}']);
        $this->synchronizer($fal, $kie, $processor)->sync($item);
    }

    public function testAStillRunningTaskIsLeftAlone(): void
    {
        $item = $this->heldByKie($this->createMock(WorkspaceEntity::class));
        $fal = $this->createMock(FalClient::class);
        $fal->expects(self::never())->method('sendRequest');

        $this->synchronizer($fal, $this->kieAnswering((object) ['state' => 'generating']))->sync($item);

        self::assertSame('task-1', $item->getMeta(KieRelay::TASK));
    }

    private function heldByKie(WorkspaceEntity $workspace): ImageEntity
    {
        $item = new ImageEntity($workspace, $this->createMock(UserEntity::class), new Model('fal-ai/nano-banana-pro'));
        $item->addMeta('reserved_credit', 12);
        $item->addMeta(KieRelay::TASK, 'task-1');
        $item->addMeta(KieRelay::FALLBACK, ['endpoint' => '/fal-ai/nano-banana-pro', 'body' => ['prompt' => 'A fox', 'num_images' => 1]]);
        $item->setState(State::QUEUED);

        return $item;
    }

    private function kieAnswering(object $task): KieRelay
    {
        $client = $this->createMock(KieClient::class);
        $client->method('recordInfo')->willReturn($task);

        return new KieRelay($client);
    }

    private function falQueued(): Response
    {
        $response = new Response();
        $response->getBody()->write(json_encode([
            'request_id' => 'request-9',
            'response_url' => 'https://queue.fal.run/model/requests/request-9',
        ], JSON_THROW_ON_ERROR));
        $response->getBody()->rewind();

        return $response;
    }

    private function synchronizer(FalClient $fal, KieRelay $kie, ?ImageWebhookProcessor $processor = null): QueueItemSynchronizer
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('transactional')->willReturnCallback(static fn (\Closure $callback): mixed => $callback());
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);

        return new QueueItemSynchronizer(
            $fal,
            $processor ?? $this->getMockBuilder(ImageWebhookProcessor::class)->disableOriginalConstructor()->onlyMethods(['__invoke'])->getMock(),
            $this->getMockBuilder(VideoWebhookProcessor::class)->disableOriginalConstructor()->onlyMethods(['__invoke'])->getMock(),
            $em,
            null,
            $kie,
        );
    }
}
