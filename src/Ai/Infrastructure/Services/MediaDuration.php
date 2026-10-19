<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services;

use Psr\Http\Message\UploadedFileInterface;

/**
 * La durée d'un média fourni à une génération, lue dans son en-tête : l'hébergement
 * n'a pas ffprobe. Un lipsync, des bruitages ou un agrandissement se paient selon
 * cette durée (CostCalculator::estimate).
 *
 * MP4/MOV/M4A (mvhd), WebM/Matroska (Info/Duration), WAV, FLAC, OGG (Vorbis, Opus)
 * et MP3 (Xing/Info, VBRI, sinon débit constant). Autre chose rend null, et
 * l'estimation garde le prix d'une génération.
 */
final class MediaDuration
{
    /** Le plus long des médias fournis en entrées nommées (media_<clé>), en secondes. */
    public static function ofInputs(array $params): ?float
    {
        $longest = null;
        foreach ($params as $key => $files) {
            if (!is_string($key) || !str_starts_with($key, 'media_')) { continue; }
            foreach (is_array($files) ? $files : [$files] as $file) {
                if (!$file instanceof UploadedFileInterface) { continue; }
                $stream = $file->getStream();
                $resource = fopen('php://temp', 'w+b');
                try {
                    if ($stream->isSeekable()) { $stream->rewind(); }
                    fwrite($resource, $stream->getContents());
                    if ($stream->isSeekable()) { $stream->rewind(); }
                    $seconds = self::seconds($resource);
                } finally { fclose($resource); }
                if ($seconds !== null) { $longest = max($longest ?? 0.0, $seconds); }
            }
        }

        return $longest;
    }

    /** @param resource $stream Rend la durée en secondes, ou null pour un format inconnu. */
    public static function seconds($stream): ?float
    {
        if (!(stream_get_meta_data($stream)['seekable'] ?? false)) {
            $copy = fopen('php://temp', 'w+b');
            stream_copy_to_stream($stream, $copy);
            $stream = $copy;
        }
        $size = (int) (fstat($stream)['size'] ?? 0);
        fseek($stream, 0);
        $head = (string) fread($stream, 16);
        try {
            $seconds = match (true) {
                substr($head, 4, 4) === 'ftyp' => self::mp4($stream, $size),
                str_starts_with($head, "\x1A\x45\xDF\xA3") => self::matroska($stream),
                str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WAVE' => self::wav($stream, $size),
                str_starts_with($head, 'fLaC') => self::flac($stream),
                str_starts_with($head, 'OggS') => self::ogg($stream, $size),
                str_starts_with($head, 'ID3') || (strlen($head) > 1 && ord($head[0]) === 0xFF && (ord($head[1]) & 0xE0) === 0xE0) => self::mp3($stream, $size),
                default => null,
            };
        } catch (\Throwable) {
            // Un en-tête tronqué ou inattendu : durée inconnue, jamais une erreur de génération.
            $seconds = null;
        }

        return $seconds !== null && $seconds > 0 && is_finite($seconds) ? round($seconds, 3) : null;
    }

    /** Les atomes de premier niveau : le moov (souvent à la fin) porte mvhd. */
    private static function mp4($stream, int $size): ?float
    {
        $at = 0;
        while ($at + 8 <= $size) {
            fseek($stream, $at);
            $header = (string) fread($stream, 8);
            if (strlen($header) < 8) { return null; }
            $length = unpack('N', $header)[1];
            $type = substr($header, 4, 4);
            $skip = 8;
            if ($length === 1) { $length = unpack('J', (string) fread($stream, 8))[1]; $skip = 16; }
            elseif ($length === 0) { $length = $size - $at; }
            if ($length < $skip) { return null; }
            if ($type === 'moov') {
                $moov = (string) fread($stream, (int) min($length - $skip, 16 * 1024 * 1024));
                $i = strpos($moov, 'mvhd');
                if ($i === false || strlen($moov) < $i + 32) { return null; }
                // version (1) et drapeaux (3), puis dates de création et de modification : 4 ou 8 octets.
                $body = $i + 8;
                [$scale, $duration] = ord($moov[$i + 4]) === 1
                    ? [unpack('N', substr($moov, $body + 16, 4))[1], unpack('J', substr($moov, $body + 20, 8))[1]]
                    : [unpack('N', substr($moov, $body + 8, 4))[1], unpack('N', substr($moov, $body + 12, 4))[1]];
                return $scale > 0 ? $duration / $scale : null;
            }
            $at += $length;
        }

        return null;
    }

