<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\State;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\FalAi\Client as FalAiClient;
use Ai\Infrastructure\Services\FalAi\Helper;
use Ai\Infrastructure\Services\FalAi\KlingVoiceService;
use Ai\Infrastructure\Services\FalAi\VideoService;
use Ai\Infrastructure\Services\FalAi\VideoWebhookProcessor;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderMediaFetcher;
use Billing\Domain\Services\BillingService;
use Billing\Domain\ValueObjects\CreditCount;
use Doctrine\ORM\EntityManagerInterface;
use File\Domain\Entities\FileEntity;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFile;
use Option\Infrastructure\OptionResolver;
use PHPUnit\Framework\TestCase;
use Presentation\Services\StudioModels;
use ReflectionClass;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\Services\ModelRegistry;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * B2 step 5 (10/11): MiniMax H3 bills each reference picture past the fifth ($0.08), H3 Max each
 * 1,000 reference tokens past 4,096 ($0.02, prorated). The real cards of config/registry/base.json,
 * priced by the real CostCalculator, with the catalogue's default rates (1,100 credits per dollar).
 */
final class MiniMaxH3ReferencePricingTest extends TestCase
{
    /** The admin's per-second rates: the references are priced on top of them. */
    private const RATES = ['minimax/h3' => 10, 'minimax/h3-max' => 20];

    public function testH3BillsEachReferencePicturePastTheFifth(): void
    {
        $calc = $this->calc();
        // 15 s at the admin's 10 credits a second.
        $base = 15 * 10;

        foreach ([0 => 0, 1 => 0, 5 => 0, 6 => 1, 9 => 4] as $images => $extras) {
            $params = ['duration' => '15', 'resolution' => '480P', 'media_reference_images' => $this->refs($images)];
            self::assertEqualsWithDelta($extras * 88, (float) $calc->referenceExtra('minimax/h3', $params)->value, 0.0001, "{$images} pictures");
            self::assertEqualsWithDelta($base + $extras * 88, (float) $calc->estimate('minimax/h3', params: $params)->value, 0.0001, "{$images} pictures, estimate");
        }

        // Every picture counts, whatever its shape: H3 bills a picture, not tokens.
        $params = ['duration' => '5', 'media_reference_images' => [$this->png(1920, 1080), $this->png(800, 800), ...$this->refs(5)]];
        self::assertEqualsWithDelta(2 * 88, (float) $calc->referenceExtra('minimax/h3', $params)->value, 0.0001);

        // A sound or a clip is no picture: nothing past the five pictures.
        $params = ['duration' => '5', 'media_reference_images' => $this->refs(5), 'media_reference_videos' => [$this->opaque('a.mp4', 'video/mp4')], 'media_reference_audios' => [$this->opaque('a.mp3', 'audio/mpeg')]];
        self::assertEqualsWithDelta(0.0, (float) $calc->referenceExtra('minimax/h3', $params)->value, 0.0001);
    }

    public function testTheAdminRateReplacesTheCataloguePrice(): void
    {
        $calc = $this->calc(self::RATES + ['minimax/h3-reference-image' => 100, 'minimax/h3-max-reference-tokens' => 30]);

        self::assertEqualsWithDelta(400.0, (float) $calc->referenceExtra('minimax/h3', ['media_reference_images' => $this->refs(9)])->value, 0.0001);
        self::assertEqualsWithDelta(5.12 * 30, (float) $calc->referenceExtra('minimax/h3-max', ['media_reference_images' => $this->refs(9)])->value, 0.0001);
    }

    public function testTheReferenceRateIsNoPriceOfASecond(): void
    {
        // Only the reference rate set: the per-second rate is missing, the model is not priced.
        $calc = $this->calc(['minimax/h3-reference-image' => 88]);

        self::assertFalse($calc->isPriced('minimax/h3'));
        self::assertEqualsWithDelta(0.0, (float) $calc->calculate(5, 'minimax/h3')->value, 0.0001);
    }

