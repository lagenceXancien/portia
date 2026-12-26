<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use PHPUnit\Framework\TestCase;
use Shared\Infrastructure\Uploads\Picture;

final class PictureTest extends TestCase
{
    public function testAPhonePhotoStandsTheWayItWasTaken(): void
    {
        $image = imagecreatetruecolor(40, 20);
        imagefilledrectangle($image, 0, 0, 19, 19, (int) imagecolorallocate($image, 255, 0, 0));
        ob_start();
        imagejpeg($image);
        $jpeg = (string) ob_get_clean();
        // « The left of these pixels is the top of the picture », as a phone held upright writes it.
        $exif = "Exif\0\0II*\0" . pack('Vv', 8, 1) . pack('vvVV', 0x0112, 3, 1, 6) . pack('V', 0);
        $photo = substr($jpeg, 0, 2) . "\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif . substr($jpeg, 2);

        $upright = Picture::open($photo);
        self::assertNotNull($upright);
        self::assertSame([20, 40], [imagesx($upright), imagesy($upright)]);
        self::assertGreaterThan(200, imagecolorsforindex($upright, (int) imagecolorat($upright, 10, 5))['red']);
        self::assertLessThan(50, imagecolorsforindex($upright, (int) imagecolorat($upright, 10, 35))['red']);
    }

    public function testAHeavyPictureGetsLighterAndKeepsItsShape(): void
    {
        $image = imagecreatetruecolor(600, 300);
        for ($dot = 0; $dot < 180000; $dot++) {
            imagesetpixel($image, $dot % 600, intdiv($dot, 600), random_int(0, 0xFFFFFF));
        }
        ob_start();
        imagepng($image);
        $heavy = (string) ob_get_clean();
        self::assertGreaterThan(400000, strlen($heavy));

        $light = (string) Picture::lighter($heavy, 60000);
        self::assertLessThanOrEqual(60000, strlen($light));
        [$width, $height] = (array) getimagesizefromstring($light);
        self::assertGreaterThan(100, $width);
        self::assertEqualsWithDelta(2.0, $width / $height, 0.05);

        self::assertNull(Picture::lighter('%PDF-1.7', 60000));
        self::assertNull(Picture::open("\x89PNG\r\n\x1a\n" . str_repeat("\0", 200)));
    }
}
