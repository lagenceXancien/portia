<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Editing;

use InvalidArgumentException;
use RuntimeException;

/**
 * A card drawn by the server (t09 idea from Fal Agent, 29/09): an end card, an app screen, a
 * legal mention, a price tag. Text drawn from a font never has a wrong letter, which an image
 * model cannot promise. A background (colour or take), then boxes, images and text, in order.
 *
 * Positions are fractions of the card (0 to 1) from its top-left corner; sizes are pixels.
 */
final class CardRenderer
{
    public const TYPES = ['text', 'box', 'image'];

    /** @throws InvalidArgumentException with a message the Agent can act on */
    public static function normalize(mixed $card): array
    {
        if (!is_array($card)) { throw new InvalidArgumentException('card doit être un objet.'); }
        $even = fn (mixed $v, int $default) => max(64, min(4096, (int) ($v ?? $default) & ~1));
        $background = is_array($card['background'] ?? null) ? $card['background'] : ['color' => '#000000'];
        $out = ['width' => $even($card['width'] ?? null, 1080), 'height' => $even($card['height'] ?? null, 1920),
            'background' => isset($background['take']) && $background['take'] !== ''
                ? ['take' => self::take($background['take'], 'background.take'), 'blur' => ($background['blur'] ?? false) === true,
                    'darken' => self::unit($background['darken'] ?? 0)]
                : ['color' => self::color($background['color'] ?? '#000000', 'background.color')],
            'elements' => []];
        $elements = $card['elements'] ?? [];
        if (!is_array($elements) || !array_is_list($elements) || count($elements) > 60) { throw new InvalidArgumentException('elements : une liste de 60 éléments au plus.'); }
        foreach ($elements as $n => $e) {
            $type = is_array($e) ? (string) ($e['type'] ?? '') : '';
            if (!in_array($type, self::TYPES, true)) { throw new InvalidArgumentException("elements[$n].type : text, box ou image."); }
            $place = ['x' => self::unit($e['x'] ?? 0), 'y' => self::unit($e['y'] ?? 0)];
            $out['elements'][] = match ($type) {
                'text' => $place + ['type' => 'text', 'text' => self::text($e['text'] ?? '', "elements[$n].text"),
                    'size' => max(8, min(600, (int) ($e['size'] ?? 64))), 'color' => self::color($e['color'] ?? '#FFFFFF', "elements[$n].color"),
                    'font' => isset($e['font']) && $e['font'] !== '' ? self::take($e['font'], "elements[$n].font") : null,
                    'align' => in_array($e['align'] ?? 'center', ['left', 'center', 'right'], true) ? ($e['align'] ?? 'center') : 'center',
                    'max_width' => max(0.05, self::unit($e['max_width'] ?? 0.9)), 'line_height' => max(0.8, min(3.0, (float) ($e['line_height'] ?? 1.25)))],
                'box' => $place + ['type' => 'box', 'w' => self::unit($e['w'] ?? 0.5), 'h' => self::unit($e['h'] ?? 0.1),
                    'color' => self::color($e['color'] ?? '#FFFFFF', "elements[$n].color"), 'radius' => max(0, min(2000, (int) ($e['radius'] ?? 0))),
                    'opacity' => self::unit($e['opacity'] ?? 1)],
                'image' => $place + ['type' => 'image', 'take' => self::take($e['take'] ?? null, "elements[$n].take"),
                    'w' => max(0.01, self::unit($e['w'] ?? 0.5)), 'radius' => max(0, min(2000, (int) ($e['radius'] ?? 0)))],
            };
        }
        return $out;
    }

    /** Every take the card uses (background, images, fonts), once. @return list<string> */
    public static function takes(array $card): array
    {
        $ids = [$card['background']['take'] ?? null];
        foreach ($card['elements'] as $e) { $ids[] = $e['take'] ?? null; $ids[] = $e['font'] ?? null; }
        return array_values(array_unique(array_filter($ids)));
    }

