<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Editing;

use Ai\Application\Editing\Timeline;
use RuntimeException;
use Shared\Infrastructure\FileSystem\FileRemovalPurpose;
use Shared\Infrastructure\FileSystem\SafeFileRemover;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Renders a Timeline with ffmpeg on the server (t16 lot 1, 28/09): cuts, speed,
 * transitions, LUT, titles in the brand's typeface, logo, music and voice with
 * fades, loudness. Every file sits in one working folder and ffmpeg runs from it,
 * so the filter graph names files without paths (no Windows drive colons to escape).
 */
final class TimelineRenderer
{
    private ?string $ffmpeg;
    /** Called every 15 s while a long ffmpeg step runs (t15): the render worker keeps its lease meanwhile. */
    private ?\Closure $tick = null;

    public function __construct(?string $ffmpeg = null, private ?SafeFileRemover $files = null)
    {
        $this->ffmpeg = $ffmpeg ?: ((string) env('FFMPEG_BINARY', '') ?: (new ExecutableFinder())->find('ffmpeg'));
    }

    private function files(): SafeFileRemover
    {
        return $this->files ??= new SafeFileRemover();
    }

    public function available(): bool
    {
        return $this->ffmpeg !== null;
    }

    /**
     * @param array<string, array{file: string, duration: ?float}> $media each take by id: its file name inside $dir, and its length
     * @return array{bytes: string, duration: float}
     */
    public function render(array $timeline, array $media, string $dir, int $timeout = 110, bool $preview = false, ?\Closure $tick = null): array
    {
        if (!$this->available()) { throw new RuntimeException('ffmpeg is not available.'); }
        $this->tick = $tick;
        try { return $this->renderNow($timeline, $media, $dir, $timeout, $preview); }
        finally { $this->tick = null; }
    }

    /** Seconds every render spends before the film itself (media, measures, muxing). */
    public const START = 15;
    /**
     * Seconds per unit of work until a server has measured its own (MissionMedia::renderRate): a 53 s film
     * of about 30 shots took 182 s at 1080p on the recette server (2 cores, 30/09).
     */
    public const RATE = 2.5;

    /**
     * How long a render takes (t24): a fixed start, then its work at $rate seconds a unit. The first
     * formula counted shots without an out point as nothing and left the shots' own cost out: a
     * 19.6 s film of 8 shots announced 20 s took 51.
     */
    public static function expectedSeconds(array $timeline, array $durations = [], ?float $rate = null): int
    {
        return (int) ceil(self::START + ($rate ?? self::RATE) * self::workload($timeline, $durations));
    }

    /**
     * A render's work: the film's seconds times its pixels (1080p = 1), plus half a second a shot, each
     * being opened, framed and graded. A shot without an out point runs to the end of its take, 5 s when
     * its length is not known ($durations by take).
     */
    public static function workload(array $timeline, array $durations = []): float
    {
        $seconds = 0.0;
        foreach ($timeline['clips'] ?? [] as $clip) {
            $end = $clip['out'] ?? $durations[$clip['take'] ?? ''] ?? 5.0;
            $seconds += Timeline::clipLength(['speed' => max(0.05, (float) ($clip['speed'] ?? 1)), 'speed_end' => $clip['speed_end'] ?? null], max(0.0, (float) $end - (float) ($clip['in'] ?? 0)));
        }
        $pixels = (($timeline['format']['width'] ?? 1920) * ($timeline['format']['height'] ?? 1080)) / (1920 * 1080);
        return round($seconds * max(0.25, $pixels) + 0.5 * count($timeline['clips'] ?? []), 3);
    }

