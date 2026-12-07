<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\FalAi\Client as FalAiClient;
use Ai\Infrastructure\Services\FalAi\Helper;
use Ai\Infrastructure\Services\FalAi\KlingVoiceService;
use Ai\Infrastructure\Services\FalAi\VideoService;
use Ai\Infrastructure\Services\Kie\Client;
use Ai\Infrastructure\Services\Kie\KieException;
use Ai\Infrastructure\Services\Kie\KieRelay;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\Services\ModelRegistry;

/** kie.ai first, fal behind it: what is sent to kie.ai, and what stays on fal (06/12). */
final class KieRelayTest extends TestCase
{
    public function testVeoTextGoesToKieWithItsTier(): void
    {
        $card = $this->card('fal-ai/veo3.1/fast');
        [$endpoint, $body] = $this->videoPayload($card, ['prompt' => 'A fox', 'aspect_ratio' => '9:16', 'duration' => '8s', 'generate_audio' => 1]);

        self::assertSame([
            'model' => 'veo-3-1',
            'input' => ['prompt' => 'A fox', 'aspect_ratio' => '9:16', 'duration' => 8, 'model' => 'veo3_fast', 'generation_type' => 'TEXT_2_VIDEO'],
        ], KieRelay::route($card, $endpoint, $body));
    }

    public function testVeoFirstAndLastFramesBecomeOneList(): void
    {
        $card = $this->card('fal-ai/veo3.1');
        [$endpoint, $body] = $this->videoPayload($card, [
            'prompt' => 'A fox',
            'generate_audio' => 1,
            'frame_urls' => ['https://cdn.test/a.png', 'https://cdn.test/b.png'],
        ]);

        $route = KieRelay::route($card, $endpoint, $body);
        self::assertSame('FIRST_AND_LAST_FRAMES_2_VIDEO', $route['input']['generation_type'] ?? null);
        self::assertSame(['https://cdn.test/a.png', 'https://cdn.test/b.png'], $route['input']['image_urls'] ?? null);
        self::assertSame('veo3', $route['input']['model']);
    }

    public function testVeoWithoutSoundStaysOnFal(): void
    {
        $card = $this->card('fal-ai/veo3.1/lite');
        [$endpoint, $body] = $this->videoPayload($card, ['prompt' => 'A fox', 'generate_audio' => 0]);

        self::assertNull(KieRelay::route($card, $endpoint, $body));
    }

    public function testSeedanceStartAndEndFramesAndAutoValues(): void
    {
        $card = $this->card('bytedance/seedance-2.5');
        [$endpoint, $body] = $this->videoPayload($card, [
            'prompt' => 'A fox',
            'aspect_ratio' => 'auto',
            'duration' => 'auto',
            'generate_audio' => 1,
            'frame_urls' => ['https://cdn.test/a.png', 'https://cdn.test/b.png'],
        ]);

        $input = KieRelay::route($card, $endpoint, $body)['input'] ?? [];
        self::assertSame('https://cdn.test/a.png', $input['first_frame_url'] ?? null);
        self::assertSame('https://cdn.test/b.png', $input['last_frame_url'] ?? null);
        self::assertSame('adaptive', $input['aspect_ratio'] ?? null);
        self::assertSame(-1, $input['duration'] ?? null);
        self::assertTrue($input['generate_audio'] ?? null);
    }

    public function testNanoBananaProEditAndText(): void
    {
        $card = $this->card('fal-ai/nano-banana-pro');
        $edit = KieRelay::route($card, '/fal-ai/nano-banana-pro/edit', [
            'prompt' => 'Make it blue', 'sync_mode' => false, 'num_images' => 1, 'resolution' => '2K', 'image_urls' => ['https://cdn.test/a.png'],
        ]);
        self::assertSame(['model' => 'nano-banana-pro', 'input' => [
            'prompt' => 'Make it blue', 'resolution' => '2K', 'image_input' => ['https://cdn.test/a.png'], 'output_format' => 'png',
        ]], $edit);

        $text = KieRelay::route($card, '/fal-ai/nano-banana-pro', ['prompt' => 'A fox', 'num_images' => 1]);
        self::assertSame([], $text['input']['image_input'] ?? null);
    }

    public function testGptImageSizesAndWhatKieCannotDo(): void
    {
        $card = $this->card('openai/gpt-image-2');
        $route = KieRelay::route($card, '/openai/gpt-image-2', ['prompt' => 'A fox', 'size' => 'landscape_16_9', 'num_images' => 1, 'quality' => 'high']);
        self::assertSame(['model' => 'gpt-image-2-text-to-image', 'input' => ['prompt' => 'A fox', 'aspect_ratio' => '16:9']], $route);

        self::assertNull(KieRelay::route($card, '/openai/gpt-image-2', ['prompt' => 'A fox', 'num_images' => 2]));
        self::assertNull(KieRelay::route($card, '/openai/gpt-image-2/edit', ['prompt' => 'x', 'image_urls' => ['https://a'], 'mask_url' => 'https://m']));
        self::assertNull(KieRelay::route($card, '/openai/gpt-image-2/unknown', ['prompt' => 'A fox']));
        self::assertNull(KieRelay::route($this->card('fal-ai/flux-2-pro'), '/fal-ai/flux-2-pro', ['prompt' => 'A fox']));
    }