    public function testH3MaxBillsTheReferenceTokensPastTheIncludedOnesProrated(): void
    {
        $calc = $this->calc();

        // Four square pictures fill the 4,096 tokens included; nine pass them by 5,120.
        self::assertEqualsWithDelta(0.0, (float) $calc->referenceExtra('minimax/h3-max', ['media_reference_images' => $this->refs(4)])->value, 0.0001);
        $squares = array_map(fn () => $this->png(1024, 1024), range(1, 4));
        self::assertEqualsWithDelta(0.0, (float) $calc->referenceExtra('minimax/h3-max', ['media_reference_images' => $squares])->value, 0.0001);
        $params = ['duration' => '15', 'resolution' => '768P', 'media_reference_images' => $this->refs(9)];
        self::assertEqualsWithDelta(5.12 * 22, (float) $calc->referenceExtra('minimax/h3-max', $params)->value, 0.0001);
        self::assertEqualsWithDelta(15 * 20 + 5.12 * 22, (float) $calc->estimate('minimax/h3-max', params: $params)->value, 0.0001);

        // A 16:9 picture counts 1,824 tokens, a 3:4 one 1,376 (fal's figures by shape).
        $params = ['media_reference_images' => [$this->png(1920, 1080), $this->png(768, 1024), $this->png(512, 512), ...$this->refs(1)]];
        self::assertEqualsWithDelta((1824 + 1376 + 1024 + 1024 - 4096) / 1000 * 22, (float) $calc->referenceExtra('minimax/h3-max', $params)->value, 0.0001);

        // A sound, 80 tokens a second: a 5 s WAV beside four squares is 400 tokens over.
        $params = ['media_reference_images' => $this->refs(4), 'media_reference_audios' => [$this->wav(5)]];
        self::assertEqualsWithDelta(0.4 * 22, (float) $calc->referenceExtra('minimax/h3-max', $params)->value, 0.0001);
        // A sound whose length cannot be read counts fal's longest, 15 s.
        $params = ['media_reference_images' => $this->refs(4), 'media_reference_audios' => [$this->opaque('beat.mp3', 'audio/mpeg')]];
        self::assertEqualsWithDelta(1.2 * 22, (float) $calc->referenceExtra('minimax/h3-max', $params)->value, 0.0001);

        // A start and an end frame sent with the references each add the output canvas: 1080P 16:9 is 60 x 33.75.
        $params = ['resolution' => '1080P', 'aspect_ratio' => '16:9', 'media_reference_images' => $this->refs(1), 'frame_urls' => ['https://cdn.test/a.png', 'https://cdn.test/b.png']];
        self::assertEqualsWithDelta((1024 + 2 * 2025 - 4096) / 1000 * 22, (float) $calc->referenceExtra('minimax/h3-max', $params)->value, 0.0001);
        // 480P 1:1 is 15 x 15; no resolution chosen prices the highest offered, 1080P.
        $params = ['resolution' => '480P', 'aspect_ratio' => '1:1', 'media_reference_images' => $this->refs(4), 'frame_urls' => ['https://cdn.test/a.png']];
        self::assertEqualsWithDelta(0.225 * 22, (float) $calc->referenceExtra('minimax/h3-max', $params)->value, 0.0001);
        $params = ['media_reference_images' => $this->refs(4), 'frame_urls' => ['https://cdn.test/a.png']];
        self::assertEqualsWithDelta(2.025 * 22, (float) $calc->referenceExtra('minimax/h3-max', $params)->value, 0.0001);

        // A clip, fal's 16:9 24 fps figure (5 s: 12,480 tokens at 480p, 32,256 at 768p or 1080p) per second,
        // never past the output's length: an upload counts its own length, one that cannot be read the whole output.
        $params = ['duration' => '5', 'resolution' => '768P', 'media_reference_videos' => [$this->opaque('walk.mp4', 'video/mp4')]];
        self::assertEqualsWithDelta((32256 - 4096) / 1000 * 22, (float) $calc->referenceExtra('minimax/h3-max', $params)->value, 0.0001);
        $params = ['duration' => '10', 'resolution' => '480P', 'media_reference_videos' => [$this->mp4(2)]];
        self::assertEqualsWithDelta((2 * 2496 - 4096) / 1000 * 22, (float) $calc->referenceExtra('minimax/h3-max', $params)->value, 0.0001);
        $params = ['duration' => '5', 'resolution' => '480P', 'media_reference_videos' => [$this->mp4(20)]];
        self::assertEqualsWithDelta((12480 - 4096) / 1000 * 22, (float) $calc->referenceExtra('minimax/h3-max', $params)->value, 0.0001);
        // Nothing chosen: 15 s at the most tokens a second.
        self::assertEqualsWithDelta((15 * 6451.2 - 4096) / 1000 * 22, (float) $calc->referenceExtra('minimax/h3-max', ['media_reference_videos' => [$this->opaque('walk.mp4', 'video/mp4')]])->value, 0.0001);

        // Frames alone go to image-to-video, which bills no reference token, even when two 1080P 21:9
        // canvases (5,316 tokens) would pass the 4,096.
        $params = ['resolution' => '1080P', 'aspect_ratio' => '21:9', 'frame_urls' => ['https://cdn.test/a.png', 'https://cdn.test/b.png']];
        self::assertEqualsWithDelta(0.0, (float) $calc->referenceExtra('minimax/h3-max', $params)->value, 0.0001);
    }