    /** WebM/Matroska : Segment > Info > TimecodeScale et Duration, avant les images. */
    private static function matroska($stream): ?float
    {
        fseek($stream, 0);
        $bytes = (string) fread($stream, 1024 * 1024);
        $at = 0;
        [$id, $size, $at] = self::element($bytes, $at);          // en-tête EBML
        $at += $size;
        [$id, $size, $at] = self::element($bytes, $at);
        if ($id !== 0x18538067) { return null; }                  // Segment
        $end = $size === null ? strlen($bytes) : min(strlen($bytes), $at + $size);
        while ($at < $end) {
            [$id, $size, $at] = self::element($bytes, $at);
            if ($id === 0x1F43B675 || $size === null) { return null; }  // Cluster : plus d'Info à venir
            if ($id !== 0x1549A966) { $at += $size; continue; }         // Info
            [$scale, $duration, $stop] = [1000000, null, $at + $size];
            while ($at < $stop) {
                [$child, $length, $at] = self::element($bytes, $at);
                $value = substr($bytes, $at, (int) $length);
                if ($child === 0x2AD7B1) { $scale = (int) hexdec(bin2hex($value)); }
                if ($child === 0x4489) { $duration = $length === 4 ? unpack('G', $value)[1] : unpack('E', $value)[1]; }
                $at += $length;
            }
            return $duration === null ? null : $duration * $scale / 1e9;
        }

        return null;
    }

    /** @return array{0:int,1:?int,2:int} Identifiant, taille (null si inconnue) et position des données. */
    private static function element(string $bytes, int $at): array
    {
        $vint = function (bool $keepMarker) use ($bytes, &$at): ?int {
            $first = ord($bytes[$at] ?? "\0");
            $length = 1;
            while ($length <= 8 && !($first & (0x80 >> ($length - 1)))) { $length++; }
            if ($length > 8) { throw new \UnexpectedValueException('EBML'); }
            $value = $keepMarker ? $first : $first & (0xFF >> $length);
            $unknown = $value === (0xFF >> $length);
            for ($i = 1; $i < $length; $i++) { $byte = ord($bytes[$at + $i] ?? "\0"); $value = ($value << 8) | $byte; $unknown = $unknown && $byte === 0xFF; }
            $at += $length;
            return !$keepMarker && $unknown ? null : $value;
        };
        $id = $vint(true);
        $size = $vint(false);

        return [(int) $id, $size, $at];
    }

    private static function wav($stream, int $size): ?float
    {
        [$rate, $at] = [null, 12];
        while ($at + 8 <= $size) {
            fseek($stream, $at);
            $chunk = (string) fread($stream, 8);
            $length = unpack('V', substr($chunk, 4, 4))[1];
            if (str_starts_with($chunk, 'fmt ')) { $rate = unpack('V', substr((string) fread($stream, 12), 8, 4))[1]; }
            if (str_starts_with($chunk, 'data')) {
                // Un WAV écrit en flux laisse la taille à 0 ou au maximum : le reste du fichier.
                $data = $length === 0 || $length === 0xFFFFFFFF ? $size - $at - 8 : $length;
                return $rate ? $data / $rate : null;
            }
            $at += 8 + $length + ($length % 2);
        }

        return null;
    }

