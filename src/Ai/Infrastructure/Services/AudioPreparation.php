<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services;

use RuntimeException;
use Shared\Infrastructure\FileSystem\FileRemovalPurpose;
use Shared\Infrastructure\FileSystem\SafeFileRemover;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Makes a long meeting fit the transcription API (25 MB per file, t05, 28/09):
 * mono 16 kHz Opus at 24 kb/s keeps 1 h 30 near 16 MB, and a recording longer
 * than about two hours is cut into one-hour parts whose timestamps are shifted
 * back when merged. Needs ffmpeg and ffprobe on the server (FFMPEG_BINARY, or
 * the PATH); without them, meetings keep the 25 MB limit.
 */
class AudioPreparation
{
    /** Kept under the provider's 25 MB. */
    public const PART_MAX_BYTES = 24 * 1024 * 1024;
    // The meeting model refuses more than 1400 s per file and listens at about twice real time: five-minute
    // parts heard at once keep a long meeting within the request's 15 minutes (27/10).
    public const PART_SECONDS = 300;

    private ?string $ffmpeg;
    private ?string $ffprobe;

    public function __construct(?string $ffmpeg = null, private ?SafeFileRemover $files = null)
    {
        $finder = new ExecutableFinder();
        $this->ffmpeg = $ffmpeg ?: ((string) env('FFMPEG_BINARY', '') ?: $finder->find('ffmpeg'));
        $probe = $this->ffmpeg ? dirname($this->ffmpeg) . DIRECTORY_SEPARATOR . 'ffprobe' . (PHP_OS_FAMILY === 'Windows' ? '.exe' : '') : null;
        $this->ffprobe = $probe && is_file($probe) ? $probe : $finder->find('ffprobe');
    }

    private function files(): SafeFileRemover
    {
        return $this->files ??= new SafeFileRemover();
    }

    public function available(): bool
    {
        return $this->ffmpeg !== null && $this->ffprobe !== null;
    }

    /** Seconds of audio, or null when it cannot be read. */
    public function duration(string $bytes, string $extension): ?float
    {
        if (!$this->available()) { return null; }
        return $this->withFile($bytes, $extension, $this->probe(...));
    }

    /** A video file's picture as it plays, [width, height] (a phone's rotation applied), or null. */
    public function frameSize(string $path): ?array
    {
        if (!$this->available()) { return null; }
        $probe = new Process([$this->ffprobe, '-v', 'error', '-select_streams', 'v:0', '-show_entries', 'stream=width,height:stream_side_data=rotation', '-of', 'json', $path]);
        $probe->setTimeout(60)->run();
        $stream = json_decode($probe->getOutput(), true)['streams'][0] ?? null;
        if (!$probe->isSuccessful() || !isset($stream['width'], $stream['height'])) { return null; }
        $turned = abs((int) ($stream['side_data_list'][0]['rotation'] ?? 0)) % 180 === 90;
        return $turned ? [(int) $stream['height'], (int) $stream['width']] : [(int) $stream['width'], (int) $stream['height']];
    }

    private function probe(string $path): ?float
    {
        $probe = new Process([$this->ffprobe, '-v', 'error', '-show_entries', 'format=duration', '-of', 'default=noprint_wrappers=1:nokey=1', $path]);
        $probe->setTimeout(60)->run();
        $seconds = (float) trim($probe->getOutput());
        return $probe->isSuccessful() && $seconds > 0 ? $seconds : null;
    }

