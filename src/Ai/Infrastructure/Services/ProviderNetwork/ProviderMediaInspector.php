<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\ProviderNetwork;

use Ai\Domain\Exceptions\ApiException;

/** Validates provider media from bytes before it reaches public storage. */
final class ProviderMediaInspector
{
    private const MAX_IMAGE_DIMENSION = 16384;
    private const MAX_IMAGE_PIXELS = 40_000_000;

    public static function inspectImage(
        string $contents,
        string $declaredType,
    ): ProviderMediaType {
        $info = @getimagesizefromstring($contents);
        if (!is_array($info)) {
            throw new ApiException('Provider returned invalid image bytes.');
        }

        $width = (int) $info[0];
        $height = (int) $info[1];
        if (
            $width < 1
            || $height < 1
            || $width > self::MAX_IMAGE_DIMENSION
            || $height > self::MAX_IMAGE_DIMENSION
            || $width * $height > self::MAX_IMAGE_PIXELS
        ) {
            throw new ApiException('Provider returned unsafe image dimensions.');
        }

        $media = match ((int) $info[2]) {
            IMAGETYPE_GIF => new ProviderMediaType('image/gif', 'gif'),
            IMAGETYPE_JPEG => new ProviderMediaType('image/jpeg', 'jpg'),
            IMAGETYPE_PNG => new ProviderMediaType('image/png', 'png'),
            IMAGETYPE_WEBP => new ProviderMediaType('image/webp', 'webp'),
            default => throw new ApiException(
                'Provider returned an unsupported image format.'
            ),
        };

        if (self::normalizeImageType($declaredType) !== $media->contentType) {
            throw new ApiException('Provider image MIME type does not match its bytes.');
        }

        if (!self::hasStrictImageEnvelope($contents, (int) $info[2])) {
            throw new ApiException('Provider image has a malformed or polyglot envelope.');
        }

        $image = @imagecreatefromstring($contents);
        if (!$image) {
            throw new ApiException('Provider image could not be decoded safely.');
        }
        imagedestroy($image);

        return $media;
    }

    public static function inspectAudio(
        string $contents,
        string $declaredType,
    ): ProviderMediaType {
        $media = match (true) {
            self::hasStrictWaveEnvelope($contents) => new ProviderMediaType(
                'audio/wav',
                'wav',
            ),
            self::hasStrictOggEnvelope($contents) => new ProviderMediaType(
                'audio/ogg',
                'ogg',
            ),
            self::hasStrictIsoBaseMediaEnvelope($contents) => new ProviderMediaType(
                'audio/mp4',
                'm4a',
            ),
            self::hasStrictAacEnvelope($contents) => new ProviderMediaType(
                'audio/aac',
                'aac',
            ),
            self::hasStrictMp3Envelope($contents) => new ProviderMediaType(
                'audio/mpeg',
                'mp3',
            ),
            self::hasWebmEnvelope($contents) => new ProviderMediaType(
                'audio/webm',
                'webm',
            ),
            self::hasFlacEnvelope($contents) => new ProviderMediaType(
                'audio/flac',
                'flac',
            ),
            default => throw new ApiException(
                'Provider returned unsupported audio bytes.'
            ),
        };

        // A provider that ships audio as a plain binary stream declares
        // nothing, so there is nothing to contradict. The envelope above has
        // already identified the format from the bytes themselves.
        if (
            self::baseType($declaredType) !== 'application/octet-stream'
            && self::normalizeAudioType($declaredType) !== $media->contentType
        ) {
            throw new ApiException('Provider audio MIME type does not match its bytes.');
        }

        return $media;
    }