    public function testNoKeyOrRefusalLeavesTheRequestToFal(): void
    {
        $card = $this->card('fal-ai/nano-banana-pro');
        $entity = $this->createMock(ImageEntity::class);
        $entity->expects(self::never())->method('addMeta');

        $off = $this->createMock(Client::class);
        $off->method('isConfigured')->willReturn(false);
        self::assertFalse((new KieRelay($off))->submit($card, '/fal-ai/nano-banana-pro', ['prompt' => 'x'], $entity));

        $refusing = $this->createMock(Client::class);
        $refusing->method('isConfigured')->willReturn(true);
        $refusing->method('createTask')->willThrowException(new KieException('no', 402));
        self::assertFalse((new KieRelay($refusing))->submit($card, '/fal-ai/nano-banana-pro', ['prompt' => 'x'], $entity));
    }

    public function testAcceptedRequestKeepsTheFalRequestForLater(): void
    {
        $client = $this->createMock(Client::class);
        $client->method('isConfigured')->willReturn(true);
        $client->method('createTask')->willReturn('task-1');
        $meta = [];
        $entity = $this->createMock(ImageEntity::class);
        $entity->method('addMeta')->willReturnCallback(function (string $k, mixed $v) use (&$meta, $entity) { $meta[$k] = $v; return $entity; });

        $body = ['prompt' => 'x', 'num_images' => 1];
        self::assertTrue((new KieRelay($client))->submit($this->card('fal-ai/nano-banana-pro'), '/fal-ai/nano-banana-pro', $body, $entity));
        self::assertSame('task-1', $meta[KieRelay::TASK]);
        self::assertSame(['endpoint' => '/fal-ai/nano-banana-pro', 'body' => $body], $meta[KieRelay::FALLBACK]);
    }

    public function testPollShapesKieOutcomesLikeFal(): void
    {
        $video = $this->createMock(VideoEntity::class);
        $video->method('getMeta')->willReturn('task-1');

        self::assertNull($this->relayAnswering((object) ['state' => 'generating'])->poll($video));

        $done = $this->relayAnswering((object) ['state' => 'success', 'resultJson' => '{"resultUrls":["https://tempfile.aiquickdraw.com/v.mp4"]}'])->poll($video);
        self::assertSame('OK', $done->status);
        self::assertSame('https://tempfile.aiquickdraw.com/v.mp4', $done->payload->video->url);

        $hd = $this->relayAnswering((object) ['state' => 'success', 'resultJson' => '{"data":{"result_urls":["https://file.aiquickdraw.com/hd.mp4"]}}'])->poll($video);
        self::assertSame('https://file.aiquickdraw.com/hd.mp4', $hd->payload->video->url);

        $image = $this->createMock(ImageEntity::class);
        $image->method('getMeta')->willReturn('task-2');
        $images = $this->relayAnswering((object) ['state' => 'success', 'resultJson' => '{"resultUrls":["https://a.aiquickdraw.com/1.png","https://a.aiquickdraw.com/2.png"]}'])->poll($image);
        self::assertCount(2, $images->payload->images);

        $this->expectException(KieException::class);
        $this->relayAnswering((object) ['state' => 'fail', 'failCode' => '500'])->poll($video);
    }

    public function testPollWaitsThroughAPassingOutageButNotAnUnknownTask(): void
    {
        $video = $this->createMock(VideoEntity::class);
        $video->method('getMeta')->willReturn('task-1');

        $client = $this->createMock(Client::class);
        $client->method('recordInfo')->willThrowException(new KieException('busy', 455));
        self::assertNull((new KieRelay($client))->poll($video));

        $lost = $this->createMock(Client::class);
        $lost->method('recordInfo')->willThrowException(new KieException('gone', 422));
        $this->expectException(KieException::class);
        (new KieRelay($lost))->poll($video);
    }

    private function relayAnswering(object $task): KieRelay
    {
        $client = $this->createMock(Client::class);
        $client->method('recordInfo')->willReturn($task);

        return new KieRelay($client);
    }

    /** @return array{0:string,1:array<string,mixed>} the request fal would receive */
    private function videoPayload(array $card, array $params): array
    {
        $service = new VideoService(
            $this->createMock(FalAiClient::class),
            new Helper('example.test', '1'),
            $this->createMock(CostCalculator::class),
            $this->createMock(ModelRegistry::class),
            $this->createMock(CdnInterface::class),
            $this->createMock(EntityManagerInterface::class),
            $this->createMock(KlingVoiceService::class),
        );
        $method = new ReflectionMethod($service, 'buildRequestPayload');

        return $method->invoke($service, $card, new Model($card['key']), $params, null, null);
    }

    private function card(string $key): array
    {
        $registry = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/config/registry/base.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach ($registry['directory'] as $service) {
            foreach ($service['key'] === 'falai' ? $service['models'] : [] as $model) {
                if ($model['key'] === $key) {
                    return $model;
                }
            }
        }

        self::fail("fal card $key not found");
    }
}