    /**
     * The audio as speech-sized parts for the provider, in order.
     *
     * @return list<array{bytes: string, offset: float, filename: string, mime_type: string}>
     */
    public function parts(string $bytes, string $extension): array
    {
        if (!$this->available()) { throw new RuntimeException('ffmpeg is not available.'); }
        return $this->withFile($bytes, $extension, function (string $path): array {
            $dir = $path . '.parts';
            mkdir($dir);
            try {
                // Always cut by length: a browser recording often carries no duration to decide on.
                $command = [
                    $this->ffmpeg, '-v', 'error', '-y', '-i', $path, '-vn', '-ac', '1', '-ar', '16000',
                    '-c:a', 'libopus', '-b:a', '24k', '-application', 'voip',
                    '-f', 'segment', '-segment_time', (string) self::PART_SECONDS, '-reset_timestamps', '1',
                    $dir . DIRECTORY_SEPARATOR . 'part-%03d.webm',
                ];
                $ffmpeg = new Process($command);
                $ffmpeg->setTimeout(900)->run();
                if (!$ffmpeg->isSuccessful()) { throw new RuntimeException('ffmpeg could not prepare the audio: ' . substr(trim($ffmpeg->getErrorOutput()), 0, 300)); }
                $files = glob($dir . DIRECTORY_SEPARATOR . 'part-*.webm') ?: [];
                sort($files);
                $parts = [];
                foreach ($files as $i => $file) {
                    $parts[] = ['bytes' => (string) file_get_contents($file), 'offset' => (float) ($i * self::PART_SECONDS),
                        'filename' => 'meeting-part-' . ($i + 1) . '.webm', 'mime_type' => 'audio/webm'];
                }
                if ($parts === []) { throw new RuntimeException('ffmpeg produced no audio.'); }
                return $parts;
            } finally {
                $this->files()->removeDirectory($dir, FileRemovalPurpose::TEMPORARY);
            }
        });
    }

    /** A short WebM (Opus) extract, e.g. a speaker's voice for the next parts of a meeting. */
    public function clip(string $bytes, string $extension, float $start, float $seconds): ?string
    {
        if (!$this->available()) { return null; }
        return $this->withFile($bytes, $extension, function (string $path) use ($start, $seconds): ?string {
            $out = $path . '.clip.webm';
            $ffmpeg = new Process([$this->ffmpeg, '-v', 'error', '-y', '-ss', sprintf('%.2f', $start), '-t', sprintf('%.2f', $seconds), '-i', $path,
                '-vn', '-ac', '1', '-ar', '16000', '-c:a', 'libopus', '-b:a', '24k', $out]);
            $ffmpeg->setTimeout(60)->run();
            try { return $ffmpeg->isSuccessful() && is_file($out) ? (string) file_get_contents($out) : null; } finally { $this->files()->removeFile($out, FileRemovalPurpose::TEMPORARY); }
        });
    }

    /**
     * A sound brought to an edit (t24): a voice recorded in the browser (WebM, MP4), any audio file, or
     * a video's sound, as an MP3 that every browser plays and the editor draws. Null when nothing is heard.
     */
    public function toMp3(string $bytes, string $extension): ?string
    {
        if (!$this->available()) { return null; }
        return $this->withFile($bytes, $extension, function (string $path): ?string {
            $out = $path . '.mp3';
            $ffmpeg = new Process([$this->ffmpeg, '-v', 'error', '-y', '-i', $path, '-vn', '-ac', '2', '-ar', '48000', '-c:a', 'libmp3lame', '-q:a', '2', $out]);
            $ffmpeg->setTimeout(300)->run();
            try { return $ffmpeg->isSuccessful() && is_file($out) && filesize($out) > 0 ? (string) file_get_contents($out) : null; } finally { $this->files()->removeFile($out, FileRemovalPurpose::TEMPORARY); }
        });
    }

    /**
     * A light copy of a film for a model that watches it (t14, 28/09): 360p, 12 fps,
     * mono sound. A 15 s spot weighs about 300 KB and is read for a few hundred tokens.
     */
    public function videoPreview(string $bytes, string $extension): ?string
    {
        if (!$this->available()) { return null; }
        return $this->withFile($bytes, $extension, function (string $path): ?string {
            $out = $path . '.preview.mp4';
            $ffmpeg = new Process([$this->ffmpeg, '-v', 'error', '-y', '-i', $path, '-vf', 'scale=-2:360,fps=12',
                '-c:v', 'libx264', '-crf', '32', '-preset', 'veryfast', '-c:a', 'aac', '-b:a', '48k', '-ac', '1', '-movflags', '+faststart', $out]);
            $ffmpeg->setTimeout(300)->run();
            try { return $ffmpeg->isSuccessful() && is_file($out) ? (string) file_get_contents($out) : null; } finally { $this->files()->removeFile($out, FileRemovalPurpose::TEMPORARY); }
        });
    }