    public static function inspectVideo(
        string $contents,
        string $declaredType,
    ): ProviderMediaType {
        if (self::hasWebmEnvelope($contents)) {
            $media = new ProviderMediaType('video/webm', 'webm');
        } elseif (self::hasStrictIsoBaseMediaEnvelope($contents)) {
            $brand = substr($contents, 8, 4);
            $media = match ($brand) {
                'qt  ' => new ProviderMediaType('video/quicktime', 'mov'),
                'M4V ', 'M4VH', 'M4VP' => new ProviderMediaType(
                    'video/x-m4v',
                    'm4v',
                ),
                default => new ProviderMediaType('video/mp4', 'mp4'),
            };
        } else {
            throw new ApiException('Provider returned unsupported video bytes.');
        }

        if (self::normalizeVideoType($declaredType) !== $media->contentType) {
            throw new ApiException('Provider video MIME type does not match its bytes.');
        }

        return $media;
    }

    private static function normalizeImageType(string $type): string
    {
        return match (self::baseType($type)) {
            'image/jpg' => 'image/jpeg',
            'image/x-png' => 'image/png',
            default => self::baseType($type),
        };
    }

    private static function normalizeAudioType(string $type): string
    {
        return match (self::baseType($type)) {
            'application/ogg' => 'audio/ogg',
            'audio/mp3' => 'audio/mpeg',
            'audio/m4a', 'audio/x-m4a' => 'audio/mp4',
            'audio/x-wav' => 'audio/wav',
            'video/webm' => 'audio/webm',
            default => self::baseType($type),
        };
    }

    private static function normalizeVideoType(string $type): string
    {
        return self::baseType($type);
    }

    private static function baseType(string $type): string
    {
        return strtolower(trim(strtok($type, ';') ?: ''));
    }

    private static function hasStrictImageEnvelope(
        string $contents,
        int $type,
    ): bool {
        return match ($type) {
            IMAGETYPE_GIF => (
                str_starts_with($contents, 'GIF87a')
                || str_starts_with($contents, 'GIF89a')
            ) && str_ends_with($contents, "\x3B"),
            IMAGETYPE_JPEG => str_starts_with($contents, "\xFF\xD8")
                && str_ends_with($contents, "\xFF\xD9"),
            IMAGETYPE_PNG => self::hasStrictPngEnvelope($contents),
            IMAGETYPE_WEBP => self::hasStrictWebpEnvelope($contents),
            default => false,
        };
    }

    private static function hasStrictPngEnvelope(string $contents): bool
    {
        if (!str_starts_with($contents, "\x89PNG\r\n\x1A\n")) {
            return false;
        }

        $total = strlen($contents);
        $offset = 8;
        while ($offset + 12 <= $total) {
            $unpacked = unpack('Nlength', substr($contents, $offset, 4));
            $length = is_array($unpacked) ? (int) ($unpacked['length'] ?? -1) : -1;
            if ($length < 0 || $length > $total - $offset - 12) {
                return false;
            }

            $type = substr($contents, $offset + 4, 4);
            $next = $offset + 12 + $length;
            if ($type === 'IEND') {
                return $length === 0 && $next === $total;
            }

            $offset = $next;
        }

        return false;
    }

    private static function hasStrictWebpEnvelope(string $contents): bool
    {
        if (
            strlen($contents) < 12
            || substr($contents, 0, 4) !== 'RIFF'
            || substr($contents, 8, 4) !== 'WEBP'
        ) {
            return false;
        }

        $unpacked = unpack('Vlength', substr($contents, 4, 4));
        $length = is_array($unpacked) ? (int) ($unpacked['length'] ?? -1) : -1;

        return $length >= 4 && $length + 8 === strlen($contents);
    }

    private static function hasStrictWaveEnvelope(string $contents): bool
    {
        if (
            strlen($contents) < 12
            || substr($contents, 0, 4) !== 'RIFF'
            || substr($contents, 8, 4) !== 'WAVE'
        ) {
            return false;
        }

        $unpacked = unpack('Vlength', substr($contents, 4, 4));
        $length = is_array($unpacked) ? (int) ($unpacked['length'] ?? -1) : -1;

        return $length >= 4 && $length + 8 === strlen($contents);
    }