    private function renderNow(array $timeline, array $media, string $dir, int $timeout, bool $preview): array
    {
        // Which shots carry their own sound (t17): only those asked for are opened.
        foreach ($timeline['clips'] as $clip) {
            if (($clip['volume'] ?? 0) > 0 && !isset($media[$clip['take']]['audio'])) {
                $media[$clip['take']]['audio'] = $this->hasSound($dir . DIRECTORY_SEPARATOR . $media[$clip['take']]['file']);
            }
        }
        $timeline = $this->prepare($timeline, $media, $dir);
        // Loudness in two passes (t17): measured first, then corrected linearly, so the mix keeps its dynamics.
        $measured = $preview ? null : $this->measureMix($timeline, $media, $dir);
        [$args, $graph, $duration] = $this->plan($preview ? self::small($timeline) : $timeline, $media, $dir, $preview, $measured);
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'graph.txt', $graph);
        $process = $this->run(new Process([$this->ffmpeg, '-v', 'error', '-y', ...$args], $dir), $timeout);
        $out = $dir . DIRECTORY_SEPARATOR . 'montage.mp4';
        if (!$process->isSuccessful() || !is_file($out)) { throw new RuntimeException('The edit could not be rendered: ' . mb_substr(trim($process->getErrorOutput()), 0, 400)); }
        return ['bytes' => (string) file_get_contents($out), 'duration' => $duration, 'loudness' => $preview ? null : $this->loudness($out, $timeline['loudness']),
            'light' => $preview ? null : $this->light($out, $timeline['format'], $dir, $timeout)];
    }

    /**
     * The film made light for the screen (t24 step 7): its short side at 720 px at most, about 2.5 Mb/s,
     * where the delivered one runs to 16 (43 MB for 29 s, 122 MB for 60 s, slow to open). Watched in the
     * app; the original stays for delivery, export and 4K. Null when it could not be made: the film is shown.
     */
    private function light(string $film, array $format, string $dir, int $timeout): ?string
    {
        [$w, $h] = [(int) ($format['width'] ?? 1920), (int) ($format['height'] ?? 1080)];
        $scale = $w >= $h ? '-2:' . (2 * intdiv(min(720, $h), 2)) : (2 * intdiv(min(720, $w), 2)) . ':-2';
        $out = $dir . DIRECTORY_SEPARATOR . 'light.mp4';
        try {
            $process = $this->run(new Process([$this->ffmpeg, '-v', 'error', '-y', '-i', $film, '-vf', 'scale=' . $scale, '-c:v', 'libx264', '-preset', 'veryfast',
                '-crf', '27', '-maxrate', '2500k', '-bufsize', '5000k', '-pix_fmt', 'yuv420p', '-c:a', 'aac', '-b:a', '128k', '-movflags', '+faststart', $out], $dir), $timeout);
        } catch (\Throwable) { return null; }
        return $process->isSuccessful() && is_file($out) ? (string) file_get_contents($out) : null;
    }

    /**
     * The delivered file measured as a broadcaster would (EBU R128, t17): integrated loudness in LUFS,
     * true peak in dBTP, and the target it was mixed for. Null when there is no sound to measure.
     *
     * @return null|array{integrated: float, true_peak: float, target: float}
     */
    public function loudness(string $file, float $target): ?array
    {
        $process = new Process([$this->ffmpeg, '-hide_banner', '-nostats', '-i', $file, '-map', '0:a:0', '-af', 'ebur128=peak=true', '-f', 'null', '-']);
        $process->setTimeout(120)->run();
        $log = $process->getErrorOutput();
        if (!preg_match('/Integrated loudness:\s+I:\s+(-?[\d.]+|-inf) LUFS/', $log, $i) || !preg_match('/True peak:\s+Peak:\s+(-?[\d.]+|-inf) dBFS/', $log, $p)) { return null; }
        return ['integrated' => $i[1] === '-inf' ? -70.0 : (float) $i[1], 'true_peak' => $p[1] === '-inf' ? -70.0 : (float) $p[1], 'target' => $target];
    }

    /** A step run to its end, with a sign of life every 15 s for whoever waits on it. */
    private function run(Process $process, int $timeout): Process
    {
        $process->setTimeout($timeout)->start();
        $beat = microtime(true);
        while ($process->isRunning()) {
            $process->checkTimeout();
            usleep(200000);
            if ($this->tick !== null && microtime(true) - $beat >= 15) { ($this->tick)(); $beat = microtime(true); }
        }
        return $process;
    }

    /** Whether a file has a sound stream (ffmpeg lists its streams, even when asked for nothing else). */
    private function hasSound(string $file): bool
    {
        $process = new Process([$this->ffmpeg, '-hide_banner', '-i', $file]);
        $process->setTimeout(30)->run();
        return (bool) preg_match('/Stream #\d+:\d+.*: Audio:/', $process->getErrorOutput());
    }

    /** The first loudness pass: the mix alone, measured by loudnorm. Null without sound or when the measure fails. */
    private function measureMix(array $t, array $media, string $dir): ?array
    {
        $file = function (string $take) use ($media): array {
            if (!isset($media[$take])) { throw new RuntimeException("Missing media for $take."); }
            return $media[$take];
        };
        $cuts = self::cuts($t, $file);
        $args = [];
        $filters = [];
        if (!$this->sound($t, $file, $args, $filters, 0, $cuts, null)) { return null; }
        $process = new Process([$this->ffmpeg, '-hide_banner', '-nostats', '-y', ...$args, '-filter_complex', implode(';', $filters),
            '-map', '[aout]', '-t', (string) $cuts[3], '-f', 'null', '-'], $dir);
        $this->run($process, max(120, (int) ceil($cuts[3] * 2)));
        if (!$process->isSuccessful() || !preg_match('/\{[^{}]*"input_i"[^{}]*\}/s', $process->getErrorOutput(), $json)) { return null; }
        $measure = json_decode($json[0], true);
        return is_array($measure) && is_numeric($measure['input_i'] ?? null) && (float) $measure['input_i'] > -70 ? $measure : null;
    }

    /**
     * The ffmpeg arguments, the filter graph and the film's length (public for tests).
     *
     * @return array{0: list<string>, 1: string, 2: float}
     */
    public function plan(array $t, array $media, string $dir, bool $preview = false, ?array $measured = null): array
    {
        ['width' => $w, 'height' => $h, 'fps' => $fps, 'fit' => $fit] = $t['format'];
        $args = [];
        $filters = [];
        $input = 0;
        $file = function (string $take) use ($media): array {
            if (!isset($media[$take])) { throw new RuntimeException("Missing media for $take."); }
            return $media[$take];
        };
        $n = fn (float $v) => rtrim(rtrim(sprintf('%.3f', $v), '0'), '.');

        // Pictures: each clip trimmed at the input, then brought to one size, rate and timebase.
        $cuts = self::cuts($t, $file);
        [$spans, $durations, $joins, $length] = $cuts;
        $at = 0.0;
        $previous = null;
        foreach ($t['clips'] as $i => $clip) {
            // A still (a card, an app screen) is looped for the whole shot; a video is trimmed at the input.
            $source = $file($clip['take']);
            array_push($args, ...(($source['kind'] ?? '') === 'image'
                ? [...self::looped($source), '-framerate', (string) $fps, '-t', $n($spans[$i]), '-i', $source['file']]
                : ['-ss', $n($clip['in']), '-t', $n($spans[$i]), '-i', $source['file']]));
            $picture = $input++;
            $background = $this->background($clip, $file, $args, $input);
            array_push($filters, ...$this->shot($clip, $t, "$picture:v", $background, "c$i", 0.0, $spans[$i]));
            if ($previous === null) { $previous = "c$i"; $at = $durations[$i]; continue; }
            if ($joins[$i] > 0) {
                $filters[] = "[$previous][c$i]xfade=transition={$clip['transition']['type']}:duration={$n($joins[$i])}:offset={$n($at - $joins[$i])}[x$i]";
            } else {
                $filters[] = "[$previous][c$i]concat=n=2:v=1:a=0[x$i]";
            }
            $at += $durations[$i] - $joins[$i];
            $previous = "x$i";
        }
        $video = $previous;

        if ($t['lut'] !== null) { $filters[] = "[$video]lut3d=file={$file($t['lut'])['file']}[lut]"; $video = 'lut'; }
        $look = self::LOOKS[$t['grade']['look'] ?? 'none'] ?? '';
        if ($look !== '') { $filters[] = "[$video]$look,format=yuv420p[look]"; $video = 'look'; }
        $video = $this->effects($t['effects'] ?? [], $t['format'], $video, 'film', $filters);

        $video = $this->decorate($t, $file, $dir, $video, $input, $args, $filters, $length, 'film');
        $filters[] = "[$video]null[vout]";

        if (!$this->sound($t, $file, $args, $filters, $input, $cuts, $measured ?? false)) {
            array_push($args, '-f', 'lavfi', '-t', $n($length), '-i', 'anullsrc=r=48000:cl=stereo');
            $filters[] = "[$input:a]anull[aout]";
        }

        array_push($args, '-filter_complex_script', 'graph.txt', '-map', '[vout]', '-map', '[aout]', '-t', $n($length),
            // A preview (t16) is small and fast: seconds, not quality. The film: « fast » at the same quality
            // (CRF 18), a little heavier than « medium » but quicker on a 2-core server (164 s for 30 s, 04/10).
            '-c:v', 'libx264', '-preset', $preview ? 'ultrafast' : 'fast', '-crf', $preview ? '30' : '18',
            // Grain and noise would otherwise cost 100 Mb/s: capped at a delivery rate.
            '-maxrate', $preview ? '2M' : '16M', '-bufsize', $preview ? '4M' : '32M', '-pix_fmt', 'yuv420p', '-r', (string) $fps,
            '-colorspace', 'bt709', '-color_primaries', 'bt709', '-color_trc', 'bt709',
            '-c:a', 'aac', '-b:a', $preview ? '96k' : '192k', '-ar', '48000', '-movflags', '+faststart', 'montage.mp4');

        return [$args, implode(";\n", $filters), round($length, 3)];
    }

    /**
     * Each shot's seconds in its take and in the film, the transition joining it to the previous shot
     * (0 for a cut: a transition longer than either shot is dropped), and the film's length.
     *
     * @return array{0: array<int, float>, 1: array<int, float>, 2: array<int, float>, 3: float}
     */
    private static function cuts(array $t, callable $file): array
    {
        $spans = $durations = [];
        foreach ($t['clips'] as $i => $clip) {
            // An out point past the end of the take stops at its end (t24): the input is no longer than that,
            // and planning more would shift every transition after it.
            $duration = $file($clip['take'])['duration'] ?? null;
            $end = $clip['out'] ?? $duration;
            if ($end !== null && $duration !== null) { $end = min($end, $duration); }
            if ($end === null || $end <= $clip['in'] + 0.04) { throw new RuntimeException("Clip $i has no usable length."); }
            $spans[$i] = $end - $clip['in'];
            $durations[$i] = Timeline::clipLength($clip, $spans[$i]);
        }
        $joins = Timeline::joins($t['clips'], $durations);
        $length = array_sum($durations) - array_sum($joins);
        return [$spans, $durations, $joins, $length];
    }

    /**
     * The sound (t16, t17): each track trimmed, levelled, faded and placed; the shots' own sound cut and
     * crossfaded like the picture; the music dipping under the voices (sidechain); then the whole mix
     * brought to the support's loudness and limited under −1 dBTP. $measured is the first pass's measure
     * (a linear correction), null to print that measure, false for a one-pass render (preview).
     * Returns false when there is nothing to hear.
     */
    private function sound(array $t, callable $file, array &$args, array &$filters, int $input, array $cuts, array|false|null $measured): bool
    {
        [$spans, $durations, $joins, $length] = $cuts;
        $n = fn (float $v) => rtrim(rtrim(sprintf('%.3f', $v), '0'), '.');
        $format = 'aresample=48000,aformat=sample_fmts=fltp:channel_layouts=stereo';
        $buses = ['voice' => [], 'music' => [], 'sfx' => []];
        foreach ($t['audio'] as $j => $track) {
            $source = $file($track['take']);
            // A track that starts after the film is not heard at all (t24).
            if ($track['start'] >= $length - 0.05) { continue; }
            $end = $track['out'] ?? $source['duration'];
            if ($end !== null && ($source['duration'] ?? null) !== null) { $end = min($end, $source['duration']); }
            // What is heard stops with the film: a music bed longer than the edit fades out before the last
            // frame, instead of being cut there with its fade after the end (t24).
            $span = min($end !== null ? max(0.05, $end - $track['in']) : INF, $length - $track['start']);
            array_push($args, '-ss', $n($track['in']), '-t', $n($span), '-i', $source['file']);
            $chain = "[$input:a]$format,volume={$n($track['volume'])}";
            if ($track['fade_in'] > 0) { $chain .= ",afade=t=in:st=0:d={$n($track['fade_in'])}"; }
            if ($track['fade_out'] > 0) { $chain .= ",afade=t=out:st={$n(max(0, $span - $track['fade_out']))}:d={$n(min($track['fade_out'], $span))}"; }
            $delay = (int) round($track['start'] * 1000);
            $filters[] = $chain . ($delay > 0 ? ",adelay=$delay:all=1" : '') . "[a$j]";
            $buses[$track['role'] ?? $source['role'] ?? 'music'][] = "[a$j]";
            $input++;
        }

        // The shots' own sound (t17), at the shot's speed; a ramped shot stays silent.
        $heard = fn (array $clip) => $clip['volume'] > 0 && ($clip['speed_end'] ?? null) === null && ($file($clip['take'])['audio'] ?? false);
        if (array_filter($t['clips'], $heard) !== []) {
            $previous = null;
            foreach ($t['clips'] as $i => $clip) {
                $d = $n($durations[$i]);
                if ($heard($clip)) {
                    array_push($args, '-ss', $n($clip['in']), '-t', $n($spans[$i]), '-i', $file($clip['take'])['file']);
                    $tempo = [];
                    for ($speed = (float) $clip['speed']; $speed < 0.5; $speed /= 0.5) { $tempo[] = 'atempo=0.5'; }
                    if (abs($speed - 1) > 1e-3) { $tempo[] = 'atempo=' . $n($speed); }
                    $filters[] = "[$input:a]$format," . implode('', array_map(fn ($f) => "$f,", $tempo)) . "volume={$n($clip['volume'])},apad,atrim=0:$d,asetpts=PTS-STARTPTS[sa$i]";
                    $input++;
                } else {
                    $filters[] = "anullsrc=r=48000:cl=stereo,atrim=0:$d,aformat=sample_fmts=fltp[sa$i]";
                }
                // [sa…], not [s…]: the subtitle cues had the same labels (t24).
                if ($previous === null) { $previous = "sa$i"; continue; }
                $filters[] = $joins[$i] > 0 ? "[$previous][sa$i]acrossfade=d={$n($joins[$i])}:c1=tri:c2=tri[sj$i]" : "[$previous][sa$i]concat=n=2:v=0:a=1[sj$i]";
                $previous = "sj$i";
            }
            $buses['sfx'][] = "[$previous]";
        }

        $bus = function (array $labels, string $name) use (&$filters): string {
            if (count($labels) === 1) { return $labels[0]; }
            $filters[] = implode('', $labels) . 'amix=inputs=' . count($labels) . ":normalize=0:duration=longest[$name]";
            return "[$name]";
        };
        $mix = [];
        if ($buses['voice'] !== [] && $buses['music'] !== [] && $t['ducking'] > 0) {
            // The voices key a compressor on the music: it dips while they speak and comes back after.
            $filters[] = $bus($buses['voice'], 'voices') . 'asplit=2[vkey][vmix]';
            $filters[] = $bus($buses['music'], 'beds') . "[vkey]sidechaincompress=threshold=0.015:ratio=8:attack=20:release=450:makeup=1:mix={$n($t['ducking'])}[ducked]";
            $mix = ['[vmix]', '[ducked]'];
        } else {
            $mix = [...$buses['voice'], ...$buses['music']];
        }
        $mix = [...$mix, ...$buses['sfx']];
        if ($mix === []) { return false; }

        $target = "I={$n($t['loudness'])}:TP=-1.5:LRA=11";
        $loudnorm = match (true) {
            is_array($measured) => "loudnorm=$target:measured_I={$measured['input_i']}:measured_TP={$measured['input_tp']}:measured_LRA={$measured['input_lra']}"
                . ":measured_thresh={$measured['input_thresh']}:offset={$measured['target_offset']}:linear=true",
            $measured === null => "loudnorm=$target:print_format=json",
            default => "loudnorm=$target",
        };
        $filters[] = implode('', $mix) . (count($mix) > 1 ? 'amix=inputs=' . count($mix) . ':normalize=0:duration=longest,' : 'anull,')
            . "$loudnorm,aresample=48000,alimiter=limit=0.89:level=0,apad[aout]";
        return true;
    }

    /**
     * Logo, titles and subtitles over $video. « film » is the film as rendered. For an editor's
     * transparent layer (t16 lot 5), « color » draws them opaque on black and « matte » draws
     * their coverage in white with the true opacities (fades, bands): alphamerge joins the two.
     */
    private function decorate(array $t, callable $file, string $dir, string $video, int &$input, array &$args, array &$filters, float $length, string $pass): string
    {
        ['width' => $w, 'height' => $h] = $t['format'];
        $n = fn (float $v) => rtrim(rtrim(sprintf('%.3f', $v), '0'), '.');
        $p = $pass === 'film' ? '' : $pass[0];
        $color = fn (string $hex) => $pass === 'matte' ? '0xFFFFFF' : '0x' . substr($hex, 1);
        $opacity = fn (string $value) => $pass === 'color' ? '1' : $value;

        foreach ($t['overlays'] as $j => $overlay) {
            array_push($args, ...[...self::looped($file($overlay['take'])), '-t', $n($length), '-i', $file($overlay['take'])['file']]);
            $margin = (int) round($w * 0.04);
            [$x, $y] = match ($overlay['position']) {
                'top-left' => [$margin, $margin], 'top-right' => ["W-w-$margin", $margin], 'bottom-left' => [$margin, "H-h-$margin"],
                'center' => ['(W-w)/2', '(H-h)/2'], default => ["W-w-$margin", "H-h-$margin"],
            };
            $filters[] = "[$input:v]scale=" . (int) round($w * $overlay['width']) . ':-1,format=rgba' . ($pass === 'matte' ? ',alphaextract' : '') . "[o$p$j]";
            $filters[] = "[$video][o$p$j]overlay=$x:$y:enable='between(t,{$n($overlay['start'])},{$n($overlay['end'])})'[ov$p$j]";
            $video = "ov$p$j";
            $input++;
        }

        foreach ($t['titles'] as $k => $title) {
            $font = $title['font'] !== null ? $file($title['font'])['file'] : $this->defaultFont($dir);
            [$s, $e, $f] = [$n($title['start']), $n($title['end']), $n(max(0.01, $title['fade']))];
            $box = $title['box'] ? ':box=1:boxcolor=' . $color($title['box_color']) . '@' . $opacity('0.55') . ':boxborderw=' . (int) round($title['size'] * 0.4) : '';
            $fade = $pass === 'color' ? '' : ":alpha='if(lt(t,$s+$f),(t-$s)/$f,if(gt(t,$e-$f),($e-t)/$f,1))'";
            $video = $this->lines($filters, $video, $dir, "title$p$k", self::wrap($title['text'], (int) $title['size'], $w), $font, (int) $title['size'],
                $color($title['color']), $title['position'], 0.08, $box, "enable='between(t,$s,$e)'$fade");
        }
        // Subtitles: karaoke through an ASS file (libass), plain phrases as one drawtext per cue.
        $style = $t['subtitles']['style'] ?? null;
        $cues = $t['subtitles']['cues'] ?? [];
        if ($cues !== [] && ($style['highlight'] ?? null) !== null) {
            $font = $style['font'] !== null ? $file($style['font'])['file'] : $this->defaultFont($dir);
            $ass = "subtitles$p.ass";
            file_put_contents($dir . DIRECTORY_SEPARATOR . $ass, self::ass($cues, $style, $w, $h, self::family($dir . DIRECTORY_SEPARATOR . $font), $pass));
            $filters[] = "[$video]ass=$ass:fontsdir=.[ass$p]";
            $video = "ass$p";
            $cues = [];
        }
        foreach ($cues as $k => $cue) {
            $font = $style['font'] !== null ? $file($style['font'])['file'] : $this->defaultFont($dir);
            $box = $style['box'] ? ':box=1:boxcolor=' . $color($style['box_color']) . '@' . $opacity('0.6') . ':boxborderw=' . (int) round($style['size'] * 0.35) : '';
            $video = $this->lines($filters, $video, $dir, "sub$p$k", self::wrap($style['uppercase'] ? mb_strtoupper($cue['text']) : $cue['text'], (int) $style['size'], $w),
                $font, (int) $style['size'], $color($style['color']), $style['position'], 0.1, $box, "enable='between(t,{$n($cue['start'])},{$n($cue['end'])})'");
        }
        return $video;
    }

    /**
     * Text drawn one line per drawtext (t24): ffmpeg 7 and 8 draw a line break as a missing-glyph box,
     * so a wrapped title is laid out here, line under line, centred, from its place in the frame
     * (top at 8 %, centred, lower third at 72 %, or above the bottom margin). expansion=none: a « % »
     * or a backslash is drawn as typed, not read as a code.
     */
    private function lines(array &$filters, string $video, string $dir, string $name, string $text, string $font, int $size, string $color, string $position, float $margin, string $box, string $when): string
    {
        $lines = explode("\n", $text);
        $count = count($lines);
        $lead = (int) round($size * 1.25);
        $top = match ($position) {
            'top' => 'h*0.08', 'center' => "(h-$count*$lead)/2", 'lower-third' => 'h*0.72', default => "h-h*$margin-$count*$lead",
        };
        foreach ($lines as $j => $line) {
            file_put_contents($dir . DIRECTORY_SEPARATOR . "$name-$j.txt", $line);
            $filters[] = "[$video]drawtext=fontfile=$font:textfile=$name-$j.txt:expansion=none:fontsize=$size:fontcolor=$color"
                . ":x=(w-text_w)/2:y=$top+$j*$lead+($lead-$size)/2$box:{$when}[{$name}_$j]";
            $video = "{$name}_$j";
        }
        return $video;
    }

    /**
     * How a still is held for the length of a shot or of the film (t24): a picture is looped, an
     * animated GIF or a video is played again and again (the gif demuxer has no -loop).
     *
     * @return list<string>
     */
    private static function looped(array $media): array
    {
        $extension = strtolower(pathinfo((string) ($media['file'] ?? ''), PATHINFO_EXTENSION));
        return ($media['kind'] ?? 'image') === 'image' && $extension !== 'gif' ? ['-loop', '1'] : ['-stream_loop', '-1'];
    }

    /**
     * A line of text broken to fit the frame (t24): drawtext does not wrap, so a long subtitle ran off
     * both sides of a vertical film. Words go to the next line past 90 % of the width, counting an
     * average glyph at 0.55 of the font size; a single longer word stays whole.
     */
    public static function wrap(string $text, int $size, int $width): string
    {
        $max = max(8, (int) floor($width * 0.9 / max(1, $size * 0.55)));
        $lines = [];
        foreach (preg_split('/\R/u', $text) ?: [$text] as $paragraph) {
            $line = '';
            foreach (preg_split('/\s+/u', trim($paragraph)) ?: [] as $word) {
                if ($word === '') { continue; }
                if ($line !== '' && mb_strlen($line . ' ' . $word) > $max) { $lines[] = $line; $line = $word; }
                else { $line = $line === '' ? $word : "$line $word"; }
            }
            $lines[] = $line;
        }
        return implode("\n", $lines);
    }

    /** Whether the edit draws anything over the picture (logo, titles, subtitles). */
    public static function decorated(array $t): bool
    {
        return $t['overlays'] !== [] || $t['titles'] !== [] || ($t['subtitles']['cues'] ?? []) !== [];
    }

    /**
     * Logo, titles and subtitles alone, on a transparent layer (t16 lot 5): QuickTime Animation with
     * alpha, which Kdenlive and Resolve lay over the picture. Two passes joined by alphamerge, because
     * libass and overlay draw colours without writing the alpha channel.
     */
    public function graphics(array $t, array $media, string $dir, float $length, string $out, int $timeout = 300): void
    {
        ['width' => $w, 'height' => $h, 'fps' => $fps] = $t['format'];
        $file = function (string $take) use ($media): array {
            if (!isset($media[$take])) { throw new RuntimeException("Missing media for $take."); }
            return $media[$take];
        };
        $base = "color=c=black:s={$w}x{$h}:r=$fps";
        $args = ['-f', 'lavfi', '-t', (string) $length, '-i', $base, '-f', 'lavfi', '-t', (string) $length, '-i', $base];
        $filters = [];
        $input = 2;
        $color = $this->decorate($t, $file, $dir, '0:v', $input, $args, $filters, $length, 'color');
        $matte = $this->decorate($t, $file, $dir, '1:v', $input, $args, $filters, $length, 'matte');
        $filters[] = "[$matte]format=gray[mask]";
        $filters[] = "[$color]format=rgba[paint]";
        $filters[] = '[paint][mask]alphamerge,format=argb[layer]';
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'graphics.txt', implode(";\n", $filters));
        $process = new Process([$this->ffmpeg, '-v', 'error', '-y', ...$args, '-filter_complex_script', 'graphics.txt', '-map', '[layer]',
            '-t', (string) $length, '-c:v', 'qtrle', '-r', (string) $fps, basename($out)], $dir);
        $process->setTimeout($timeout)->run();
        if (!$process->isSuccessful()) { throw new RuntimeException('The graphics layer could not be rendered: ' . mb_substr(trim($process->getErrorOutput()), 0, 300)); }
    }

    /**
     * A take ready for an editor (t16 lot 5): whole, so the editor keeps its handles, but already
     * framed, at the shot's speed (or ramp), keyed, moving, graded and with its effects, like the film.
     *
     * @param array<string, array{file: string, duration: ?float}> $media
     */
    public function bake(array $clip, array $t, string $dir, array $media, string $out, ?string $lut = null, int $timeout = 300): void
    {
        $file = function (string $take) use ($media): array {
            if (!isset($media[$take])) { throw new RuntimeException("Missing media for $take."); }
            return $media[$take];
        };
        $source = $file($clip['take']);
        $end = $clip['out'] ?? $source['duration'] ?? $clip['in'] + 1;
        $args = ($source['kind'] ?? '') === 'image' ? ['-loop', '1', '-framerate', (string) $t['format']['fps'], '-t', (string) $end, '-i', $source['file']] : ['-i', $source['file']];
        $input = 1;
        $filters = $this->shot($clip, $t, '0:v', $this->background($clip, $file, $args, $input), 'shot', $clip['in'], $end - $clip['in']);
        $film = implode(',', array_filter([$lut !== null ? "lut3d=file=$lut" : '', self::LOOKS[$t['grade']['look'] ?? 'none'] ?? '', 'format=yuv420p']));
        $filters[] = "[shot]{$film}[graded]";
        $video = $this->effects($t['effects'] ?? [], $t['format'], 'graded', 'film', $filters);
        $process = new Process([$this->ffmpeg, '-v', 'error', '-y', ...$args, '-filter_complex', implode(';', $filters), '-map', "[$video]", '-an',
            '-c:v', 'libx264', '-preset', 'medium', '-crf', '16', '-maxrate', '40M', '-bufsize', '80M', '-colorspace', 'bt709', '-color_primaries', 'bt709', '-color_trc', 'bt709', $out], $dir);
        $process->setTimeout($timeout)->run();
        if (!$process->isSuccessful()) { throw new RuntimeException('A take could not be prepared: ' . mb_substr(trim($process->getErrorOutput()), 0, 300)); }
    }

    /** A transition as its own short shot, exactly as in the film: the end of $a and the start of $b, in the prepared takes. */
    public function transition(string $dir, string $a, float $aFrom, string $b, float $bFrom, array $transition, int $fps, string $out, int $timeout = 120): void
    {
        $d = (string) $transition['duration'];
        $process = new Process([$this->ffmpeg, '-v', 'error', '-y', '-ss', (string) $aFrom, '-t', $d, '-i', $a, '-ss', (string) $bFrom, '-t', $d, '-i', $b,
            '-filter_complex', "[0:v]settb=AVTB,fps={$fps}[a];[1:v]settb=AVTB,fps={$fps}[b];[a][b]xfade=transition={$transition['type']}:duration=$d:offset=0,format=yuv420p[v]",
            '-map', '[v]', '-t', $d, '-an', '-c:v', 'libx264', '-preset', 'medium', '-crf', '16', '-maxrate', '40M', '-bufsize', '80M', $out], $dir);
        $process->setTimeout($timeout)->run();
        if (!$process->isSuccessful()) { throw new RuntimeException('A transition could not be prepared: ' . mb_substr(trim($process->getErrorOutput()), 0, 300)); }
    }

    /**
     * The film's grade and look as a .cube LUT (t16 lot 5), to grade the originals again in an editor:
     * a Hald identity image run through the same filters (grade, imported LUT, look), read back as a
     * 25³ table. Grain is left out.
     */
    public function cube(array $grade, string $dir, string $out, ?string $lut = null): void
    {
        $look = str_replace(',noise=alls=5:allf=t', '', self::LOOKS[$grade['look'] ?? 'none'] ?? '');
        $chain = implode(',', array_filter([self::grade([], $grade), $lut !== null ? "lut3d=file=$lut" : '', $look]));
        $hald = $dir . DIRECTORY_SEPARATOR . 'hald.png';
        $process = new Process([$this->ffmpeg, '-v', 'error', '-y', '-f', 'lavfi', '-i', 'haldclutsrc=level=5', '-vf', ($chain !== '' ? $chain . ',' : '') . 'format=rgb24', '-frames:v', '1', 'hald.png'], $dir);
        $process->setTimeout(60)->run();
        $image = $process->isSuccessful() ? @imagecreatefrompng($hald) : false;
        if (!$image) { throw new RuntimeException('The LUT could not be made.'); }
        $size = 25;
        $lines = ['TITLE "Avatawork ' . ($grade['look'] ?? 'none') . '"', "LUT_3D_SIZE $size"];
        $width = imagesx($image);
        for ($i = 0; $i < $size ** 3; $i++) {
            $rgb = imagecolorat($image, $i % $width, intdiv($i, $width));
            $lines[] = sprintf('%.6f %.6f %.6f', (($rgb >> 16) & 0xFF) / 255, (($rgb >> 8) & 0xFF) / 255, ($rgb & 0xFF) / 255);
        }
        file_put_contents($out, implode("\n", $lines) . "\n");
        $this->files()->removeFile($hald, FileRemovalPurpose::TEMPORARY);
    }

    /**
     * One shot's picture, from its input to a finished stream of the film's size and rate (t16 lots 3–4):
     * speed or ramp, framing, green screen over its background, slow zoom or pan, grade, effects.
     * $offset is how much of the take comes before the shot in the input (0 when the input is trimmed
     * to the shot, `in` for a whole take); $span the shot's seconds in the take.
     *
     * @return list<string>
     */
    private function shot(array $clip, array $t, string $in, ?string $background, string $out, float $offset, float $span): array
    {
        ['width' => $w, 'height' => $h, 'fps' => $fps] = $t['format'];
        // A shot may fill the frame its own way (t09 idea): an app screen stays whole in another format.
        $fit = $clip['fit'] ?? $t['format']['fit'];
        $n = fn (float $v) => rtrim(rtrim(sprintf('%.6f', $v), '0'), '.');
        $fitting = $fit === 'cover' ? "scale=$w:$h:force_original_aspect_ratio=increase,crop=$w:$h"
            : "scale=$w:$h:force_original_aspect_ratio=decrease,pad=$w:$h:(ow-iw)/2:(oh-ih)/2:black";
        // A cropped shot keeps its subject (t18): the crop window slides toward the focus.
        $focus = is_array($clip['focus'] ?? null) ? $clip['focus'] : ['x' => 0.0, 'y' => 0.0];
        $framing = $fit === 'cover' && ($focus['x'] != 0 || $focus['y'] != 0)
            ? "scale=$w:$h:force_original_aspect_ratio=increase,crop=$w:$h:(iw-ow)*{$n((1 + $focus['x']) / 2)}:(ih-oh)*{$n((1 + $focus['y']) / 2)}"
            : $fitting;
        [$a, $b] = [(float) $clip['speed'], (float) ($clip['speed_end'] ?? $clip['speed'])];
        $length = Timeline::clipLength($clip, $span);
        if (abs($b - $a) < 1e-6) {
            $pts = 'setpts=(PTS-STARTPTS)/' . $n($a);
        } else {
            // Film time of take time u: before the shot at the first speed, along the ramp, then at the last speed.
            $v = '((PTS-STARTPTS)*TB-' . $n($offset) . ')';
            $k = $n($span / ($b - $a));
            $pts = "setpts='({$n($offset / $a)}+if(lt($v,0),$v/{$n($a)},if(lt($v,{$n($span)}),$k*log(({$n($a)}+({$n($b - $a)})*$v/{$n($span)})/{$n($a)}),"
                . "{$n($length)}+($v-{$n($span)})/{$n($b)})))/TB'";
        }
        $lines = [];
        $video = "{$out}p";
        if ($fit === 'blur') {
            // The whole shot over a blurred, darker copy of itself filling the frame: the usual way to put a
            // vertical shot in a horizontal film (or the reverse) without losing a side of it.
            $k = max($w, $h) / 1920;
            $lines[] = "[$in]$pts,fps=$fps,split[{$out}s1][{$out}s2]";
            $lines[] = "[{$out}s1]scale=$w:$h:force_original_aspect_ratio=increase,crop=$w:$h,gblur=sigma={$n(30 * $k)},eq=brightness=-0.08:saturation=0.85[{$out}bg]";
            $lines[] = "[{$out}s2]scale=$w:$h:force_original_aspect_ratio=decrease[{$out}fg]";
            $lines[] = "[{$out}bg][{$out}fg]overlay=(W-w)/2:(H-h)/2,format=yuv420p,setsar=1[$video]";
        } else {
            $lines[] = "[$in]$pts,$framing,fps=$fps,format=yuv420p,setsar=1[$video]";
        }

        if (($clip['key'] ?? null) !== null) {
            $key = $clip['key'];
            $color = '0x' . substr($key['color'], 1);
            // Despill works on the dominant screen colour, green or blue.
            $spill = hexdec(substr($key['color'], 5, 2)) > hexdec(substr($key['color'], 3, 2)) ? 'blue' : 'green';
            $lines[] = "[$video]chromakey=color=$color:similarity={$n($key['similarity'])}:blend={$n($key['blend'])},"
                . "despill=type=$spill:mix={$n($key['spill'])}:expand={$n($key['spill'] * 0.5)},format=yuva420p[{$out}k]";
            $lines[] = $background !== null
                ? "[$background]$fitting,fps=$fps,format=yuv420p,setsar=1,setpts=PTS-STARTPTS[{$out}b]"
                : "color=c=black:s={$w}x{$h}:r={$fps}[{$out}b]";
            $lines[] = "[{$out}b][{$out}k]overlay=shortest=1:format=auto,format=yuv420p[{$out}o]";
            $video = "{$out}o";
        }

        if (isset($clip['_match'])) {
            // Matched to the reference (t18): each channel's spread and level, as computed by prepare().
            $curve = fn (array $c) => "'clip(val*{$n($c[0])}+{$n($c[1])},0,255)'";
            [$r, $g, $bl] = $clip['_match'];
            $lines[] = "[$video]lutrgb=r={$curve($r)}:g={$curve($g)}:b={$curve($bl)},format=yuv420p[{$out}c]";
            $video = "{$out}c";
        }

        if (($clip['motion'] ?? null) !== null) {
            ['from' => $f, 'to' => $to] = $clip['motion'];
            // Eased progress through the shot, 0 before it and 1 after it (a whole take keeps its first and last framing).
            $e = "st(0,clip((t-{$n($offset / $a)})/{$n(max(0.04, $length))},0,1));ld(0)*ld(0)*(3-2*ld(0))";
            $z = "({$n($f['zoom'])}+({$n($to['zoom'] - $f['zoom'])})*($e))";
            $x = "({$n($f['x'])}+({$n($to['x'] - $f['x'])})*($e))";
            $y = "({$n($f['y'])}+({$n($to['y'] - $f['y'])})*($e))";
            // ponytail: the zoom steps by whole pixels (a slight shimmer on very slow zooms); oversample first if it shows.
            $lines[] = "[$video]scale=w='2*trunc($w*$z/2)':h='2*trunc($h*$z/2)':eval=frame,"
                . "crop=$w:$h:x='$w*($z-1)*(1+$x)/2':y='$h*($z-1)*(1+$y)/2',setsar=1[{$out}m]";
            $video = "{$out}m";
        }

        $grade = self::grade($clip['grade'] ?? [], $t['grade'] ?? []);
        if ($grade !== '') { $lines[] = "[$video]{$grade}[{$out}g]"; $video = "{$out}g"; }
        $video = $this->effects($clip['effects'] ?? [], $t['format'], $video, $out, $lines);
        $lines[] = "[$video]format=yuv420p,setsar=1,settb=AVTB[$out]";
        return $lines;
    }

    /**
     * What the finish needs from the pictures themselves (t18), resolved before planning: each shot's
     * colour matched to the reference (a style frame, a shot, or the film's average) and the subject of
     * shots cropped with focus « auto ». A few small frames per shot are read; nothing else changes.
     */
    public function prepare(array $t, array $media, string $dir): array
    {
        $match = ($t['match'] ?? null) !== null && $t['match']['amount'] > 0 ? $t['match'] : null;
        $auto = array_filter($t['clips'], fn ($clip) => ($clip['focus'] ?? null) === 'auto');
        if ($match === null && $auto === []) { return $t; }
        $look = function (string $take, float $from, ?float $to) use ($media, $dir): ?array {
            $item = $media[$take] ?? null;
            return $item ? $this->frames($dir . DIRECTORY_SEPARATOR . $item['file'], $from, $to ?? $item['duration'], ($item['kind'] ?? 'video') === 'image') : null;
        };
        $stats = [];
        foreach ($t['clips'] as $i => $clip) {
            $isAuto = ($clip['focus'] ?? null) === 'auto';
            if ($isAuto) { $t['clips'][$i]['focus'] = null; }
            if ($match === null && !$isAuto) { continue; }
            $frames = $look($clip['take'], $clip['in'], $clip['out']);
            if ($frames === null) { continue; }
            $stats[$i] = self::measure(...$frames);
            // A shot follows its subject when it is cropped: by its own fit first, the film's otherwise (t24).
            if ($isAuto && ($clip['fit'] ?? $t['format']['fit']) === 'cover') { $t['clips'][$i]['focus'] = self::aim($stats[$i], $t['format']['width'] / $t['format']['height']); }
        }
        if ($match === null || $stats === []) { return $t; }
        $target = null;
        if ($match['reference'] !== null && ($frames = $look($match['reference'], 0.0, null)) !== null) { $target = self::measure(...$frames); }
        $target ??= ['mean' => array_map(fn ($c) => array_sum(array_column(array_column($stats, 'mean'), $c)) / count($stats), [0, 1, 2]),
            'std' => array_map(fn ($c) => array_sum(array_column(array_column($stats, 'std'), $c)) / count($stats), [0, 1, 2])];
        foreach ($stats as $i => $s) { $t['clips'][$i]['_match'] = self::transfer($s, $target, $match['amount']); }
        return $t;
    }

    /**
     * Per channel, the line that gives a shot the reference's level and spread (a colour transfer on
     * means and deviations), $amount of the way; the spread is kept within ×0.7 to ×1.4.
     *
     * @return array{0: array{0: float, 1: float}, 1: array{0: float, 1: float}, 2: array{0: float, 1: float}}
     */
    public static function transfer(array $shot, array $target, float $amount): array
    {
        $out = [];
        foreach ([0, 1, 2] as $c) {
            $k = max(0.7, min(1.4, $target['std'][$c] / max(1.0, $shot['std'][$c])));
            $out[] = [round(1 + $amount * ($k - 1), 4), round($amount * ($target['mean'][$c] - $shot['mean'][$c] * $k), 3)];
        }
        return $out;
    }

    /**
     * Colour level and spread of some frames (rgb24, $width wide), and where their detail sits: the
     * centre of the edges' energy, from 0 to 1 across and down, with the frames' aspect ratio.
     *
     * @param list<string> $frames
     * @return array{mean: array{float, float, float}, std: array{float, float, float}, center: array{float, float}, aspect: float}
     */
    public static function measure(array $frames, int $width, int $height): array
    {
        $sum = [0.0, 0.0, 0.0]; $squares = [0.0, 0.0, 0.0]; $count = 0;
        $energy = array_fill(0, $width * $height, 0.0);
        foreach ($frames as $frame) {
            $px = array_values(unpack('C*', $frame));
            $luma = [];
            for ($p = 0, $size = $width * $height; $p < $size; $p++) {
                [$r, $g, $b] = [$px[$p * 3], $px[$p * 3 + 1], $px[$p * 3 + 2]];
                $sum[0] += $r; $sum[1] += $g; $sum[2] += $b;
                $squares[0] += $r * $r; $squares[1] += $g * $g; $squares[2] += $b * $b;
                $luma[$p] = 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
            }
            $count += $width * $height;
            for ($y = 1; $y < $height - 1; $y++) {
                for ($x = 1; $x < $width - 1; $x++) {
                    $p = $y * $width + $x;
                    $e = abs($luma[$p + 1] - $luma[$p - 1]) + abs($luma[$p + $width] - $luma[$p - $width]);
                    $energy[$p] += $e * $e;
                }
            }
        }
        $mean = array_map(fn ($c) => $sum[$c] / max(1, $count), [0, 1, 2]);
        $std = array_map(fn ($c) => sqrt(max(0.0, $squares[$c] / max(1, $count) - $mean[$c] ** 2)), [0, 1, 2]);
        $total = array_sum($energy);
        [$cx, $cy] = [0.5, 0.5];
        if ($total > 0) {
            $cx = $cy = 0.0;
            foreach ($energy as $p => $e) { $cx += ($p % $width + 0.5) / $width * $e; $cy += (intdiv($p, $width) + 0.5) / $height * $e; }
            [$cx, $cy] = [$cx / $total, $cy / $total];
        }
        return ['mean' => $mean, 'std' => $std, 'center' => [$cx, $cy], 'aspect' => $width / max(1, $height)];
    }

    /** The focus that centres the crop window on the detail, for a frame of aspect $target (t18). */
    public static function aim(array $stats, float $target): ?array
    {
        [$cx, $cy] = $stats['center'];
        $slide = function (float $center, float $window): float {
            if ($window >= 0.999) { return 0.0; }
            $start = max(0.0, min(1 - $window, $center - $window / 2));
            return round($start / (1 - $window) * 2 - 1, 3);
        };
        $focus = $stats['aspect'] > $target
            ? ['x' => $slide($cx, $target / $stats['aspect']), 'y' => 0.0]
            : ['x' => 0.0, 'y' => $slide($cy, $stats['aspect'] / $target)];
        return $focus['x'] == 0 && $focus['y'] == 0 ? null : $focus;
    }

    /** Five small frames of a take (one for an image), as rgb24 with their size. @return null|array{0: list<string>, 1: int, 2: int} */
    private function frames(string $file, float $from, ?float $to, bool $image): ?array
    {
        $args = [$this->ffmpeg, '-hide_banner', '-v', 'info'];
        if ($image) {
            array_push($args, '-i', $file, '-vf', 'scale=96:-2', '-frames:v', '1');
        } else {
            $span = max(0.2, ($to ?? $from + 3) - $from);
            array_push($args, '-ss', (string) $from, '-t', (string) $span, '-i', $file, '-vf', sprintf('fps=%.5f,scale=96:-2', 5 / $span), '-frames:v', '5');
        }
        $process = new Process([...$args, '-f', 'rawvideo', '-pix_fmt', 'rgb24', '-']);
        $process->setTimeout(60)->run();
        if (!$process->isSuccessful() || !preg_match('/Video: rawvideo[^\n]*?, (\d+)x(\d+)/', $process->getErrorOutput(), $size)) { return null; }
        [$w, $h] = [(int) $size[1], (int) $size[2]];
        $frames = str_split($process->getOutput(), $w * $h * 3);
        $frames = array_values(array_filter($frames, fn ($f) => strlen($f) === $w * $h * 3));
        return $frames === [] ? null : [$frames, $w, $h];
    }

    /** A keyed shot's new background as an input of its own (looped: an image or a shorter video lasts the shot). */
    private function background(array $clip, callable $file, array &$args, int &$input): ?string
    {
        $take = $clip['key']['background'] ?? null;
        if ($take === null) { return null; }
        $media = $file($take);
        array_push($args, ...[...self::looped($media), '-i', $media['file']]);
        return ($input++) . ':v';
    }

    /**
     * Effects (t16 lot 4), each an amount from 0 to 1, sized to the frame so a preview looks like the film.
     * Appends to $lines and returns the last label.
     */
    private function effects(array $effects, array $format, string $video, string $prefix, array &$lines): string
    {
        $k = max($format['width'], $format['height']) / 1920;
        foreach ($effects as $i => $effect) {
            $a = (float) $effect['amount'];
            // At 0 an effect is off (t24): blur, vignette and fringes kept a trace of themselves.
            if ($a <= 0) { continue; }
            $label = "{$prefix}e$i";
            if ($effect['type'] === 'glow') {
                // A soft copy of the picture laid over it in « screen »: highlights bloom, blacks stay black.
                $lines[] = "[$video]format=gbrp,split[{$label}a][{$label}b]";
                $lines[] = sprintf('[%sb]gblur=sigma=%.2f[%sc]', $label, 12 + 24 * $k, $label);
                $lines[] = sprintf('[%1$sa][%1$sc]blend=all_mode=screen:all_opacity=%2$.3f,format=yuv420p[%1$s]', $label, $a * 0.8);
                $video = $label;
                continue;
            }
            $filter = match ($effect['type']) {
                'blur' => sprintf('gblur=sigma=%.2f', 0.5 + $a * 20 * $k),
                'sharpen' => sprintf('unsharp=5:5:%.2f', $a * 2.5),
                'grain' => sprintf('noise=alls=%d:allf=t', (int) round($a * 40)),
                'vignette' => sprintf('vignette=angle=%.3f', 0.15 + $a * 0.85),
                'chromatic' => sprintf('rgbashift=rh=-%1$d:bh=%1$d', max(1, (int) round($a * 14 * $k))),
                'stutter' => sprintf('fps=%d,fps=%d', max(4, (int) round($format['fps'] * (1 - 0.8 * $a))), $format['fps']),
                default => null,
            };
            if ($filter === null) { continue; }
            $lines[] = "[$video]$filter,format=yuv420p[$label]";
            $video = $label;
        }
        return $video;
    }

    /**
     * The timeline at preview size (t16): long side 640 px, titles and subtitles scaled to match,
     * so the preview is framed like the film.
     */
    public static function small(array $t, int $side = 640): array
    {
        $f = $side / max($t['format']['width'], $t['format']['height']);
        if ($f >= 1) { return $t; }
        $t['format']['width'] = max(16, (int) round($t['format']['width'] * $f) & ~1);
        $t['format']['height'] = max(16, (int) round($t['format']['height'] * $f) & ~1);
        foreach ($t['titles'] as &$title) { $title['size'] = max(6, (int) round($title['size'] * $f)); }
        unset($title);
        if (isset($t['subtitles']['style']['size'])) { $t['subtitles']['style']['size'] = max(6, (int) round($t['subtitles']['style']['size'] * $f)); }
        return $t;
    }

    /** The looks, as ffmpeg filters (t16 lot 3). */
    private const LOOKS = [
        'none' => '',
        'warm' => 'colortemperature=temperature=5200,eq=saturation=1.06',
        'cool' => 'colortemperature=temperature=8200,eq=saturation=0.96',
        'film' => "eq=contrast=1.06:saturation=0.9,curves=m='0/0.05 0.5/0.5 1/0.95',noise=alls=5:allf=t",
        'bw' => 'hue=s=0,eq=contrast=1.12',
        'vivid' => 'eq=contrast=1.08:saturation=1.3',
        'soft' => "eq=contrast=0.92:saturation=0.9,curves=m='0/0.04 1/0.98'",
    ];

    /**
     * A shot's adjustments added to the film's (each −1 to 1): exposure, contrast and saturation
     * through eq, temperature from 9000 K (cool) to 4000 K (warm). Empty when nothing moves.
     */
    public static function grade(array $clip, array $film): string
    {
        $sum = fn (string $key) => max(-1.0, min(1.0, (float) ($clip[$key] ?? 0) + (float) ($film[$key] ?? 0)));
        [$e, $c, $s, $t] = [$sum('exposure'), $sum('contrast'), $sum('saturation'), $sum('temperature')];
        $parts = [];
        if ($e != 0 || $c != 0 || $s != 0) {
            $parts[] = sprintf('eq=brightness=%.3f:contrast=%.3f:saturation=%.3f', $e * 0.2, 1 + $c * 0.5, max(0, 1 + $s));
        }
        if ($t != 0) { $parts[] = sprintf('colortemperature=temperature=%d', (int) round(6500 - $t * 2500)); }
        return implode(',', $parts);
    }

    /**
     * Karaoke subtitles as ASS (t16, 29/09): the phrase shows in its colour and each word turns to the
     * highlight colour when it is said (\k), in the brand's typeface, with or without a band.
     * The « color » and « matte » passes of an editor's layer draw the band opaque, or everything white.
     */
    public static function ass(array $cues, array $style, int $width, int $height, string $family, string $pass = 'film'): string
    {
        $colour = fn (string $hex, int $alpha = 0) => sprintf('&H%02X%s', $pass === 'color' ? 0 : $alpha,
            $pass === 'matte' ? 'FFFFFF' : substr($hex, 5, 2) . substr($hex, 3, 2) . substr($hex, 1, 2));
        $time = fn (float $s) => sprintf('%d:%02d:%05.2f', intdiv((int) $s, 3600), intdiv((int) $s % 3600, 60), fmod($s, 60));
        $clean = fn (string $s) => str_replace(['{', '}', '\\'], ['(', ')', '/'], $style['uppercase'] ? mb_strtoupper($s) : $s);
        [$alignment, $margin] = match ($style['position']) { 'top' => [8, (int) round($height * 0.08)], 'center' => [5, 0],
            'lower-third' => [2, (int) round($height * 0.25)], default => [2, (int) round($height * 0.1)] };
        $box = $colour($style['box_color'], 0x66);
        $lines = ['[Script Info]', 'ScriptType: v4.00+', "PlayResX: $width", "PlayResY: $height", 'WrapStyle: 0', '',
            '[V4+ Styles]', 'Format: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, BackColour, Bold, Italic, Underline, StrikeOut, ScaleX, ScaleY, Spacing, Angle, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, Encoding',
            sprintf('Style: Default,%s,%d,%s,%s,%s,%s,-1,0,0,0,100,100,0,0,%d,%d,0,%d,60,60,%d,1', str_replace(',', ' ', $family), $style['size'],
                $colour($style['highlight']), $colour($style['color']), $style['box'] ? $box : $colour('#000000'), $box,
                $style['box'] ? 4 : 1, $style['box'] ? (int) round($style['size'] * 0.25) : 2, $alignment, $margin),
            '', '[Events]', 'Format: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text'];
        foreach ($cues as $cue) {
            $text = $clean($cue['text']);
            // A line the person corrected keeps its words' times when it keeps their number (« Nkoa » → « NKOA, »).
            $tokens = preg_split('/\s+/u', trim($cue['text']), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            if (!empty($cue['words']) && count($tokens) === count($cue['words'])) {
                foreach ($tokens as $n => $token) { $cue['words'][$n]['text'] = $token; }
            } else {
                $cue['words'] = [];
            }
            if (!empty($cue['words'])) {
                $parts = [];
                $lead = (int) round(max(0, $cue['words'][0]['start'] - $cue['start']) * 100);
                if ($lead > 0) { $parts[] = '{\k' . $lead . '}'; }
                foreach ($cue['words'] as $i => $word) {
                    $until = $cue['words'][$i + 1]['start'] ?? $cue['end'];
                    $parts[] = '{\k' . max(1, (int) round(($until - $word['start']) * 100)) . '}' . $clean($word['text']) . ' ';
                }
                $text = rtrim(implode('', $parts));
            }
            $lines[] = sprintf('Dialogue: 0,%s,%s,Default,,0,0,0,,%s', $time($cue['start']), $time($cue['end']), $text);
        }
        return implode("\n", $lines) . "\n";
    }

    /** The family name inside a TrueType or OpenType file (the « name » table), which ASS asks for. */
    public static function family(string $path): string
    {
        $data = @file_get_contents($path) ?: '';
        if (strlen($data) < 12) { return 'Arial'; }
        $tables = unpack('n', $data, 4)[1];
        for ($i = 0; $i < $tables; $i++) {
            $entry = 12 + $i * 16;
            if (substr($data, $entry, 4) !== 'name') { continue; }
            $offset = unpack('N', $data, $entry + 8)[1];
            [, $count, $strings] = array_values(unpack('n3', $data, $offset));
            $found = null;
            for ($r = 0; $r < $count; $r++) {
                [$platform, , , $nameId, $length, $at] = array_values(unpack('n6', $data, $offset + 6 + $r * 12));
                if ($nameId !== 1) { continue; }
                $raw = substr($data, $offset + $strings + $at, $length);
                $name = $platform === 3 || $platform === 0 ? (string) mb_convert_encoding($raw, 'UTF-8', 'UTF-16BE') : $raw;
                if ($platform === 3) { return $name; }
                $found ??= $name;
            }
            return $found ?? 'Arial';
        }
        return 'Arial';
    }

    /** A system typeface copied next to the titles, for titles without the brand's font. */
    private function defaultFont(string $dir): string
    {
        $target = $dir . DIRECTORY_SEPARATOR . 'default-font.ttf';
        if (is_file($target)) { return 'default-font.ttf'; }
        foreach (['C:/Windows/Fonts/arial.ttf', '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf', '/usr/share/fonts/dejavu/DejaVuSans.ttf',
            '/usr/share/fonts/truetype/liberation/LiberationSans-Regular.ttf', '/System/Library/Fonts/Supplemental/Arial.ttf'] as $candidate) {
            if (is_file($candidate) && @copy($candidate, $target)) { return 'default-font.ttf'; }
        }
        throw new RuntimeException('No typeface for the titles: give the brand font (titles[].font) or install DejaVu on the server.');
    }
}
