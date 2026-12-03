<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\Exceptions\ApiException;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\State;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\FalAi\Client as FalClient;
use Ai\Infrastructure\Services\FalAi\Helper as FalHelper;
use Ai\Infrastructure\Services\FalAi\ImageGeneratorService as FalImageService;
use Ai\Infrastructure\Services\FalAi\KlingVoiceService;
use Ai\Infrastructure\Services\FalAi\QueueItemSynchronizer as FalQueue;
use Ai\Infrastructure\Services\FalAi\VideoService as FalVideoService;
use Ai\Infrastructure\Services\FalAi\VideoWebhookProcessor as FalVideoWebhookProcessor;
use Ai\Infrastructure\Services\InputMediaStore;
use Ai\Infrastructure\Services\Luma\Client as LumaClient;
use Ai\Infrastructure\Services\Luma\VideoService as LumaVideoService;
use Ai\Infrastructure\Services\OpenAi\Client as OpenAiClient;
use Ai\Infrastructure\Services\OpenAi\VideoService as OpenAiVideoService;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderMediaFetcher;
use Ai\Infrastructure\Services\xAi\Client as XaiClient;
use Ai\Infrastructure\Services\xAi\VideoService as XaiVideoService;
use Billing\Domain\Services\BillingService;
use Billing\Domain\Services\ByokCreditEligibility;
use Billing\Domain\Services\UsageWindowService;
use Billing\Domain\Services\WorkspaceCreditLedger;
use Billing\Domain\ValueObjects\CreditCount;
use Cron\Domain\Events\CronEvent;
use Cron\Infrastructure\Listeners\EndFailedGenerations;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\UnitOfWork;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFile;
use PHPUnit\Framework\TestCase;
use Presentation\Security\CanonicalPublicUrl;
use Psr\EventDispatcher\EventDispatcherInterface;
use ReflectionClass;
use ReflectionProperty;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\Services\ModelRegistry;
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * #703: every release of a generation's reservation follows the billing
 * rules (BillingService::release(): nothing for a workspace whose credits are
 * not deducted, the balance changed under the row lock), the item only
 * records what was really reserved, and a failed generation is never charged,
 * even a Luma job whose 2xx reply could not be read (owner's decision, 03/12).
 *
 * The workspace rows live in a small fake database: the credit ledger rereads
 * them under its "lock", and flush() writes the entities back, as Doctrine
 * would at the end of a request or a cron run.
 */
final class CreditReleaseBillingRulesTest extends TestCase
{
    /** @var array<string,array{credit:float|null,allocated:float}> rows by workspace id */
    private array $rows = [];

    /** @var array<string,WorkspaceEntity> */
    private array $stored = [];

    /** @var array<int,array<string,float|null>> what "Doctrine" last knew of each row */
    private array $known = [];

    /** @var list<WorkspaceEntity> workspaces that use their own provider key */
    private array $ownKey = [];

    private EntityManagerInterface $em;

    /** @var (callable(): void)|null called on each flush, before the rows are written */
    private $onFlush = null;

    protected function setUp(): void
    {
        $this->em = $this->entityManager();
    }

    // ---- The cron (EndFailedGenerations) -------------------------------

    public function testTheCronLeavesTheReservationsOfAProviderKeyWorkspaceAlone(): void
    {
        [$user, $workspace] = $this->workspace(allocated: 150, ownKey: true);
        // A Sora video left hanging: nothing was reserved for it (the workspace
        // pays OpenAI itself), but the adapter wrote the estimate in its meta.
        $stuck = $this->video($workspace, $user, 'sora-2', '-2 hours', reserved: 100);

        $this->runCron([$stuck]);

        self::assertSame(State::FAILED, $stuck->getState());
        self::assertSame(150.0, $this->allocated($workspace), 'The 150 held by other jobs stay held.');
    }

    public function testTheCronAndALateWebhookReleaseTheReservationOnce(): void
    {
        [$user, $workspace] = $this->workspace(allocated: 250);
        $lost = $this->video($workspace, $user, 'fal-ai/veo3.1/fast', '-25 hours', reserved: 100, falId: 'fal-lost');

        $this->runCron([$lost]);
        self::assertSame(State::FAILED, $lost->getState());
        self::assertSame(150.0, $this->allocated($workspace), 'The cron hands the 100 back.');

        // fal reports the failure afterwards, then the cron runs again.
        $this->falWebhook()($lost, (object) ['status' => 'ERROR', 'error' => 'lost']);
        $this->runCron([$lost]);

        self::assertSame(150.0, $this->allocated($workspace), 'Released once, not three times.');
    }

    public function testTheWebhookAndALaterCronReleaseTheReservationOnce(): void
    {
        [$user, $workspace] = $this->workspace(allocated: 250);
        $video = $this->video($workspace, $user, 'fal-ai/veo3.1/fast', '-2 hours', reserved: 100, falId: 'fal-empty');

        $this->falWebhook()($video, (object) ['status' => 'COMPLETED', 'payload' => (object) []]);
        $this->em->flush();
        self::assertSame(State::FAILED, $video->getState());
        self::assertSame(150.0, $this->allocated($workspace), 'The webhook hands the 100 back.');

        $this->runCron([$video]);
        $this->falWebhook()($video, (object) ['status' => 'COMPLETED', 'payload' => (object) []]);
        $this->em->flush();

        self::assertSame(150.0, $this->allocated($workspace), 'Released once.');
    }

    public function testTheCronNoLongerOverwritesAReservationMadeMeanwhile(): void
    {
        [$user, $workspace] = $this->workspace(allocated: 100);
        $lost = $this->video($workspace, $user, 'fal-ai/veo3.1/fast', '-25 hours', reserved: 100, falId: 'fal-lost');
        // Another request reserves 200 once this run has loaded the workspace.
        $this->rows[$this->key($workspace)]['allocated'] += 200;

        $this->runCron([$lost]);

        self::assertSame(200.0, $this->allocated($workspace), 'Only this job\'s 100 leaves; the 200 stay.');
    }

    public function testTheCronDoesNotReleaseAMissionTakeOnTheWorkspace(): void
    {
        [$user, $workspace] = $this->workspace(allocated: 150);
        $take = $this->video($workspace, $user, 'fal-ai/veo3.1/fast', '-2 hours', reserved: 100);
        $take->addMeta('paid_by_mission', 'mission-1');

        $this->runCron([$take]);

        self::assertSame(State::FAILED, $take->getState());
        self::assertSame(150.0, $this->allocated($workspace), 'The mission paid for it, not the workspace.');
    }

    public function testTheCronReleasesExactlyWhatEachItemReserved(): void
    {
        [$user, $workspace] = $this->workspace(allocated: 190);
        // 40 reserved by this one, nothing by the other (it recorded 0).
        $some = $this->video($workspace, $user, 'fal-ai/veo3.1/fast', '-2 hours', reserved: 40);
        $none = $this->video($workspace, $user, 'fal-ai/veo3.1/fast', '-2 hours', reserved: 0);

        $this->runCron([$some, $none]);

        self::assertSame(State::FAILED, $none->getState());
        self::assertSame(150.0, $this->allocated($workspace), 'Only the 40 leave; the 150 of other jobs stay.');
    }

    public function testTheCronWritesTheFailureNoLaterThanTheRelease(): void
    {
        [$user, $workspace] = $this->workspace(allocated: 250);
        $lost = $this->video($workspace, $user, 'fal-ai/veo3.1/fast', '-2 hours', reserved: 100);
        // The flush that writes the released credits writes every pending
        // change with them: the item must be failed by then, or a run that
        // stops before its last flush leaves it in flight, released, and the
        // next run releases it again.
        $statesWithTheRelease = [];
        $this->onFlush = function () use ($workspace, $lost, &$statesWithTheRelease): void {
            $allocated = (float) $workspace->getAllocatedCreditCount()->value;
            if ($allocated !== $this->known[spl_object_id($workspace)]['allocated.value']) {
                $statesWithTheRelease[] = $lost->getState();
            }
        };

        $this->runCron([$lost]);

        self::assertSame(150.0, $this->allocated($workspace));
        self::assertSame([State::FAILED], $statesWithTheRelease);
    }

    // ---- The fal video webhook ------------------------------------------

    public function testAFalVideoWithoutOutputNoLongerOverwritesAReservationMadeMeanwhile(): void
    {
        [$user, $workspace] = $this->workspace(allocated: 100);
        $video = $this->video($workspace, $user, 'fal-ai/veo3.1/fast', '-2 minutes', reserved: 100, falId: 'fal-1');
        $this->rows[$this->key($workspace)]['allocated'] += 200;

        $this->falWebhook()($video, (object) ['status' => 'COMPLETED', 'payload' => (object) []]);
        $this->em->flush();

        self::assertSame(State::FAILED, $video->getState());
        self::assertSame(200.0, $this->allocated($workspace));
    }

    public function testAFalVideoWithoutOutputPaidByAMissionLeavesTheWorkspaceAlone(): void
    {
        [$user, $workspace] = $this->workspace(allocated: 150);
        $take = $this->video($workspace, $user, 'fal-ai/veo3.1/fast', '-2 minutes', reserved: 100, falId: 'fal-1');
        $take->addMeta('paid_by_mission', 'mission-1');

        $this->falWebhook()($take, (object) ['status' => 'COMPLETED', 'payload' => (object) []]);
        $this->em->flush();

        self::assertSame(State::FAILED, $take->getState());
        self::assertSame(150.0, $this->allocated($workspace));
    }

    // ---- What the adapters record ---------------------------------------

    public function testASoraVideoOnTheWorkspaceKeyRecordsNothingReserved(): void
    {
        [$user, $workspace] = $this->workspace(allocated: 150, ownKey: true);

        $video = $this->openAiVideo()->generateVideo($workspace, $user, new Model('sora-2'), ['prompt' => 'A fox']);
        $this->em->flush();

        self::assertSame(0.0, (float) $video->getMeta('reserved_credit'));
        self::assertSame(150.0, $this->allocated($workspace));

        // So even a release that ignored the key could not lower the others' 150.
        $workspace->unallocate(new CreditCount((float) $video->getMeta('reserved_credit')));
        $this->em->flush();
        self::assertSame(150.0, $this->allocated($workspace));
    }

    public function testASoraVideoOnPlatformCreditsRecordsItsReservation(): void
    {
        [$user, $workspace] = $this->workspace(allocated: 0);

        $video = $this->openAiVideo()->generateVideo($workspace, $user, new Model('sora-2'), ['prompt' => 'A fox']);
        $this->em->flush();

        self::assertSame(100.0, (float) $video->getMeta('reserved_credit'));
        self::assertSame(100.0, $this->allocated($workspace));
    }

    public function testAFalVideoOrderedForAMissionRecordsNothingReserved(): void
    {
        [$user, $workspace] = $this->workspace(allocated: 150);
        $billing = $this->billing();
        $service = $this->falVideo($billing);

        $take = $billing->paidElsewhere(fn () => $service->generateVideo(
            $workspace,
            $user,
            new Model('fal-ai/veo3.1/fast'),
            ['prompt' => 'A fox'],
        ));
        $this->em->flush();

        self::assertSame(0.0, (float) $take->getMeta('reserved_credit'));
        self::assertSame(150.0, $this->allocated($workspace));

        $paid = $service->generateVideo($workspace, $user, new Model('fal-ai/veo3.1/fast'), ['prompt' => 'A fox']);
        $this->em->flush();
        self::assertSame(100.0, (float) $paid->getMeta('reserved_credit'));
        self::assertSame(250.0, $this->allocated($workspace));
    }

    public function testAFalImageOrderedForAMissionRecordsNothingReserved(): void
    {
        [$user, $workspace] = $this->workspace(allocated: 150);
        $billing = $this->billing();
        $client = $this->createMock(FalClient::class);
        $client->method('sendRequest')->willReturnCallback(fn () => $this->response(
            '{"request_id":"fal-2","response_url":"https://queue.fal.run/fal-ai/flux-2/requests/fal-2"}',
        ));
        $service = new FalImageService(
            $client,
            new FalHelper('example.test', '1'),
            $this->estimate(100),
            $this->createMock(CdnInterface::class),
            $this->registry($this->directory()),
            $this->em,
            false,
            true,
            'test-key',
            $billing,
        );

        $take = $billing->paidElsewhere(fn () => $service->generateImage($workspace, $user, new Model('fal-ai/flux-2'), ['prompt' => 'A fox']));
        $this->em->flush();
        self::assertSame(0.0, (float) $take->getMeta('reserved_credit'));
        self::assertSame(150.0, $this->allocated($workspace));

        $paid = $service->generateImage($workspace, $user, new Model('fal-ai/flux-2'), ['prompt' => 'A fox']);
        $this->em->flush();
        self::assertSame(100.0, (float) $paid->getMeta('reserved_credit'));
        self::assertSame(250.0, $this->allocated($workspace));
    }

    public function testLumaAndXaiVideosOrderedForAMissionRecordNothingReserved(): void
    {
        [$user, $workspace] = $this->workspace(allocated: 150);
        $billing = $this->billing();
        $luma = $this->createMock(LumaClient::class);
        $luma->method('sendRequest')->willReturnCallback(fn () => $this->response('{"id":"gen-1"}'));
        $xai = $this->createMock(XaiClient::class);
        $xai->method('sendRequest')->willReturnCallback(fn () => $this->response('{"request_id":"req-1"}'));
        $grok = new XaiVideoService(
            $xai,
            $this->estimate(100),
            $this->registry([['key' => 'xai', 'models' => [['key' => 'grok-imagine-video', 'type' => 'video', 'enabled' => true]]]]),
            $billing,
            $this->em,
            new CanonicalPublicUrl('app.example.test', true),
            'xai-webhook-secret',
            true,
        );
        $orders = [
            'luma' => fn () => $this->lumaVideo($luma, $billing)->generateVideo($workspace, $user, new Model('luma/ray-1-6'), ['prompt' => 'A fox']),
            'xai' => fn () => $grok->generateVideo($workspace, $user, new Model('grok-imagine-video'), ['prompt' => 'A fox']),
        ];

        foreach ($orders as $provider => $order) {
            $take = $billing->paidElsewhere($order);
            $this->em->flush();
            self::assertSame(0.0, (float) $take->getMeta('reserved_credit'), $provider);
            self::assertSame(150.0, $this->allocated($workspace), $provider);
        }

        $paid = $orders['xai']();
        $this->em->flush();
        self::assertSame(100.0, (float) $paid->getMeta('reserved_credit'));
        self::assertSame(250.0, $this->allocated($workspace));
    }

    // ---- Luma video: a reply that cannot be read ------------------------

    public function testALumaJobAcceptedWithAnUnreadableReplyIsHandedBack(): void
    {
        [$user, $workspace] = $this->workspace(allocated: 0);
        $client = $this->createMock(LumaClient::class);
        $client->method('sendRequest')->willReturn($this->response('<html>gateway</html>'));
        $cdn = $this->createMock(CdnInterface::class);
        $cdn->method('generatePath')->willReturn('temporary/frame.png');
        $cdn->method('getUrl')->willReturn('https://cdn.test/temporary/frame.png');
        $cdn->expects(self::once())->method('write');
        $cdn->expects(self::once())->method('delete')->with('provider-input/luma/temporary/frame.png');

        try {
            $this->lumaVideo($client, cdn: $cdn)->generateVideo(
                $workspace,
                $user,
                new Model('luma/ray-1-6'),
                ['prompt' => 'A fox', 'frames' => [$this->uploadedPng()]],
            );
            self::fail('The unreadable reply is reported.');
        } catch (ApiException) {
        }
        $this->em->flush();

        // A failed generation is never charged (owner's decision, 03/12): the
        // reservation goes back, nothing is consumed, the public input goes.
        self::assertSame(1000.0, $this->credit($workspace), 'Nothing is charged.');
        self::assertSame(0.0, $this->allocated($workspace), 'The reservation is handed back.');
    }

    public function testALumaRequestRefusedHandsTheReservationBack(): void
    {
        [$user, $workspace] = $this->workspace(allocated: 0);
        $client = $this->createMock(LumaClient::class);
        $client->method('sendRequest')->willThrowException(new ApiException('Bad request // 400'));

        try {
            $this->lumaVideo($client)->generateVideo($workspace, $user, new Model('luma/ray-1-6'), ['prompt' => 'A fox']);
            self::fail('The refusal is reported.');
        } catch (ApiException) {
        }
        $this->em->flush();

        self::assertSame(1000.0, $this->credit($workspace));
        self::assertSame(0.0, $this->allocated($workspace));
    }

    public function testALumaJobAcceptedRecordsItsReservation(): void
    {
        [$user, $workspace] = $this->workspace(allocated: 0);
        $client = $this->createMock(LumaClient::class);
        $client->method('sendRequest')->willReturn($this->response('{"id":"gen-1"}'));

        $video = $this->lumaVideo($client)->generateVideo($workspace, $user, new Model('luma/ray-1-6'), ['prompt' => 'A fox']);
        $this->em->flush();

        self::assertSame(100.0, (float) $video->getMeta('reserved_credit'));
        self::assertSame(100.0, $this->allocated($workspace));
        self::assertSame(1000.0, $this->credit($workspace));
    }

    // ---- Helpers ---------------------------------------------------------

    /** @return array{0:UserEntity,1:WorkspaceEntity} */
    private function workspace(float $allocated, bool $ownKey = false): array
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        if ($allocated > 0) {
            $workspace->allocate(new CreditCount($allocated));
        }
        $this->stored[$this->key($workspace)] = $workspace;
        $this->rows[$this->key($workspace)] = ['credit' => 1000.0, 'allocated' => $allocated];
        $this->known[spl_object_id($workspace)] = ['creditCount.value' => 1000.0, 'allocated.value' => $allocated];
        if ($ownKey) {
            $this->ownKey[] = $workspace;
        }

        return [$user, $workspace];
    }

    private function video(
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $model,
        string $age,
        float $reserved,
        ?string $falId = null,
    ): VideoEntity {
        $video = new VideoEntity($workspace, $user, new Model($model));
        $video->setState(State::QUEUED);
        $video->addMeta('reserved_credit', $reserved);
        if ($falId !== null) {
            $video->addMeta('falai_id', $falId);
        }
        (new ReflectionProperty(AbstractLibraryItemEntity::class, 'createdAt'))
            ->setValue($video, new \DateTimeImmutable($age));

        return $video;
    }

    /** One cron run over $items, as ListLibraryItemsCommand selects them, then its flush. */
    private function runCron(array $items): void
    {
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->method('dispatch')->willReturnCallback(fn () => new \ArrayIterator(array_values(array_filter(
            $items,
            static fn (AbstractLibraryItemEntity $item) => in_array($item->getState(), [State::DRAFT, State::QUEUED, State::PROCESSING], true),
        ))));
        // fal still has the job in its queue: only the 24 h ceiling ends it.
        $fal = $this->createMock(FalQueue::class);
        $fal->method('sync')->willReturnArgument(0);

        (new EndFailedGenerations($dispatcher, $this->billing(), $this->em, $fal))(new CronEvent());
        $this->em->flush();
    }

    private function falWebhook(): FalVideoWebhookProcessor
    {
        return new FalVideoWebhookProcessor(
            $this->createMock(FalClient::class),
            (new ReflectionClass(ProviderMediaFetcher::class))->newInstanceWithoutConstructor(),
            $this->createMock(CdnInterface::class),
            $this->createMock(CostCalculator::class),
            $this->billing(),
        );
    }

    private function openAiVideo(): OpenAiVideoService
    {
        $client = $this->createMock(OpenAiClient::class);
        $client->method('sendRequest')->willReturnCallback(fn () => $this->response('{"id":"video_1"}'));

        return new OpenAiVideoService(
            $client,
            $this->estimate(100),
            $this->createMock(CdnInterface::class),
            (new ReflectionClass(InputMediaStore::class))->newInstanceWithoutConstructor(),
            $this->registry([
                ['key' => 'openai', 'models' => [['key' => 'sora-2', 'type' => 'video', 'enabled' => true]]],
            ]),
            $this->billing(),
            $this->em,
            new StreamFactory(),
        );
    }

    private function falVideo(BillingService $billing): FalVideoService
    {
        $client = $this->createMock(FalClient::class);
        $client->method('sendRequest')->willReturnCallback(fn () => $this->response(
            '{"request_id":"fal-1","response_url":"https://queue.fal.run/fal-ai/veo3.1/requests/fal-1"}',
        ));
        return new FalVideoService(
            $client,
            new FalHelper('example.test', '1'),
            $this->estimate(100),
            $this->registry($this->directory()),
            $this->createMock(CdnInterface::class),
            $this->em,
            $this->createMock(KlingVoiceService::class),
            $billing,
        );
    }

    /** The real cards: fal reads its endpoints from them. */
    private function directory(): array
    {
        return json_decode(
            (string) file_get_contents(dirname(__DIR__, 3) . '/config/registry/base.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        )['directory'];
    }

    private function lumaVideo(
        LumaClient $client,
        ?BillingService $billing = null,
        ?CdnInterface $cdn = null,
    ): LumaVideoService {
        return new LumaVideoService(
            $client,
            $this->estimate(100),
            $cdn ?? $this->createMock(CdnInterface::class),
            $billing ?? $this->billing(),
            $this->em,
        );
    }

    /** The real billing rules, with the row lock of the fake database. */
    private function billing(): BillingService
    {
        // As ByokCreditEligibility: the workspace's own key covers only its
        // provider's models (OpenAI here), and a call without a model deducts.
        $byok = $this->createMock(ByokCreditEligibility::class);
        $byok->method('willDeductCredits')->willReturnCallback(
            fn (WorkspaceEntity $workspace, ?Model $model) => !(
                in_array($workspace, $this->ownKey, true)
                && $model !== null
                && str_starts_with($model->value, 'sora-')
            ),
        );

        return new BillingService(
            new UsageWindowService(),
            $byok,
            $this->createMock(EventDispatcherInterface::class),
            ledger: new WorkspaceCreditLedger($this->em),
        );
    }

    private function estimate(float $credits): CostCalculator
    {
        $calc = $this->createMock(CostCalculator::class);
        $calc->method('estimate')->willReturn(new CreditCount($credits));

        return $calc;
    }

    private function registry(array $directory): ModelRegistry
    {
        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetGet')->willReturnCallback(fn ($key) => $key === 'directory' ? $directory : null);
        $registry->method('offsetExists')->willReturnCallback(fn ($key) => $key === 'directory');

        return $registry;
    }

    private function uploadedPng(): UploadedFile
    {
        $image = imagecreatetruecolor(1, 1);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
        ob_start();
        imagepng($image);
        $contents = ob_get_clean();
        imagedestroy($image);
        if (!is_string($contents)) {
            self::fail('Could not create a PNG fixture.');
        }

        return new UploadedFile(
            (new StreamFactory())->createStream($contents),
            strlen($contents),
            UPLOAD_ERR_OK,
            'frame.png',
            'image/png',
        );
    }

    private function response(string $body): Response
    {
        $response = new Response();
        $response->getBody()->write($body);
        $response->getBody()->rewind();

        return $response;
    }

    private function key(WorkspaceEntity $workspace): string
    {
        return $workspace->getId()->getValue()->getBytes();
    }

    private function allocated(WorkspaceEntity $workspace): float
    {
        return (float) $this->rows[$this->key($workspace)]['allocated'];
    }

    private function credit(WorkspaceEntity $workspace): float
    {
        return (float) $this->rows[$this->key($workspace)]['credit'];
    }

    /**
     * Stored workspaces: the ledger rereads their row under the lock, and
     * flush() writes back what changed since Doctrine last knew the row, as
     * Doctrine's change tracking does.
     */
    private function entityManager(): EntityManagerInterface
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        // The cron now decides inside a transaction: run the closure as DBAL does.
        $connection->method('transactional')->willReturnCallback(
            static fn (\Closure $work) => $work($connection),
        );
        $connection->method('fetchAssociative')->willReturnCallback(function (string $sql, array $params): array {
            $row = $this->rows[$params[0]];

            return [
                'credit_count' => $row['credit'],
                'allocated_credit_count' => $row['allocated'],
                'usage_session_credit_count' => 0,
                'usage_session_resets_at' => null,
            ];
        });

        $unitOfWork = $this->createMock(UnitOfWork::class);
        $unitOfWork->method('isScheduledForInsert')->willReturn(false);
        // The cron checks that the generation's row still exists: it does here.
        $persister = $this->createMock(\Doctrine\ORM\Persisters\Entity\EntityPersister::class);
        $persister->method('exists')->willReturn(true);
        $unitOfWork->method('getEntityPersister')->willReturn($persister);
        $unitOfWork->method('setOriginalEntityProperty')->willReturnCallback(
            function (int $oid, string $field, mixed $value): void {
                $this->known[$oid][$field] = $value === null ? null : (float) $value;
            },
        );

        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('contains')->willReturnCallback(
            fn (object $entity) => $entity instanceof AbstractLibraryItemEntity
                || ($entity instanceof WorkspaceEntity && isset($this->stored[$this->key($entity)])),
        );
        $em->method('isOpen')->willReturn(true);
        $em->method('getConnection')->willReturn($connection);
        $em->method('getUnitOfWork')->willReturn($unitOfWork);
        $em->method('flush')->willReturnCallback(function (): void {
            if ($this->onFlush !== null) {
                ($this->onFlush)();
            }
            foreach ($this->stored as $key => $workspace) {
                $oid = spl_object_id($workspace);
                $credit = $workspace->getCreditCount()->value;
                $credit = $credit === null ? null : (float) $credit;
                $allocated = (float) $workspace->getAllocatedCreditCount()->value;
                if ($credit !== $this->known[$oid]['creditCount.value']) {
                    $this->rows[$key]['credit'] = $credit;
                    $this->known[$oid]['creditCount.value'] = $credit;
                }
                if ($allocated !== $this->known[$oid]['allocated.value']) {
                    $this->rows[$key]['allocated'] = $allocated;
                    $this->known[$oid]['allocated.value'] = $allocated;
                }
            }
        });

        return $em;
    }
}