    private static function hasStrictOggEnvelope(string $contents): bool
    {
        $total = strlen($contents);
        $offset = 0;
        $pages = 0;
        $lastPageIsEnd = false;

        while ($offset + 27 <= $total) {
            if (
                substr($contents, $offset, 4) !== 'OggS'
                || ord($contents[$offset + 4]) !== 0
            ) {
                return false;
            }

            $segmentCount = ord($contents[$offset + 26]);
            $tableEnd = $offset + 27 + $segmentCount;
            if ($tableEnd > $total) {
                return false;
            }

            $payloadLength = 0;
            for ($index = $offset + 27; $index < $tableEnd; $index++) {
                $payloadLength += ord($contents[$index]);
            }

            $pageEnd = $tableEnd + $payloadLength;
            if ($pageEnd > $total) {
                return false;
            }

            $lastPageIsEnd = (ord($contents[$offset + 5]) & 0x04) !== 0;
            $offset = $pageEnd;
            $pages++;
        }

        return $pages > 0 && $offset === $total && $lastPageIsEnd;
    }

    private static function hasStrictIsoBaseMediaEnvelope(string $contents): bool
    {
        $total = strlen($contents);
        $offset = 0;
        $boxes = 0;

        while ($offset + 8 <= $total) {
            $unpacked = unpack('Nsize', substr($contents, $offset, 4));
            $size = is_array($unpacked) ? (int) ($unpacked['size'] ?? -1) : -1;
            $headerSize = 8;

            if ($size === 1) {
                if ($offset + 16 > $total) {
                    return false;
                }
                $large = unpack('Nhigh/Nlow', substr($contents, $offset + 8, 8));
                if (!is_array($large) || (int) $large['high'] !== 0) {
                    return false;
                }
                $size = (int) $large['low'];
                $headerSize = 16;
            } elseif ($size === 0) {
                $size = $total - $offset;
            }

            if ($size < $headerSize || $offset + $size > $total) {
                return false;
            }

            $type = substr($contents, $offset + 4, 4);
            if ($boxes === 0 && $type !== 'ftyp') {
                return false;
            }

            $offset += $size;
            $boxes++;
        }

        return $boxes > 0 && $offset === $total;
    }

    private static function hasWebmEnvelope(string $contents): bool
    {
        return strlen($contents) >= 12
            && str_starts_with($contents, "\x1A\x45\xDF\xA3")
            && str_contains(substr($contents, 0, 4096), "\x42\x82\x84webm");
    }

    private static function hasStrictAacEnvelope(string $contents): bool
    {
        $total = strlen($contents);
        $offset = 0;
        $frames = 0;

        while ($offset + 7 <= $total) {
            $first = ord($contents[$offset]);
            $second = ord($contents[$offset + 1]);
            if ($first !== 0xFF || ($second & 0xF6) !== 0xF0) {
                return false;
            }

            $headerLength = ($second & 0x01) === 1 ? 7 : 9;
            if ($offset + $headerLength > $total) {
                return false;
            }

            $third = ord($contents[$offset + 3]);
            $fourth = ord($contents[$offset + 4]);
            $fifth = ord($contents[$offset + 5]);
            $frameLength = (($third & 0x03) << 11)
                | ($fourth << 3)
                | (($fifth & 0xE0) >> 5);
            if ($frameLength < $headerLength || $offset + $frameLength > $total) {
                return false;
            }

            $offset += $frameLength;
            $frames++;
        }

        return $frames > 0 && $offset === $total;
    }

