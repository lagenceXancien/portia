<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Uploads;

use GdImage;

/** A picture as people see it: a phone writes beside the pixels which way is up, and decoding them forgets it. */
final class Picture
{
    /** Four bytes a pixel once opened: beyond, the server would run out of memory. */
    private const MAX_PIXELS = 60_000_000;
    /** The longest side worth sending to a model, which looks at nothing finer. */
    private const MAX_SIDE = 2400;

    /** Null when it is no picture, or one too large to be opened here. */
    public static function open(string $bytes): ?GdImage
    {
        $size = @getimagesizefromstring($bytes);
        if ($size === false || $size[0] * $size[1] > self::MAX_PIXELS) {
            return null;
        }
        $image = @imagecreatefromstring($bytes);
        if (!$image instanceof GdImage) {
            return null;
        }
        $angle = match ($size[2] === IMAGETYPE_JPEG ? self::orientation($bytes) : 1) {
            3 => 180,
            6 => 270,
            8 => 90,
            default => 0,
        };

        return $angle === 0 ? $image : (imagerotate($image, $angle, 0) ?: $image);
    }

    /** The same picture in that many bytes at most, or null when it cannot be opened. */
    public static function lighter(string $bytes, int $max): ?string
    {
        $image = self::open($bytes);
        if ($image === null) {
            return null;
        }
        imagepalettetotruecolor($image);
        $longest = max(imagesx($image), imagesy($image));
        for ($side = min($longest, self::MAX_SIDE); $side > 100; $side = (int) ($side * 0.75)) {
            $smaller = imagescale($image, max(1, (int) round(imagesx($image) * $side / $longest)));
            ob_start();
            $written = $smaller !== false && imagewebp($smaller, null, 85);
            $webp = (string) ob_get_clean();
            if ($written && $webp !== '' && strlen($webp) <= $max) {
                return $webp;
            }
        }

        return null;
    }

    private static function orientation(string $bytes): int
    {
        $stream = fopen('php://memory', 'w+b');
        if ($stream === false || !function_exists('exif_read_data')) {
            return 1;
        }
        fwrite($stream, $bytes);
        rewind($stream);
        $about = @exif_read_data($stream);
        fclose($stream);

        return (int) ($about['Orientation'] ?? 1);
    }
}
