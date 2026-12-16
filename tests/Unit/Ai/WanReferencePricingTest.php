<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Infrastructure\Services\CostCalculator;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFile;
use PHPUnit\Framework\TestCase;
use Shared\Infrastructure\Services\ModelRegistry;

/**
 * Wan 3.0 (#291): fal bills the reference videos' length on top of the
 * output's, at the same rate (fal's Wan 3.0 schema: « Input video duration is
 * billed in addition to output duration »). The estimate, hence the
 * reservation, must say so.
 */
final class WanReferencePricingTest extends TestCase
{
    public function testAReferenceVideoAddsItsSecondsToTheOutputs(): void
    {
        foreach (['alibaba/wan-3.0', 'alibaba/wan-3.0-prime'] as $key) {
            $calc = $this->calc([$key => 10]);
            $params = ['duration' => '5', 'resolution' => '720p'];

            $alone = (float) $calc->estimate($key, params: ['duration' => '8'] + $params)->value;
            $withClip = (float) $calc->estimate($key, params: $params + ['media_reference_videos' => [$this->mp4(3)]])->value;

            self::assertGreaterThan(0.0, $alone, $key);
            self::assertEqualsWithDelta($alone, $withClip, 0.0001, "{$key}: 5 s out + a 3 s reference = 8 s");
        }
    }

    public function testAClipWhoseLengthCannotBeReadCountsAsLongAsTheOutput(): void
    {
        $calc = $this->calc(['alibaba/wan-3.0' => 10]);
        $opaque = new UploadedFile((new StreamFactory())->createStream('opaque'), 6, UPLOAD_ERR_OK, 'walk.mp4', 'video/mp4');

        self::assertEqualsWithDelta(
            (float) $calc->estimate('alibaba/wan-3.0', params: ['duration' => '10'])->value,
            (float) $calc->estimate('alibaba/wan-3.0', params: ['duration' => '5', 'media_reference_videos' => [$opaque]])->value,
            0.0001,
        );
    }

    public function testPicturesAndSoundsAddNothing(): void
    {
        $calc = $this->calc(['alibaba/wan-3.0' => 10]);

        self::assertEqualsWithDelta(
            (float) $calc->estimate('alibaba/wan-3.0', params: ['duration' => '5'])->value,
            (float) $calc->estimate('alibaba/wan-3.0', params: ['duration' => '5', 'reference_images' => ['https://cdn.test/a.png']])->value,
            0.0001,
        );
    }

    private function calc(array $rates): CostCalculator
    {
        $directory = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/config/registry/base.json'), true, flags: JSON_THROW_ON_ERROR)['directory'];
        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetGet')->willReturnCallback(fn ($key) => $key === 'directory' ? $directory : null);

        return new CostCalculator($registry, $rates);
    }

    /** An MP4 of $seconds: ftyp, then moov/mvhd (version 0, 1,000 a second), all MediaDuration reads. */
    private function mp4(int $seconds): UploadedFile
    {
        $atom = fn (string $type, string $body) => pack('N', 8 + strlen($body)) . $type . $body;
        $bytes = $atom('ftyp', 'isom' . pack('N', 0)) . $atom('moov', $atom('mvhd', pack('NNNNN', 0, 0, 0, 1000, $seconds * 1000) . str_repeat("\0", 80)));

        return new UploadedFile((new StreamFactory())->createStream($bytes), strlen($bytes), UPLOAD_ERR_OK, 'walk.mp4', 'video/mp4');
    }
}