    private static function hasStrictMp3Envelope(string $contents): bool
    {
        $total = strlen($contents);
        $offset = 0;

        if (str_starts_with($contents, 'ID3')) {
            if ($total < 10) {
                return false;
            }

            $size = 0;
            for ($index = 6; $index <= 9; $index++) {
                $byte = ord($contents[$index]);
                if ($byte > 0x7F) {
                    return false;
                }
                $size = ($size << 7) | $byte;
            }

            $offset = 10 + $size + ((ord($contents[5]) & 0x10) !== 0 ? 10 : 0);
            if ($offset > $total) {
                return false;
            }
        }

        $frames = 0;
        while ($offset + 4 <= $total) {
            if (
                $total - $offset === 128
                && substr($contents, $offset, 3) === 'TAG'
            ) {
                $offset = $total;
                break;
            }

            $length = self::mp3FrameLength(substr($contents, $offset, 4));
            if ($length < 4 || $offset + $length > $total) {
                return false;
            }

            $offset += $length;
            $frames++;
        }

        return $frames > 0 && $offset === $total;
    }

    private static function mp3FrameLength(string $header): int
    {
        if (strlen($header) !== 4 || ord($header[0]) !== 0xFF) {
            return 0;
        }

        $second = ord($header[1]);
        $third = ord($header[2]);
        if (($second & 0xE0) !== 0xE0) {
            return 0;
        }

        $version = ($second >> 3) & 0x03;
        $layer = ($second >> 1) & 0x03;
        $bitrateIndex = ($third >> 4) & 0x0F;
        $sampleRateIndex = ($third >> 2) & 0x03;
        $padding = ($third >> 1) & 0x01;
        if (
            $version === 1
            || $layer === 0
            || $bitrateIndex === 0
            || $bitrateIndex === 15
            || $sampleRateIndex === 3
        ) {
            return 0;
        }

        $mpegOneRates = [
            3 => [0, 32, 64, 96, 128, 160, 192, 224, 256, 288, 320, 352, 384, 416, 448],
            2 => [0, 32, 48, 56, 64, 80, 96, 112, 128, 160, 192, 224, 256, 320, 384],
            1 => [0, 32, 40, 48, 56, 64, 80, 96, 112, 128, 160, 192, 224, 256, 320],
        ];
        $mpegTwoRates = [
            3 => [0, 32, 48, 56, 64, 80, 96, 112, 128, 144, 160, 176, 192, 224, 256],
            2 => [0, 8, 16, 24, 32, 40, 48, 56, 64, 80, 96, 112, 128, 144, 160],
            1 => [0, 8, 16, 24, 32, 40, 48, 56, 64, 80, 96, 112, 128, 144, 160],
        ];

        $bitrate = ($version === 3 ? $mpegOneRates : $mpegTwoRates)[$layer][$bitrateIndex] * 1000;
        $sampleRate = [44100, 48000, 32000][$sampleRateIndex];
        if ($version === 2) {
            $sampleRate = intdiv($sampleRate, 2);
        } elseif ($version === 0) {
            $sampleRate = intdiv($sampleRate, 4);
        }

        if ($layer === 3) {
            return (int) floor((12 * $bitrate / $sampleRate + $padding) * 4);
        }

        $coefficient = $layer === 1 && $version !== 3 ? 72 : 144;
        return (int) floor($coefficient * $bitrate / $sampleRate + $padding);
    }

    private static function hasFlacEnvelope(string $contents): bool
    {
        if (!str_starts_with($contents, 'fLaC')) {
            return false;
        }

        $total = strlen($contents);
        $offset = 4;
        while ($offset + 4 <= $total) {
            $first = ord($contents[$offset]);
            $length = (ord($contents[$offset + 1]) << 16)
                | (ord($contents[$offset + 2]) << 8)
                | ord($contents[$offset + 3]);
            $offset += 4 + $length;
            if ($offset > $total) {
                return false;
            }

            if (($first & 0x80) !== 0) {
                return $offset + 2 <= $total
                    && ord($contents[$offset]) === 0xFF
                    && (ord($contents[$offset + 1]) & 0xFE) === 0xF8;
            }
        }

        return false;
    }
}