    public function testTheReservationAndTheFinalChargeIncludeTheReferences(): void
    {
        $calc = $this->calc();
        $expected = 15 * 10 + 4 * 88;

        $workspace = $this->createMock(WorkspaceEntity::class);
        $workspace->method('hasSufficientCredit')->willReturn(true);
        $workspace->expects(self::once())->method('allocate')
            ->with(self::callback(fn (CreditCount $credit) => abs((float) $credit->value - $expected) < 0.0001));

        $client = $this->createMock(FalAiClient::class);
        $client->method('uploadFileToCdn')->willReturnCallback(static function () { static $n = 0; return 'https://v3.fal.media/files/ref-' . ++$n . '.png'; });
        $client->expects(self::once())->method('sendRequest')
            ->with('POST', '/minimax/h3/reference-to-video', self::callback(fn (array $body) => count($body['reference_image_urls']) === 9), self::anything())
            ->willReturn($this->response(['request_id' => 'h3', 'response_url' => 'https://queue.fal.run/h3']));

        $service = new VideoService(
            $client,
            new Helper('example.test', '1'),
            $calc,
            $this->registry(),
            $this->createMock(CdnInterface::class),
            $this->createMock(EntityManagerInterface::class),
            $this->createMock(KlingVoiceService::class),
        );
        $video = $service->generateVideo($workspace, $this->createMock(UserEntity::class), new Model('minimax/h3'), [
            'prompt' => 'Image 1 dances',
            'duration' => '15',
            // Real pictures: the upload to fal checks every byte (ProviderImageUpload).
            'media_reference_images' => array_map(fn () => $this->realPng(), range(1, 9)),
        ]);

        self::assertEqualsWithDelta($expected, (float) $video->getMeta('reserved_credit'), 0.0001);

        // fal's units carry the four pictures past the fifth (4 x $0.08 = 6.4 seconds at $0.05):
        // the final charge is those units, nothing added on top. Measured on H3 Max on 23/11: 5 s at
        // 480P with 1,024 tokens past the 4,096 came back as 5.4096 units ($0.02048 at $0.05 a unit).
        $expected = (15 + 6.4) * 10;
        $billing = $this->createMock(BillingService::class);
        $billing->expects(self::once())->method('consume')
            ->with(self::anything(), self::callback(fn (CreditCount $cost) => abs((float) $cost->value - $expected) < 0.0001), self::anything());
        $video->setOutputFile(new FileEntity(new Storage('cdn'), new ObjectKey('h3.mp4'), new Url('https://cdn.test/h3.mp4'), new Size(1)));
        (new VideoWebhookProcessor(
            $client,
            (new ReflectionClass(ProviderMediaFetcher::class))->newInstanceWithoutConstructor(),
            $this->createMock(CdnInterface::class),
            $calc,
            $billing,
        ))($video, (object) ['status' => 'COMPLETED', 'billable_units' => 15 + 6.4]);

        self::assertEqualsWithDelta($expected, (float) $video->getCost()->value, 0.0001);
    }

    public function testAVideoWithoutReferencesIsBilledItsSecondsOnly(): void
    {
        $workspace = $this->createMock(WorkspaceEntity::class);
        $video = new VideoEntity($workspace, $this->createMock(UserEntity::class), new Model('minimax/h3'));
        $video->setState(State::PROCESSING);
        $video->addMeta('falai_response_url', 'https://queue.fal.run/h3');
        $video->setOutputFile(new FileEntity(new Storage('cdn'), new ObjectKey('h3.mp4'), new Url('https://cdn.test/h3.mp4'), new Size(1)));

        $billing = $this->createMock(BillingService::class);
        (new VideoWebhookProcessor(
            $this->createMock(FalAiClient::class),
            (new ReflectionClass(ProviderMediaFetcher::class))->newInstanceWithoutConstructor(),
            $this->createMock(CdnInterface::class),
            $this->calc(),
            $billing,
        ))($video, (object) ['status' => 'COMPLETED', 'billable_units' => 5]);

        self::assertEqualsWithDelta(50.0, (float) $video->getCost()->value, 0.0001);
    }