    private static function flac($stream): ?float
    {
        fseek($stream, 4);
        $block = (string) fread($stream, 4 + 18);
        if ((ord($block[0]) & 0x7F) !== 0) { return null; }  // STREAMINFO vient toujours en premier
        $bits = unpack('J', substr($block, 4 + 10, 8))[1];
        $rate = ($bits >> 44) & 0xFFFFF;
        $samples = $bits & 0xFFFFFFFFF;

        return $rate > 0 && $samples > 0 ? $samples / $rate : null;
    }

    /** OGG : la position (granule) de la dernière page, au débit d'échantillonnage du flux. */
    private static function ogg($stream, int $size): ?float
    {
        fseek($stream, 0);
        $head = (string) fread($stream, 256);
        if (($i = strpos($head, "\x01vorbis")) !== false) { [$rate, $skip] = [unpack('V', substr($head, $i + 12, 4))[1], 0]; }
        elseif (($i = strpos($head, 'OpusHead')) !== false) { [$rate, $skip] = [48000, unpack('v', substr($head, $i + 10, 2))[1]]; }
        else { return null; }
        fseek($stream, max(0, $size - 65536));
        $tail = (string) fread($stream, 65536);
        $page = strrpos($tail, 'OggS');
        if ($page === false || $rate <= 0) { return null; }

        return (unpack('P', substr($tail, $page + 6, 8))[1] - $skip) / $rate;
    }

    private static function mp3($stream, int $size): ?float
    {
        fseek($stream, 0);
        $at = 0;
        $id3 = (string) fread($stream, 10);
        if (str_starts_with($id3, 'ID3')) {
            $at = 10 + ((ord($id3[6]) & 0x7F) << 21 | (ord($id3[7]) & 0x7F) << 14 | (ord($id3[8]) & 0x7F) << 7 | (ord($id3[9]) & 0x7F));
        }
        fseek($stream, $at);
        $window = (string) fread($stream, 8192);
        for ($i = 0; $i + 4 <= strlen($window); $i++) {
            if (ord($window[$i]) !== 0xFF || (ord($window[$i + 1]) & 0xE0) !== 0xE0) { continue; }
            $h = unpack('N', substr($window, $i, 4))[1];
            [$version, $layer, $bitrateIndex, $rateIndex] = [($h >> 19) & 3, ($h >> 17) & 3, ($h >> 12) & 15, ($h >> 10) & 3];
            if ($layer !== 1 || $version === 1 || $bitrateIndex === 0 || $bitrateIndex === 15 || $rateIndex === 3) { continue; }  // Layer III seulement
            $mpeg1 = $version === 3;
            $rate = [44100, 48000, 32000][$rateIndex] / ($mpeg1 ? 1 : ($version === 2 ? 2 : 4));
            $bitrate = ($mpeg1 ? [0, 32, 40, 48, 56, 64, 80, 96, 112, 128, 160, 192, 224, 256, 320] : [0, 8, 16, 24, 32, 40, 48, 56, 64, 80, 96, 112, 128, 144, 160])[$bitrateIndex] * 1000;
            $perFrame = $mpeg1 ? 1152 : 576;
            $mono = (($h >> 6) & 3) === 3;
            // Débit variable : le nombre d'images est écrit dans l'en-tête Xing/Info ou VBRI.
            $xing = $i + 4 + ($mpeg1 ? ($mono ? 17 : 32) : ($mono ? 9 : 17));
            $tag = substr($window, $xing, 4);
            if (($tag === 'Xing' || $tag === 'Info') && (unpack('N', substr($window, $xing + 4, 4))[1] & 1)) {
                return unpack('N', substr($window, $xing + 8, 4))[1] * $perFrame / $rate;
            }
            if (substr($window, $i + 36, 4) === 'VBRI') { return unpack('N', substr($window, $i + 36 + 14, 4))[1] * $perFrame / $rate; }

            return ($size - $at - $i) * 8 / $bitrate;
        }

        return null;
    }
}
