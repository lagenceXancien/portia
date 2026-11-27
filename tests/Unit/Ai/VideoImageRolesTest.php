<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Exceptions\InvalidFrameRolesException;
use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\FalAi\Client as FalAiClient;
use Ai\Infrastructure\Services\FalAi\Helper;
use Ai\Infrastructure\Services\FalAi\KlingVoiceService;
use Ai\Infrastructure\Services\FalAi\VideoService;
use Billing\Domain\ValueObjects\CreditCount;
use Doctrine\ORM\EntityManagerInterface;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFile;
use PHPUnit\Framework\TestCase;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\Services\ModelRegistry;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * #443: the user chooses the role of each image (start, end, reference) of a Seedance 2.5 video, in
 * place of the server deducing it. The real card of config/registry/base.json, the real
 * VideoService and CostCalculator; only the HTTP boundary (fal's client) and the workspace are doubles.
 *
 * Provider facts (fal pages read on 2026-11-27): image-to-video takes `image_url` and `end_image_url`
 * and no reference; reference-to-video takes `image_urls`, `video_urls`, `audio_urls` and no start
 * frame; image and audio references are not billed, the rate is the same on both endpoints.
 */
final class VideoImageRolesTest extends TestCase
{
    private const MODEL = 'bytedance/seedance-2.5';
    private const IMAGE_TO_VIDEO = '/bytedance/seedance-2.5/image-to-video';
    private const REFERENCE_TO_VIDEO = '/bytedance/seedance-2.5/reference-to-video';
    private const VIDEO = 'https://v3.fal.media/files/dance.mp4';
    private const A ='https://cdn.test/a.png';
    private const B = 'https://cdn.test/b.png';
    private const C = 'https://cdn.test/c.png';

    public function testAStartImageGoesToImageToVideoAsTheStartFrameAlone(): void
    {
        [$endpoint, $body] = $this->send(['frame_urls' => [self::A], 'frame_roles' => ['start']]);

        self::assertSame(self::IMAGE_TO_VIDEO, $endpoint);
        self::assertSame(self::A, $body['image_url']);
        self::assertArrayNotHasKey('image_urls', $body);
        self::assertArrayNotHasKey('end_image_url', $body);
    }

    public function testAStartAndAnEndImageGoToImageToVideoWithBothFrames(): void
    {
        [$endpoint, $body] = $this->send(['frame_urls' => [self::A, self::B], 'frame_roles' => ['start', 'end']]);

        self::assertSame(self::IMAGE_TO_VIDEO, $endpoint);
        self::assertSame(self::A, $body['image_url']);
        self::assertSame(self::B, $body['end_image_url']);
        self::assertArrayNotHasKey('image_urls', $body);
    }

    public function testTheStartImageLeavesFirstWhateverItsPositionInTheRequest(): void
    {
        [, $body] = $this->send(['frame_urls' => [self::A, self::B], 'frame_roles' => ['end', 'start']]);

        self::assertSame(self::B, $body['image_url']);
        self::assertSame(self::A, $body['end_image_url']);
    }

    public function testReferenceImagesGoToReferenceToVideoEvenWhenTheServerWouldHaveDeducedAStartFrame(): void
    {
        // Deduction alone: one picture, no @image tag, is a start frame.
        [$endpoint, $body] = $this->send(['frame_urls' => [self::A], 'frame_roles' => ['reference']]);
        self::assertSame(self::REFERENCE_TO_VIDEO, $endpoint);
        self::assertSame([self::A], $body['image_urls']);
        self::assertArrayNotHasKey('image_url', $body);

        [$endpoint, $body] = $this->send(['frame_urls' => [self::A, self::B], 'frame_roles' => ['reference', 'reference']]);
        self::assertSame(self::REFERENCE_TO_VIDEO, $endpoint);
        self::assertSame([self::A, self::B], $body['image_urls']);
        self::assertArrayNotHasKey('end_image_url', $body);
    }

    public function testTheRolesOverrideAnInviteNamingTheImages(): void
    {
        // Deduction alone: @image1 in the prompt sends the call to the reference endpoint.
        [$endpoint, $body] = $this->send([
            'prompt' => 'The woman of @image1 walks',
            'frame_urls' => [self::A],
            'frame_roles' => ['start'],
        ]);

        self::assertSame(self::IMAGE_TO_VIDEO, $endpoint);
        self::assertSame(self::A, $body['image_url']);
        self::assertArrayNotHasKey('image_urls', $body);
    }

    public function testReferenceImagesMayKeepTheirReferenceVideos(): void
    {
        [$endpoint, $body] = $this->send([
            'prompt' => 'Dance like @video1',
            'frame_urls' => [self::A],
            'frame_roles' => ['reference'],
            'media_reference_videos' => [$this->mp4()],
        ]);

        self::assertSame(self::REFERENCE_TO_VIDEO, $endpoint);
        self::assertSame([self::A], $body['image_urls']);
        self::assertSame([self::VIDEO], $body['video_urls']);
    }

    public function testAStartImageNextToAReferenceVideoIsRefusedBeforeAnythingIsReservedOrSent(): void
    {
        $this->assertRefusedBeforeAnyReservation(
            ['frame_urls' => [self::A], 'frame_roles' => ['start'], 'media_reference_videos' => [$this->mp4()]],
            'reference videos or sounds',
            InvalidFrameRolesException::MIXED_WITH_MEDIA,
        );
    }

    public function testAStartImageNextToAVideoToEditIsRefused(): void
    {
        $this->assertRefusedBeforeAnyReservation([
            'frame_urls' => [self::A],
            'frame_roles' => ['start'],
            'source_video_id' => 'generated-video',
            'source_video_url' => 'https://cdn.test/generated.mp4',
            'source_video_target' => 'media:video',
        ], 'reference videos or sounds', InvalidFrameRolesException::MIXED_WITH_MEDIA);
    }

    /**
     * @dataProvider impossibleRoles
     */
    public function testWhatTheProviderCannotDoIsRefusedBeforeAnythingIsReservedOrSent(array $params, string $message, string $reason): void
    {
        $this->assertRefusedBeforeAnyReservation($params, $message, $reason);
    }

    public static function impossibleRoles(): iterable
    {
        yield 'two start images' => [['frame_urls' => [self::A, self::B], 'frame_roles' => ['start', 'start']], 'one image can be the start', InvalidFrameRolesException::TOO_MANY];
        yield 'two end images' => [['frame_urls' => [self::A, self::B, self::C], 'frame_roles' => ['start', 'end', 'end']], 'one image can be the start', InvalidFrameRolesException::TOO_MANY];
        yield 'an end image without a start' => [['frame_urls' => [self::A], 'frame_roles' => ['end']], 'needs a start image', InvalidFrameRolesException::END_WITHOUT_START];
        yield 'a start next to references' => [['frame_urls' => [self::A, self::B], 'frame_roles' => ['start', 'reference']], 'reference images', InvalidFrameRolesException::MIXED_WITH_REFERENCES];
        yield 'an end next to references' => [['frame_urls' => [self::A, self::B, self::C], 'frame_roles' => ['start', 'end', 'reference']], 'reference images', InvalidFrameRolesException::MIXED_WITH_REFERENCES];
        yield 'a role the card does not list' => [['frame_urls' => [self::A], 'frame_roles' => ['middle']], 'takes the image roles: start, end, reference', InvalidFrameRolesException::UNKNOWN_ROLE];
        yield 'fewer roles than images' => [['frame_urls' => [self::A, self::B], 'frame_roles' => ['start']], 'one role per image', InvalidFrameRolesException::COUNT];
        yield 'more roles than images' => [['frame_urls' => [self::A], 'frame_roles' => ['start', 'end']], 'one role per image', InvalidFrameRolesException::COUNT];
        yield 'roles without images' => [['frame_roles' => ['start']], 'one role per image', InvalidFrameRolesException::COUNT];
        yield 'roles that are not a list' => [['frame_urls' => [self::A], 'frame_roles' => ['a' => 'start']], 'must be a list', InvalidFrameRolesException::NOT_A_LIST];
    }

    public function testACardWithoutRolesRefusesThem(): void
    {
        $this->assertRefusedBeforeAnyReservation(
            ['frame_urls' => [self::A], 'frame_roles' => ['start']],
            'does not take a role',
            InvalidFrameRolesException::NO_ROLES,
            'fal-ai/veo3.1/fast',
        );
    }

    public function testWithoutRolesTheDeductionStandsAsBefore(): void
    {
        $cases = [
            'one picture' => [['frame_urls' => [self::A]], self::IMAGE_TO_VIDEO, 'image_url'],
            'two pictures' => [['frame_urls' => [self::A, self::B]], self::IMAGE_TO_VIDEO, 'end_image_url'],
            'three pictures' => [['frame_urls' => [self::A, self::B, self::C]], self::REFERENCE_TO_VIDEO, 'image_urls'],
            'an invite' => [['prompt' => 'Look at @image1', 'frame_urls' => [self::A]], self::REFERENCE_TO_VIDEO, 'image_urls'],
            'a reference video' => [['frame_urls' => [self::A], 'media_reference_videos' => [$this->mp4()]], self::REFERENCE_TO_VIDEO, 'video_urls'],
        ];

        foreach ($cases as $name => [$params, $endpoint, $field]) {
            [$sent, $body] = $this->send($params);
            self::assertSame($endpoint, $sent, $name);
            self::assertArrayHasKey($field, $body, $name);

            // An empty list is no choice either (the upload's stream was read by the first call).
            if (isset($params['media_reference_videos'])) {
                $params['media_reference_videos'] = [$this->mp4()];
            }
            [$sentEmpty, $bodyEmpty] = $this->send($params + ['frame_roles' => []]);
            self::assertSame($endpoint, $sentEmpty, $name . ', empty roles');
            self::assertSame($body, $bodyEmpty, $name . ', empty roles');
        }
    }

    public function testTheItemRecordsThePathReallyTaken(): void
    {
        $video = $this->generate(['frame_urls' => [self::B, self::A], 'frame_roles' => ['end', 'start']])['video'];
        self::assertEquals(
            ['endpoint' => self::IMAGE_TO_VIDEO, 'source' => 'user', 'roles' => ['end', 'start']],
            $video->getMeta('frame_path'),
        );

        // Nothing chosen: the deduced path is recorded all the same, and says so.
        $video = $this->generate(['frame_urls' => [self::A, self::B]])['video'];
        self::assertEquals(
            ['endpoint' => self::IMAGE_TO_VIDEO, 'source' => 'deduced', 'roles' => ['start', 'end']],
            $video->getMeta('frame_path'),
        );
        $video = $this->generate(['frame_urls' => [self::A, self::B, self::C]])['video'];
        self::assertEquals(
            ['endpoint' => self::REFERENCE_TO_VIDEO, 'source' => 'deduced', 'roles' => ['reference', 'reference', 'reference']],
            $video->getMeta('frame_path'),
        );

        // No image: no path to show.
        self::assertNull($this->generate(['prompt' => 'A lighthouse'])['video']->getMeta('frame_path'));
    }

    public function testTheRolesAreStoredWithTheRequestParams(): void
    {
        $video = $this->generate(['frame_urls' => [self::A], 'frame_roles' => [' Start ']])['video'];

        self::assertSame(['start'], $video->getRequestParams()->frame_roles);
    }

    public function testTheReservationIsTheSameWhicheverEndpointTheRolesSelect(): void
    {
        // fal bills the same token rate on image-to-video and reference-to-video, and bills neither
        // image nor audio references: the endpoint the roles select changes nothing to the price.
        $base = ['duration' => '5', 'resolution' => '720p'];
        $calc = $this->calc();
        $expected = (float) $calc->estimate(self::MODEL, params: $base)->value;
        self::assertGreaterThan(0.0, $expected);

        foreach ([
            'no roles' => [[self::A]],
            'start' => [[self::A], ['start']],
            'start and end' => [[self::A, self::B], ['start', 'end']],
            'references' => [[self::A, self::B], ['reference', 'reference']],
        ] as $name => $case) {
            $params = $base + ['frame_urls' => $case[0]] + (isset($case[1]) ? ['frame_roles' => $case[1]] : []);
            $result = $this->generate($params);

            self::assertEqualsWithDelta($expected, $result['reserved'], 0.0001, $name);
            self::assertEqualsWithDelta($expected, (float) $result['video']->getMeta('reserved_credit'), 0.0001, $name);
        }
    }

    /**
     * @return array{0:string,1:array<string,mixed>} The endpoint and the body sent to fal.
     */
    private function send(array $params): array
    {
        $result = $this->generate($params + ['prompt' => 'A slow dolly in']);

        return [$result['endpoint'], $result['body']];
    }

    private function assertRefusedBeforeAnyReservation(array $params, string $message, string $reason, string $model = self::MODEL): void
    {
        $workspace = $this->createMock(WorkspaceEntity::class);
        $workspace->expects(self::never())->method('allocate');
        $client = $this->createMock(FalAiClient::class);
        $client->expects(self::never())->method('sendRequest');
        $client->expects(self::never())->method('uploadFileToCdn');

        try {
            $this->service($client)->generateVideo($workspace, $this->createMock(UserEntity::class), new Model($model), $params + ['prompt' => 'A slow dolly in']);
            self::fail('The roles must be refused.');
        } catch (InvalidFrameRolesException $error) {
            self::assertStringContainsString($message, $error->getMessage());
            self::assertSame($reason, $error->reason);
        }
    }

    /**
     * @return array{video:\Ai\Domain\Entities\VideoEntity,endpoint:string,body:array<string,mixed>,reserved:float}
     */
    private function generate(array $params): array
    {
        $params += ['prompt' => 'A slow dolly in'];
        $reserved = null;
        $workspace = $this->createMock(WorkspaceEntity::class);
        $workspace->method('hasSufficientCredit')->willReturn(true);
        $workspace->method('allocate')->willReturnCallback(static function (CreditCount $credit) use (&$reserved, $workspace) {
            $reserved = (float) $credit->value;

            return $workspace;
        });

        $sent = [];
        $client = $this->createMock(FalAiClient::class);
        $client->method('uploadFileToCdn')->willReturn(self::VIDEO);
        $client->expects(self::once())->method('sendRequest')->willReturnCallback(
            function (string $method, string $endpoint, array $body) use (&$sent): Response {
                $sent = [$endpoint, $body];
                $response = new Response();
                $response->getBody()->write((string) json_encode(['request_id' => 'r1', 'response_url' => 'https://queue.fal.run/r1']));
                $response->getBody()->rewind();

                return $response;
            }
        );

        $video = $this->service($client)->generateVideo($workspace, $this->createMock(UserEntity::class), new Model(self::MODEL), $params);

        return ['video' => $video, 'endpoint' => $sent[0], 'body' => $sent[1], 'reserved' => (float) $reserved];
    }

    private function mp4(): UploadedFile
    {
        $bytes = pack('N', 20) . 'ftyp' . 'isom' . pack('N', 0) . 'isom' . pack('N', 8) . 'mdat';

        return new UploadedFile((new StreamFactory())->createStream($bytes), strlen($bytes), UPLOAD_ERR_OK, 'dance.mp4', 'video/mp4');
    }

    private function service(FalAiClient $client): VideoService
    {
        return new VideoService(
            $client,
            new Helper('example.test', '1'),
            $this->calc(),
            $this->registry(),
            $this->createMock(CdnInterface::class),
            $this->createMock(EntityManagerInterface::class),
            $this->createMock(KlingVoiceService::class),
        );
    }

    private function calc(): CostCalculator
    {
        return new CostCalculator($this->registry(), [self::MODEL => 23.54]);
    }

    private function registry(): ModelRegistry
    {
        $directory = json_decode(
            (string) file_get_contents(dirname(__DIR__, 3) . '/config/registry/base.json'),
            true,
            flags: JSON_THROW_ON_ERROR
        )['directory'];
        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetGet')->willReturnCallback(fn ($key) => $key === 'directory' ? $directory : null);

        return $registry;
    }
}