    public function testTheStudioReceivesThePriceOfAReference(): void
    {
        $directory = $this->directory();
        foreach ($directory as &$service) {
            foreach ($service['models'] as &$model) {
                $model['enabled'] = in_array($model['key'], ['minimax/h3', 'minimax/h3-max', 'fal-ai/veo3.1/fast'], true);
            }
        }
        unset($service, $model);
        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetGet')->willReturnCallback(fn ($key) => $key === 'directory' ? $directory : null);
        $resolver = $this->createMock(OptionResolver::class);
        $resolver->method('canResolve')->willReturn(true);
        $workspace = $this->createMock(WorkspaceEntity::class);

        $models = [];
        foreach ((new StudioModels($registry, $resolver, new CostCalculator($registry, self::RATES + ['minimax/h3-reference-image' => 90])))->services($workspace, 'video') as $service) {
            foreach ($service['models'] as $model) {
                $models[$model['key']] = $model;
            }
        }

        self::assertSame(90.0, $models['minimax/h3']['reference_rate']);
        self::assertSame(22.0, $models['minimax/h3-max']['reference_rate']);
        self::assertArrayNotHasKey('reference_rate', $models['fal-ai/veo3.1/fast'] ?? self::fail('Veo 3.1 Fast is missing.'));
    }

    private function calc(array $rates = self::RATES): CostCalculator
    {
        return new CostCalculator($this->registry(), $rates);
    }

    private function directory(): array
    {
        return json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/config/registry/base.json'), true, flags: JSON_THROW_ON_ERROR)['directory'];
    }

    private function registry(): ModelRegistry
    {
        $directory = $this->directory();
        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetGet')->willReturnCallback(fn ($key) => $key === 'directory' ? $directory : null);

        return $registry;
    }

    /**
     * Square pictures sent as files: since #404 only uploads (`media_<key>`)
     * reach fal, so only they are billed; 1,024 tokens each on H3 Max.
     *
     * @return list<UploadedFile>
     */
    private function refs(int $count): array
    {
        return array_map(fn () => $this->png(1024, 1024), $count > 0 ? range(1, $count) : []);
    }

    /** A small, complete PNG, as a browser uploads one. */
    private function realPng(): UploadedFile
    {
        $image = imagecreatetruecolor(16, 16);
        ob_start();
        imagepng($image);
        $bytes = (string) ob_get_clean();

        return new UploadedFile((new StreamFactory())->createStream($bytes), strlen($bytes), UPLOAD_ERR_OK, 'ref.png', 'image/png');
    }

    /** A file whose length or size cannot be read. */
    private function opaque(string $name, string $type): UploadedFile
    {
        return new UploadedFile((new StreamFactory())->createStream('opaque'), 6, UPLOAD_ERR_OK, $name, $type);
    }

    private function png(int $width, int $height): UploadedFile
    {
        // The signature and the header: all getimagesize reads.
        $header = 'IHDR' . pack('NN', $width, $height) . "\x08\x02\x00\x00\x00";
        $bytes = "\x89PNG\r\n\x1a\n" . pack('N', 13) . $header . pack('N', crc32($header));

        return new UploadedFile((new StreamFactory())->createStream($bytes), strlen($bytes), UPLOAD_ERR_OK, 'ref.png', 'image/png');
    }

    /** A mono 8 kHz 8-bit WAV of $seconds. */
    private function wav(int $seconds): UploadedFile
    {
        $data = str_repeat("\x80", 8000 * $seconds);
        $bytes = 'RIFF' . pack('V', 36 + strlen($data)) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 8000, 8000, 1, 8) . 'data' . pack('V', strlen($data)) . $data;

        return new UploadedFile((new StreamFactory())->createStream($bytes), strlen($bytes), UPLOAD_ERR_OK, 'beat.wav', 'audio/wav');
    }

    /** An MP4 of $seconds: ftyp, then moov/mvhd (version 0, 1,000 a second), all MediaDuration reads. */
    private function mp4(int $seconds): UploadedFile
    {
        $atom = fn (string $type, string $body) => pack('N', 8 + strlen($body)) . $type . $body;
        $bytes = $atom('ftyp', 'isom' . pack('N', 0)) . $atom('moov', $atom('mvhd', pack('NNNNN', 0, 0, 0, 1000, $seconds * 1000) . str_repeat("\0", 80)));

        return new UploadedFile((new StreamFactory())->createStream($bytes), strlen($bytes), UPLOAD_ERR_OK, 'walk.mp4', 'video/mp4');
    }

    private function response(array $body): Response
    {
        $response = new Response();
        $response->getBody()->write((string) json_encode($body));
        $response->getBody()->rewind();

        return $response;
    }
}