    /**
     * One small JPEG to see a take at a glance (t14): eight frames of a video in a 4×2
     * grid, or an image scaled down. Kept small so an Agent can look at every take.
     */
    public function contactSheet(string $bytes, string $extension, bool $video): ?string
    {
        if (!$this->available()) { return null; }
        return $this->withFile($bytes, $extension, function (string $path) use ($video): ?string {
            $out = $path . '.sheet.jpg';
            $filter = 'scale=512:-2';
            if ($video) {
                $duration = max(0.5, $this->probe($path) ?? 5.0);
                $filter = sprintf('fps=%.4F,scale=320:-2,tile=4x2', 8 / $duration);
            }
            $ffmpeg = new Process([$this->ffmpeg, '-v', 'error', '-y', '-i', $path, '-vf', $filter, '-frames:v', '1', '-q:v', '5', $out]);
            $ffmpeg->setTimeout(120)->run();
            try { return $ffmpeg->isSuccessful() && is_file($out) ? (string) file_get_contents($out) : null; } finally { $this->files()->removeFile($out, FileRemovalPurpose::TEMPORARY); }
        });
    }

    /**
     * A take as the edit editor draws it (t24): its length, a strip of `$frames` small frames spread
     * over a video (one for an image) for the timeline and the pickers, and for a sound the peaks of
     * its waveform. A few kB where a thumbnail used to cost the video's first megabytes.
     *
     * @return array{duration: ?float, frames: int, strip: ?string, peaks: ?list<float>}
     */
    public function takePreview(string $bytes, string $extension, string $kind, int $frames = 8, int $height = 120, int $buckets = 240): array
    {
        if (!$this->available()) { return ['duration' => null, 'frames' => 0, 'strip' => null, 'peaks' => null]; }
        return $this->withFile($bytes, $extension, function (string $path) use ($kind, $frames, $height, $buckets): array {
            $duration = $kind === 'image' ? null : $this->probe($path);
            $answer = ['duration' => $duration !== null ? round($duration, 3) : null, 'frames' => 0, 'strip' => null, 'peaks' => null];
            if ($kind === 'video' || $kind === 'image') {
                $out = $path . '.strip.jpg';
                $count = $kind === 'video' ? $frames : 1;
                $length = max(0.2, $duration ?? 5.0);
                // Frames in the middle of each stretch of the take, not at 0 s (often black): start half a stretch in.
                $filter = $kind === 'video' ? sprintf('fps=%.5F,scale=-2:%d,tile=%dx1', $count / $length, $height, $count) : sprintf('scale=-2:%d', $height);
                $seek = $kind === 'video' ? ['-ss', sprintf('%.3F', $length / $count / 2)] : [];
                $ffmpeg = new Process([$this->ffmpeg, '-v', 'error', '-y', ...$seek, '-i', $path, '-vf', $filter, '-frames:v', '1', '-q:v', '6', $out]);
                $ffmpeg->setTimeout(120)->run();
                try {
                    if ($ffmpeg->isSuccessful() && is_file($out)) { $answer['strip'] = (string) file_get_contents($out); $answer['frames'] = $count; }
                } finally { $this->files()->removeFile($out, FileRemovalPurpose::TEMPORARY); }
            }
            if ($kind === 'audio') {
                // Mono at 2 kHz is plenty to draw a waveform: the loudest sample of each stretch, from 0 to 1.
                $ffmpeg = new Process([$this->ffmpeg, '-v', 'error', '-i', $path, '-vn', '-ac', '1', '-ar', '2000', '-f', 's16le', '-']);
                $ffmpeg->setTimeout(120)->run();
                $pcm = $ffmpeg->isSuccessful() ? $ffmpeg->getOutput() : '';
                $samples = $pcm === '' ? [] : array_values(unpack('s*', $pcm));
                if ($samples !== []) {
                    $size = max(1, (int) ceil(count($samples) / $buckets));
                    $peaks = [];
                    foreach (array_chunk($samples, $size) as $chunk) { $peaks[] = max(array_map('abs', $chunk)); }
                    $top = max(1, max($peaks));
                    $answer['peaks'] = array_map(fn (int $p) => round($p / $top, 2), $peaks);
                }
            }
            return $answer;
        });
    }

    /** @template T @param callable(string): T $use @return T */
    private function withFile(string $bytes, string $extension, callable $use): mixed
    {
        $base = (string) $this->files()->temporaryFile('audio');
        $path = $base . '.' . preg_replace('/[^a-z0-9]/', '', strtolower($extension));
        file_put_contents($path, $bytes);
        try { return $use($path); } finally {
            $this->files()->removeFile($path, FileRemovalPurpose::TEMPORARY);
            $this->files()->removeFile($base, FileRemovalPurpose::TEMPORARY);
        }
    }
}