    /**
     * @param array<string, string> $files each take by id: a readable file path
     * @return string PNG bytes
     */
    public function render(array $card, array $files, ?string $defaultFont = null): string
    {
        $defaultFont ??= self::defaultFont();
        // Drawn at twice the size then reduced: GD's arcs have no anti-aliasing of their own.
        $k = 2;
        [$w, $h] = [$card['width'] * $k, $card['height'] * $k];
        $image = imagecreatetruecolor($w, $h);
        imagealphablending($image, true);
        imagesavealpha($image, false);

        $background = $card['background'];
        if (isset($background['take'])) {
            $picture = $this->picture($files[$background['take']] ?? '');
            // Cover: the take fills the card, centred; blurred by shrinking then enlarging it.
            $scale = max($w / imagesx($picture), $h / imagesy($picture));
            [$sw, $sh] = [(int) ceil($w / $scale), (int) ceil($h / $scale)];
            $source = [(int) ((imagesx($picture) - $sw) / 2), (int) ((imagesy($picture) - $sh) / 2)];
            if ($background['blur']) {
                // Shrunk and blurred, then enlarged in two smooth steps: one step showed the pixels.
                $small = imagecreatetruecolor(max(1, intdiv($w, 32)), max(1, intdiv($h, 32)));
                imagecopyresampled($small, $picture, 0, 0, $source[0], $source[1], imagesx($small), imagesy($small), $sw, $sh);
                for ($i = 0; $i < 3; $i++) { imagefilter($small, IMG_FILTER_GAUSSIAN_BLUR); }
                $medium = imagescale($small, max(1, intdiv($w, 6)), max(1, intdiv($h, 6)), IMG_BILINEAR_FIXED);
                for ($i = 0; $i < 4; $i++) { imagefilter($medium, IMG_FILTER_GAUSSIAN_BLUR); }
                imagecopy($image, imagescale($medium, $w, $h, IMG_BILINEAR_FIXED), 0, 0, 0, 0, $w, $h);
            } else {
                imagecopyresampled($image, $picture, 0, 0, $source[0], $source[1], $w, $h, $sw, $sh);
            }
            if ($background['darken'] > 0) {
                imagefilledrectangle($image, 0, 0, $w, $h, imagecolorallocatealpha($image, 0, 0, 0, 127 - (int) round(127 * $background['darken'])));
            }
        } else {
            imagefilledrectangle($image, 0, 0, $w, $h, $this->ink($image, $background['color']));
        }

        foreach ($card['elements'] as $e) {
            $e = ['size' => ($e['size'] ?? 0) * $k, 'radius' => ($e['radius'] ?? 0) * $k] + $e;
            [$x, $y] = [(int) round($e['x'] * $w), (int) round($e['y'] * $h)];
            match ($e['type']) {
                'box' => $this->box($image, $x, $y, (int) round($e['w'] * $w), (int) round($e['h'] * $h), $e['radius'], $this->ink($image, $e['color'], $e['opacity'])),
                'image' => $this->place($image, $this->picture($files[$e['take']] ?? ''), $x, $y, (int) round($e['w'] * $w), $e['radius']),
                'text' => $this->write($image, $e, $x, $y, $w, $e['font'] !== null ? ($files[$e['font']] ?? $defaultFont) : $defaultFont),
            };
        }

        $out = imagecreatetruecolor($card['width'], $card['height']);
        imagecopyresampled($out, $image, 0, 0, 0, 0, $card['width'], $card['height'], $w, $h);
        ob_start();
        imagepng($out, null, 6);
        return (string) ob_get_clean();
    }

    /** Text wrapped to max_width, its block starting at y; x is its left edge, centre or right edge by align. */
    private function write(\GdImage $image, array $e, int $x, int $y, int $width, string $font): void
    {
        $size = $e['size'] * 0.75; // GD sizes are points
        $limit = $e['max_width'] * $width;
        $lines = [];
        foreach (preg_split('/\R/u', $e['text']) as $paragraph) {
            $line = '';
            foreach (preg_split('/\s+/u', trim($paragraph)) as $word) {
                $candidate = $line === '' ? $word : "$line $word";
                if ($line !== '' && $this->measure($size, $font, $candidate)[0] > $limit) { $lines[] = $line; $line = $word; }
                else { $line = $candidate; }
            }
            $lines[] = $line;
        }
        $color = $this->ink($image, $e['color']);
        $step = $e['size'] * $e['line_height'];
        foreach ($lines as $i => $line) {
            [$lineWidth, $ascent] = $this->measure($size, $font, $line);
            $left = match ($e['align']) { 'left' => $x, 'right' => $x - $lineWidth, default => $x - $lineWidth / 2 };
            imagettftext($image, $size, 0, (int) round($left), (int) round($y + $i * $step + $ascent), $color, $font, $line);
        }
    }

    /** @return array{0: float, 1: float} the width of a line and the height above its baseline */
    private function measure(float $size, string $font, string $text): array
    {
        $box = imagettfbbox($size, 0, $font, $text === '' ? ' ' : $text);
        if ($box === false) { throw new RuntimeException('The font cannot be read.'); }
        $probe = imagettfbbox($size, 0, $font, 'ÉHg');
        return [(float) ($box[2] - $box[0]), (float) (-($probe[7] ?? -$size))];
    }

