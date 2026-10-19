<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Editing;

use RuntimeException;
use ZipArchive;

/**
 * The edit handed to an editor (t16 lot 5, 29/09): an archive that opens in Kdenlive (MLT)
 * and in Resolve, Premiere or Final Cut (OpenTimelineIO) looking like the film. Each shot is
 * prepared as the film shows it (framed, at its speed, graded, with its look) and kept whole
 * for handles; each transition is its own short shot, rendered exactly; logo, titles and
 * subtitles (karaoke included) lie on a transparent layer above. The original takes and the
 * look as a .cube LUT come along, to grade again from the source.
 */
final class TimelineExport
{
    public function __construct(private TimelineRenderer $renderer)
    {
    }

    /**
     * @param array<string, array{file: string, duration: ?float, title: string, kind: string}> $media files inside $dir
     * @return string the archive's path (in $dir)
     */
    public function archive(array $t, array $media, string $dir, string $name, ?string $film): string
    {
        if (!$this->renderer->available()) { throw new RuntimeException('ffmpeg is not available.'); }
        // Shots matched in colour and subjects found, exactly as in the film (t18).
        $t = $this->renderer->prepare($t, $media, $dir);
        $lut = $t['lut'] !== null ? $media[$t['lut']]['file'] : null;
        $names = [];
        foreach ($media as $id => $item) { $names[$id] = 'media/' . self::slug($item['title']) . '-' . substr(md5($id), 0, 6) . '.' . pathinfo($item['file'], PATHINFO_EXTENSION); }
        $files = [];

        foreach ($t['clips'] as $i => $clip) {
            $names["shot:$i"] = sprintf('shots/%02d-%s.mp4', $i + 1, self::slug($media[$clip['take']]['title']));
            $this->renderer->bake($clip, $t, $dir, $media, $files["shot:$i"] = "shot$i.mp4", $lut);
        }
        $items = self::shots($t, $media);
        foreach ($items as $item) {
            if ($item['kind'] !== 'transition') { continue; }
            $i = $item['clip'];
            $names["transition:$i"] = sprintf('transitions/%02d-%02d-%s.mp4', $i, $i + 1, $item['transition']['type']);
            $this->renderer->transition($dir, 'shot' . ($i - 1) . '.mp4', $item['a_from'], "shot$i.mp4", $item['b_from'], $item['transition'],
                $t['format']['fps'], $files["transition:$i"] = "transition$i.mp4");
        }
        if (TimelineRenderer::decorated($t)) {
            $names['graphics'] = 'graphics.mov';
            $this->renderer->graphics($t, $media, $dir, array_sum(array_column($items, 'film')), $dir . DIRECTORY_SEPARATOR . ($files['graphics'] = 'graphics.mov'));
        }
        $grade = $t['grade'] ?? [];
        $look = null;
        if ($lut !== null || TimelineRenderer::grade([], $grade) !== '' || ($grade['look'] ?? 'none') !== 'none') {
            $look = 'looks/' . ($grade['look'] ?? 'none') . '.cube';
            $this->renderer->cube($grade, $dir, $dir . DIRECTORY_SEPARATOR . 'look.cube', $lut);
        }

        $path = $dir . DIRECTORY_SEPARATOR . $name . '.zip';
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) { throw new RuntimeException('The archive could not be written.'); }
        foreach ($media as $id => $item) { $zip->addFile($dir . DIRECTORY_SEPARATOR . $item['file'], "$name/" . $names[$id]); }
        foreach ($files as $key => $file) { $zip->addFile($dir . DIRECTORY_SEPARATOR . $file, "$name/" . $names[$key]); }
        if ($look !== null) { $zip->addFile($dir . DIRECTORY_SEPARATOR . 'look.cube', "$name/$look"); }
        $zip->addFromString("$name/project.otio", json_encode($this->otio($t, $media, $names, $name), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $zip->addFromString("$name/project.mlt", $this->mlt($t, $media, $names));
        if ($t['titles'] !== []) { $zip->addFromString("$name/titles.srt", self::srt($t['titles'])); }
        if (($t['subtitles']['cues'] ?? []) !== []) { $zip->addFromString("$name/subtitles.srt", self::srt($t['subtitles']['cues'])); }
        if ($film !== null) { $zip->addFile($film, "$name/reference.mp4"); }
        $zip->addFromString("$name/LISEZMOI.txt", $this->readme($t, $name, $look));
        $zip->close();
        return $path;
    }

    /**
     * The first track as it plays: each shot (seconds from the start of its prepared file, and its
     * length in the film) and, between two shots, the transition as a shot of its own, which takes
     * its whole length from both sides. Transitions follow the renderer's rule (shorter than both shots).
     *
     * @return list<array{kind: string, clip: int, from: float, film: float, transition?: array, a_from?: float, b_from?: float}>
     */
    public static function shots(array $t, array $media): array
    {
        $clips = $t['clips'];
        $durations = [];
        foreach ($clips as $i => $clip) {
            $duration = $media[$clip['take']]['duration'] ?? null;
            $end = $clip['out'] ?? $duration;
            if ($end !== null && $duration !== null) { $end = min($end, $duration); }
            if ($end === null) { throw new RuntimeException("Clip $i has no known length."); }
            $durations[$i] = \Ai\Application\Editing\Timeline::clipLength($clip, $end - $clip['in']);
        }
        // The renderer's rule (Timeline::joins), so the project for an editor matches the film.
        $joined = [];
        foreach (\Ai\Application\Editing\Timeline::joins($clips, $durations) as $i => $join) { $joined[$i] = $join > 0 ? $clips[$i]['transition'] : null; }
        $items = [];
        foreach ($clips as $i => $clip) {
            $start = $clip['in'] / $clip['speed'];
            $lead = $joined[$i]['duration'] ?? 0.0;
            $tail = $joined[$i + 1]['duration'] ?? 0.0;
            if ($lead > 0) {
                $items[] = ['kind' => 'transition', 'clip' => $i, 'from' => 0.0, 'film' => $lead, 'transition' => $joined[$i],
                    'a_from' => $clips[$i - 1]['in'] / $clips[$i - 1]['speed'] + $durations[$i - 1] - $lead, 'b_from' => $start];
            }
            // ponytail: a shot shorter than its two transitions keeps 1/25 s, and the edit runs that much longer than the film.
            $items[] = ['kind' => 'shot', 'clip' => $i, 'from' => $start + $lead, 'film' => max(0.04, $durations[$i] - $lead - $tail)];
        }
        return $items;
    }

    public function otio(array $t, array $media, array $names, string $name): array
    {
        $fps = $t['format']['fps'];
        $time = fn (float $seconds) => ['OTIO_SCHEMA' => 'RationalTime.1', 'rate' => (float) $fps, 'value' => (float) round($seconds * $fps)];
        $range = fn (float $start, float $duration) => ['OTIO_SCHEMA' => 'TimeRange.1', 'start_time' => $time($start), 'duration' => $time($duration)];
        $clip = fn (string $label, string $target, float $start, float $duration, array $metadata = []) => ['OTIO_SCHEMA' => 'Clip.1',
            'name' => $label, 'source_range' => $range($start, $duration), 'effects' => [], 'markers' => [], 'metadata' => $metadata,
            'media_reference' => ['OTIO_SCHEMA' => 'ExternalReference.1', 'name' => '', 'target_url' => $target, 'available_range' => null, 'metadata' => []]];
        $gap = fn (float $duration) => ['OTIO_SCHEMA' => 'Gap.1', 'name' => '', 'source_range' => $range(0, $duration), 'effects' => [], 'markers' => [], 'metadata' => []];
        $track = fn (string $label, string $kind, array $children) => ['OTIO_SCHEMA' => 'Track.1', 'name' => $label, 'kind' => $kind,
            'children' => $children, 'effects' => [], 'markers' => [], 'metadata' => [], 'source_range' => null];

        $video = [];
        $length = 0.0;
        foreach (self::shots($t, $media) as $item) {
            // Cut on the film's frames, so rounding never adds up along the track.
            $span = (round(($length + $item['film']) * $fps) - round($length * $fps)) / $fps;
            $video[] = $item['kind'] === 'shot'
                ? $clip($media[$t['clips'][$item['clip']]['take']]['title'], $names['shot:' . $item['clip']], $item['from'], $span)
                : $clip('Transition ' . $item['transition']['type'], $names['transition:' . $item['clip']], 0, $span);
            $length += $item['film'];
        }
        $tracks = [$track('V1', 'Video', $video)];
        if (isset($names['graphics'])) { $tracks[] = $track('V2', 'Video', [$clip('Titres, sous-titres et logo', $names['graphics'], 0, $length)]); }
        foreach ($t['audio'] as $n => $audio) {
            $end = $audio['out'] ?? ($media[$audio['take']]['duration'] ?? $length);
            $duration = min($end - $audio['in'], $length - $audio['start']);
            if ($duration <= 0) { continue; }
            $tracks[] = $track('A' . ($n + 1), 'Audio', array_values(array_filter([$audio['start'] > 0 ? $gap($audio['start']) : null,
                $clip($media[$audio['take']]['title'], $names[$audio['take']], $audio['in'], $duration,
                    ['avatawork' => ['volume' => $audio['volume'], 'fade_in' => $audio['fade_in'], 'fade_out' => $audio['fade_out']]])])));
        }

        return ['OTIO_SCHEMA' => 'Timeline.1', 'name' => $name, 'global_start_time' => null,
            'metadata' => ['avatawork' => ['format' => $t['format'], 'grade' => $t['grade'] ?? null, 'loudness' => $t['loudness']]],
            'tracks' => ['OTIO_SCHEMA' => 'Stack.1', 'name' => 'tracks', 'children' => $tracks, 'effects' => [], 'markers' => [], 'metadata' => [], 'source_range' => null]];
    }

    public function mlt(array $t, array $media, array $names): string
    {
        ['width' => $w, 'height' => $h, 'fps' => $fps] = $t['format'];
        $frames = fn (float $seconds) => (int) round($seconds * $fps);
        $e = fn (string $s) => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $gcd = fn (int $a, int $b) => $b === 0 ? $a : (function ($a, $b) { while ($b) { [$a, $b] = [$b, $a % $b]; } return $a; })($a, $b);
        $d = $gcd($w, $h);
        $xml = ['<?xml version="1.0" encoding="utf-8"?>', '<mlt LC_NUMERIC="C" version="7.0.0" title="Avatawork">',
            sprintf('  <profile description="%dx%d %d fps" width="%d" height="%d" progressive="1" sample_aspect_num="1" sample_aspect_den="1" display_aspect_num="%d" display_aspect_den="%d" frame_rate_num="%d" frame_rate_den="1" colorspace="709"/>',
                $w, $h, $fps, $w, $h, intdiv($w, $d), intdiv($h, $d), $fps)];
        $producers = [];
        $producer = function (string $resource, string $label) use (&$producers, &$xml, $e): string {
            if (isset($producers[$resource])) { return $producers[$resource]; }
            $id = 'producer' . count($producers);
            $xml[] = sprintf('  <producer id="%s"><property name="resource">%s</property><property name="mlt_service">avformat</property><property name="kdenlive:clipname">%s</property></producer>',
                $id, $e($resource), $e($label));
            return $producers[$resource] = $id;
        };

        $playlists = [];
        $video = [];
        $length = 0;
        $at = 0.0;
        foreach (self::shots($t, $media) as $item) {
            $source = $item['kind'] === 'shot'
                ? $producer($names['shot:' . $item['clip']], $media[$t['clips'][$item['clip']]['take']]['title'])
                : $producer($names['transition:' . $item['clip']], 'Transition ' . $item['transition']['type']);
            $in = $frames($item['from']);
            $count = max(1, $frames($at + $item['film']) - $frames($at));
            $at += $item['film'];
            $video[] = sprintf('    <entry producer="%s" in="%d" out="%d"/>', $source, $in, $in + $count - 1);
            $length += $count;
        }
        $playlists['video1'] = $video;
        if (isset($names['graphics'])) {
            $playlists['video2'] = [sprintf('    <entry producer="%s" in="0" out="%d"/>', $producer($names['graphics'], 'Titres, sous-titres et logo'), $length - 1)];
        }
        foreach ($t['audio'] as $n => $audio) {
            $end = $audio['out'] ?? ($media[$audio['take']]['duration'] ?? $length / $fps);
            $count = min($frames($end - $audio['in']), $length - $frames($audio['start']));
            if ($count <= 0) { continue; }
            $in = $frames($audio['in']);
            $playlists['audio' . ($n + 1)] = array_values(array_filter([$audio['start'] > 0 ? sprintf('    <blank length="%d"/>', $frames($audio['start'])) : null,
                sprintf('    <entry producer="%s" in="%d" out="%d"><filter mlt_service="volume"><property name="gain">%s</property></filter></entry>',
                    $producer($names[$audio['take']], $media[$audio['take']]['title']), $in, $in + $count - 1, $audio['volume'])]));
        }
        foreach ($playlists as $id => $entries) { $xml[] = "  <playlist id=\"$id\">"; array_push($xml, ...$entries); $xml[] = '  </playlist>'; }

        $xml[] = sprintf('  <tractor id="tractor0" in="0" out="%d">', $length - 1);
        $xml[] = '    <multitrack>';
        foreach (array_keys($playlists) as $id) { $xml[] = '      <track producer="' . $id . '"' . (str_starts_with($id, 'audio') ? ' hide="video"' : '') . '/>'; }
        $xml[] = '    </multitrack>';
        foreach (array_keys($playlists) as $index => $id) {
            if ($index === 0) { continue; }
            $xml[] = str_starts_with($id, 'audio')
                ? sprintf('    <transition mlt_service="mix" a_track="0" b_track="%d" always_active="1" sum="1"/>', $index)
                : sprintf('    <transition mlt_service="qtblend" a_track="0" b_track="%d" always_active="1"/>', $index);
        }
        $xml[] = '  </tractor>';
        $xml[] = '</mlt>';
        return implode("\n", $xml) . "\n";
    }

    /** @param list<array{text: string, start: float, end: float}> $cues */
    public static function srt(array $cues): string
    {
        $stamp = fn (float $s) => sprintf('%02d:%02d:%02d,%03d', intdiv((int) $s, 3600), intdiv((int) $s % 3600, 60), (int) $s % 60, (int) round(fmod($s, 1) * 1000) % 1000);
        $out = [];
        foreach (array_values($cues) as $n => $cue) { $out[] = ($n + 1) . "\n" . $stamp($cue['start']) . ' --> ' . $stamp($cue['end']) . "\n" . $cue['text'] . "\n"; }
        return implode("\n", $out);
    }

    private function readme(array $t, string $name, ?string $look): string
    {
        $lines = ["Montage « $name » exporté par Avatawork", '',
            'Kdenlive : Fichier › Ouvrir… › project.mlt (garder les dossiers à côté du projet).',
            'DaVinci Resolve : Fichier › Importer › Timeline… › project.otio (Premiere et Final Cut l’importent aussi).',
            'reference.mp4 : le film tel qu’Avatawork l’a rendu, pour comparer.', '',
            'Ce que contient le projet :',
            '- shots/ : chaque plan tel que le film le montre (cadré, à sa vitesse ou sa rampe, avec son mouvement, son fond vert, son étalonnage, son look et ses effets), entier pour garder de la marge avant et après ;',
            '- transitions/ : chaque transition rendue à l’identique (fondu, volet…), posée comme un court plan entre les deux plans ;',
            '- graphics.mov : logo, titres et sous-titres (karaoké compris) sur fond transparent, sur la piste au-dessus du film ;',
            '- media/ : les prises d’origine, sans étalonnage, et les sons ;'];
        if ($look !== null) { $lines[] = "- $look : l’étalonnage et le look du film en LUT, à poser sur les prises d’origine pour repartir de la source (sans l’étalonnage propre à chaque plan ni le grain) ;"; }
        if ($t['titles'] !== [] || ($t['subtitles']['cues'] ?? []) !== []) { $lines[] = '- titles.srt, subtitles.srt : les mêmes textes, pour les retoucher ou les traduire.'; }
        array_push($lines, '', 'À reprendre dans le logiciel :',
            '- le mixage : fondus, musique baissée sous la voix, son propre des plans (dans les prises de media/) et niveau sonore (' . $t['loudness'] . ' LUFS) ; le volume de chaque piste est déjà dans le projet MLT, le mixage fini s’entend dans reference.mp4 ;',
            '- Resolve : si graphics.mov apparaît sur fond noir, Attributs du clip › Vidéo › Mode alpha › Direct.');
        return implode("\n", $lines) . "\n";
    }

    private static function slug(string $title): string
    {
        $plain = class_exists(\Normalizer::class) ? (string) preg_replace('/\p{Mn}+/u', '', (string) \Normalizer::normalize($title, \Normalizer::FORM_D)) : $title;
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($plain)), '-');
        return mb_substr($slug !== '' ? $slug : 'prise', 0, 40);
    }
}