    private function box(\GdImage $image, int $x, int $y, int $w, int $h, int $radius, int $color): void
    {
        $r = min($radius, intdiv($w, 2), intdiv($h, 2));
        if ($r <= 0) { imagefilledrectangle($image, $x, $y, $x + $w - 1, $y + $h - 1, $color); return; }
        // A translucent box is drawn once per pixel: the corners on a layer, then the layer onto the card.
        $layer = imagecreatetruecolor($w, $h);
        imagealphablending($layer, false);
        imagefill($layer, 0, 0, imagecolorallocatealpha($layer, 0, 0, 0, 127));
        $ink = imagecolorallocatealpha($layer, ($color >> 16) & 0xFF, ($color >> 8) & 0xFF, $color & 0xFF, ($color >> 24) & 0x7F);
        imagefilledrectangle($layer, $r, 0, $w - $r - 1, $h - 1, $ink);
        if ($h - 2 * $r > 0) { imagefilledrectangle($layer, 0, $r, $w - 1, $h - $r - 1, $ink); }
        // Each corner a quarter disc; GD's angles run clockwise from three o'clock.
        foreach ([[$r, $r, 180, 270], [$w - $r - 1, $r, 270, 360], [$r, $h - $r - 1, 90, 180], [$w - $r - 1, $h - $r - 1, 0, 90]] as [$cx, $cy, $from, $to]) {
            imagefilledarc($layer, $cx, $cy, 2 * $r, 2 * $r, $from, $to, $ink, IMG_ARC_PIE);
        }
        imagecopy($image, $layer, $x, $y, 0, 0, $w, $h);
    }

    /** An image at (x, y), w wide, its height from its own ratio; round corners through a mask. */
    private function place(\GdImage $image, \GdImage $picture, int $x, int $y, int $w, int $radius): void
    {
        $h = max(1, (int) round($w * imagesy($picture) / imagesx($picture)));
        if ($radius <= 0) { imagecopyresampled($image, $picture, $x, $y, 0, 0, $w, $h, imagesx($picture), imagesy($picture)); return; }
        $layer = imagecreatetruecolor($w, $h);
        imagealphablending($layer, false);
        imagefill($layer, 0, 0, imagecolorallocatealpha($layer, 0, 0, 0, 127));
        imagecopyresampled($layer, $picture, 0, 0, 0, 0, $w, $h, imagesx($picture), imagesy($picture));
        $r = min($radius, intdiv($w, 2), intdiv($h, 2));
        $clear = imagecolorallocatealpha($layer, 0, 0, 0, 127);
        for ($py = 0; $py < $r; $py++) {
            for ($px = 0; $px < $r; $px++) {
                if (($r - $px - 0.5) ** 2 + ($r - $py - 0.5) ** 2 <= $r * $r) { continue; }
                foreach ([[$px, $py], [$w - 1 - $px, $py], [$px, $h - 1 - $py], [$w - 1 - $px, $h - 1 - $py]] as [$cx, $cy]) { imagesetpixel($layer, $cx, $cy, $clear); }
            }
        }
        imagealphablending($image, true);
        imagecopy($image, $layer, $x, $y, 0, 0, $w, $h);
    }

    private function picture(string $path): \GdImage
    {
        $picture = is_file($path) ? @imagecreatefromstring((string) file_get_contents($path)) : false;
        if (!$picture instanceof \GdImage) { throw new RuntimeException('An image of the card cannot be read.'); }
        return $picture;
    }

    private function ink(\GdImage $image, string $hex, float $opacity = 1.0): int
    {
        return imagecolorallocatealpha($image, hexdec(substr($hex, 1, 2)), hexdec(substr($hex, 3, 2)), hexdec(substr($hex, 5, 2)), 127 - (int) round(127 * $opacity));
    }

    /** A system typeface for text without the brand's font. */
    public static function defaultFont(): string
    {
        foreach (['/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf', '/usr/share/fonts/dejavu/DejaVuSans.ttf', 'C:/Windows/Fonts/arial.ttf',
            '/usr/share/fonts/truetype/liberation/LiberationSans-Regular.ttf', '/System/Library/Fonts/Supplemental/Arial.ttf'] as $candidate) {
            if (is_file($candidate)) { return $candidate; }
        }
        throw new RuntimeException('No typeface for the card: give the brand font or install DejaVu on the server.');
    }

    private static function unit(mixed $v): float { return round(max(0.0, min(1.0, (float) $v)), 4); }

    private static function text(mixed $v, string $name): string
    {
        $text = trim((string) $v);
        if ($text === '' || mb_strlen($text) > 400) { throw new InvalidArgumentException("$name : 1 à 400 caractères."); }
        return $text;
    }

    private static function take(mixed $v, string $name): string
    {
        $id = trim((string) $v);
        if (!preg_match('/^[A-Za-z0-9_.:-]{1,80}$/', $id)) { throw new InvalidArgumentException("$name : un take_id."); }
        return $id;
    }

    private static function color(mixed $v, string $name): string
    {
        $hex = strtoupper(trim((string) $v));
        if (!preg_match('/^#[0-9A-F]{6}$/', $hex)) { throw new InvalidArgumentException("$name : une couleur #RRGGBB."); }
        return $hex;
    }
}
