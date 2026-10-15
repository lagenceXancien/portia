<?php

declare(strict_types=1);

namespace Ai\Application\Editing;

use InvalidArgumentException;

/**
 * An edit as data (t16, 28/09): what the Agent writes and, later, what the person
 * retouches in the app, instead of an ffmpeg command rewritten each time. The
 * server renders it (TimelineRenderer); changing one shot changes one line.
 * Its tracks follow OpenTimelineIO's model so it can be exported to an editor.
 *
 * Times are seconds. A clip's transition joins it to the previous clip.
 */
final class Timeline
{
    public const TRANSITIONS = ['fade', 'dissolve', 'fadeblack', 'fadewhite', 'wipeleft', 'wiperight', 'wipeup', 'wipedown',
        'slideleft', 'slideright', 'slideup', 'slidedown', 'circleopen', 'circleclose', 'smoothleft', 'smoothright', 'zoomin'];
    public const POSITIONS = ['top', 'center', 'bottom', 'lower-third'];
    public const CORNERS = ['top-left', 'top-right', 'bottom-left', 'bottom-right', 'center'];
    /** Global looks (t16 lot 3), on top of the per-shot adjustments. */
    public const LOOKS = ['none', 'warm', 'cool', 'film', 'bw', 'vivid', 'soft'];
    public const ADJUSTMENTS = ['exposure', 'contrast', 'saturation', 'temperature'];
    /** Effects (t16 lot 4), on a shot or on the whole film, each with an amount from 0 to 1. */
    public const EFFECTS = ['blur', 'sharpen', 'grain', 'vignette', 'glow', 'chromatic', 'stutter'];
    /** What a sound track is in the mix (t17): voices are heard over the music, which dips under them. */
    public const ROLES = ['voice', 'music', 'sfx'];

    /**
     * @return array{format: array{width:int,height:int,fps:int,fit:string}, clips: list<array>, audio: list<array>, titles: list<array>, overlays: list<array>, lut: ?string, loudness: float}
     * @throws InvalidArgumentException with a message the Agent can act on
     */
    public static function normalize(mixed $input): array
    {
        if (!is_array($input)) { throw new InvalidArgumentException('timeline doit être un objet.'); }
        $format = is_array($input['format'] ?? null) ? $input['format'] : [];
        $even = fn (mixed $v, int $default) => max(16, min(4096, (int) ($v ?? $default) & ~1));
        $out = ['format' => ['width' => $even($format['width'] ?? null, 1920), 'height' => $even($format['height'] ?? null, 1080),
            'fps' => max(12, min(60, (int) ($format['fps'] ?? 25))),
            // Whole on a blurred copy of itself for every shot too (t24): the editor offers it for the film.
            'fit' => in_array($format['fit'] ?? 'cover', ['cover', 'contain', 'blur'], true) ? ($format['fit'] ?? 'cover') : 'cover']];

        $clips = self::list($input['clips'] ?? null, 200, 'clips');
        if ($clips === []) { throw new InvalidArgumentException('clips doit contenir au moins un plan.'); }
        foreach ($clips as $n => $clip) {
            $in = self::seconds($clip['in'] ?? 0, "clips[$n].in");
            $end = self::seconds($clip['out'] ?? null, "clips[$n].out", true);
            if ($end !== null && $end <= $in + 0.04) { throw new InvalidArgumentException("clips[$n] : out doit dépasser in."); }
            $transition = null;
            if (is_array($clip['transition'] ?? null) && $n > 0) {
                $type = (string) ($clip['transition']['type'] ?? 'fade');
                if (!in_array($type, self::TRANSITIONS, true)) { throw new InvalidArgumentException("clips[$n].transition.type : " . implode(', ', self::TRANSITIONS) . '.'); }
                $transition = ['type' => $type, 'duration' => max(0.1, min(3.0, (float) ($clip['transition']['duration'] ?? 0.5)))];
            }
            $speed = max(0.25, min(4.0, (float) ($clip['speed'] ?? 1)));
            // A speed ramp (t16 lot 3): from speed at the start of the shot to speed_end at its end.
            $ramp = isset($clip['speed_end']) && is_numeric($clip['speed_end']) ? max(0.25, min(4.0, (float) $clip['speed_end'])) : null;
            $out['clips'][] = ['take' => self::take($clip['take'] ?? null, "clips[$n].take"), 'in' => $in, 'out' => $end,
                'speed' => $speed, 'speed_end' => $ramp !== null && abs($ramp - $speed) > 0.01 ? $ramp : null,
                'transition' => $transition, 'grade' => self::adjustments($clip['grade'] ?? null),
                'motion' => self::motion($clip['motion'] ?? null, "clips[$n].motion"), 'effects' => self::effects($clip['effects'] ?? null, "clips[$n].effects"),
                'key' => self::key($clip['key'] ?? null, "clips[$n].key"),
                // The shot's own sound (t17): 0 leaves it out, 1 as recorded.
                'volume' => round(max(0.0, min(2.0, (float) ($clip['volume'] ?? 0))), 3),
                'focus' => self::focus($clip['focus'] ?? null, "clips[$n].focus"),
                // How this shot fills another frame (t09 idea, 29/09): cropped, whole with bars, or whole on a blurred copy of itself.
                'fit' => in_array($clip['fit'] ?? null, ['cover', 'contain', 'blur'], true) ? $clip['fit'] : null];
        }

        $out['audio'] = [];
        foreach (self::list($input['audio'] ?? null, 20, 'audio') as $n => $track) {
            $in = self::seconds($track['in'] ?? 0, "audio[$n].in");
            $end = self::seconds($track['out'] ?? null, "audio[$n].out", true);
            if ($end !== null && $end <= $in + 0.04) { throw new InvalidArgumentException("audio[$n] : out doit dépasser in."); }
            $out['audio'][] = ['take' => self::take($track['take'] ?? null, "audio[$n].take"), 'start' => self::seconds($track['start'] ?? 0, "audio[$n].start"),
                'in' => $in, 'out' => $end, 'volume' => max(0.0, min(2.0, (float) ($track['volume'] ?? 1))),
                'fade_in' => max(0.0, min(10.0, (float) ($track['fade_in'] ?? 0))), 'fade_out' => max(0.0, min(10.0, (float) ($track['fade_out'] ?? 0))),
                // null: read from the take (a voice-over is a voice, other sounds are music).
                'role' => in_array($track['role'] ?? null, self::ROLES, true) ? $track['role'] : null];
        }

        $out['titles'] = [];
        foreach (self::list($input['titles'] ?? null, 50, 'titles') as $n => $title) {
            $text = trim((string) ($title['text'] ?? ''));
            if ($text === '' || mb_strlen($text) > 300) { throw new InvalidArgumentException("titles[$n].text : 1 à 300 caractères."); }
            [$start, $end] = [self::seconds($title['start'] ?? 0, "titles[$n].start"), self::seconds($title['end'] ?? null, "titles[$n].end")];
            if ($end <= $start) { throw new InvalidArgumentException("titles[$n] : end doit dépasser start."); }
            $out['titles'][] = ['text' => $text, 'start' => $start, 'end' => $end,
                'font' => isset($title['font']) && $title['font'] !== '' ? self::take($title['font'], "titles[$n].font") : null,
                'size' => max(8, min(400, (int) ($title['size'] ?? 64))), 'color' => self::color($title['color'] ?? '#FFFFFF', "titles[$n].color"),
                'position' => in_array($title['position'] ?? 'bottom', self::POSITIONS, true) ? ($title['position'] ?? 'bottom') : 'bottom',
                'box' => ($title['box'] ?? false) === true, 'box_color' => self::color($title['box_color'] ?? '#000000', "titles[$n].box_color"),
                'fade' => max(0.0, min(2.0, (float) ($title['fade'] ?? 0.3)))];
        }

        $out['overlays'] = [];
        foreach (self::list($input['overlays'] ?? null, 10, 'overlays') as $n => $overlay) {
            [$start, $end] = [self::seconds($overlay['start'] ?? 0, "overlays[$n].start"), self::seconds($overlay['end'] ?? null, "overlays[$n].end")];
            if ($end <= $start) { throw new InvalidArgumentException("overlays[$n] : end doit dépasser start."); }
            $out['overlays'][] = ['take' => self::take($overlay['take'] ?? null, "overlays[$n].take"), 'start' => $start, 'end' => $end,
                'position' => in_array($overlay['position'] ?? 'bottom-right', self::CORNERS, true) ? ($overlay['position'] ?? 'bottom-right') : 'bottom-right',
                'width' => max(0.03, min(1.0, (float) ($overlay['width'] ?? 0.15)))];
        }

        // Subtitles (t16 lot 3): timed cues and one style for all of them.
        $subtitles = is_array($input['subtitles'] ?? null) ? $input['subtitles'] : [];
        $style = is_array($subtitles['style'] ?? null) ? $subtitles['style'] : [];
        $cues = [];
        foreach (self::list($subtitles['cues'] ?? null, 600, 'subtitles.cues') as $n => $cue) {
            $text = trim((string) ($cue['text'] ?? ''));
            if ($text === '' || mb_strlen($text) > 120) { throw new InvalidArgumentException("subtitles.cues[$n].text : 1 à 120 caractères."); }
            [$start, $end] = [self::seconds($cue['start'] ?? 0, "subtitles.cues[$n].start"), self::seconds($cue['end'] ?? null, "subtitles.cues[$n].end")];
            if ($end <= $start) { throw new InvalidArgumentException("subtitles.cues[$n] : end doit dépasser start."); }
            $words = [];
            foreach (self::list($cue['words'] ?? null, 30, "subtitles.cues[$n].words") as $w) {
                $said = trim((string) ($w['text'] ?? ''));
                if ($said === '' || !is_numeric($w['start'] ?? null)) { continue; }
                $words[] = ['text' => mb_substr($said, 0, 40), 'start' => round(max($start, (float) $w['start']), 3), 'end' => round(min($end, max((float) $w['start'], (float) ($w['end'] ?? $w['start']))), 3)];
            }
            $cues[] = ['text' => $text, 'start' => $start, 'end' => $end] + ($words !== [] ? ['words' => $words] : []);
        }
        $out['subtitles'] = ['cues' => $cues, 'style' => [
            'font' => isset($style['font']) && $style['font'] !== '' ? self::take($style['font'], 'subtitles.style.font') : null,
            'size' => max(12, min(200, (int) ($style['size'] ?? 54))),
            'color' => self::color($style['color'] ?? '#FFFFFF', 'subtitles.style.color'),
            'position' => in_array($style['position'] ?? 'bottom', self::POSITIONS, true) ? ($style['position'] ?? 'bottom') : 'bottom',
            'box' => ($style['box'] ?? true) === true, 'box_color' => self::color($style['box_color'] ?? '#000000', 'subtitles.style.box_color'),
            'uppercase' => ($style['uppercase'] ?? false) === true,
            // The colour a word takes as it is said (karaoke); none leaves the phrases plain.
            'highlight' => isset($style['highlight']) && $style['highlight'] !== '' ? self::color($style['highlight'], 'subtitles.style.highlight') : null]];

        $out['lut'] = isset($input['lut']) && $input['lut'] !== '' ? self::take($input['lut'], 'lut') : null;
        $grade = is_array($input['grade'] ?? null) ? $input['grade'] : [];
        $out['grade'] = ['look' => in_array($grade['look'] ?? 'none', self::LOOKS, true) ? ($grade['look'] ?? 'none') : 'none'] + self::adjustments($grade);
        $out['effects'] = self::effects($input['effects'] ?? null, 'effects');
        // Shots matched in colour (t18): each pulled toward the reference (a style frame or shot), or the film's average.
        $match = $input['match'] ?? null;
        $out['match'] = is_array($match) || $match === true ? [
            'reference' => is_array($match) && isset($match['reference']) && $match['reference'] !== '' ? self::take($match['reference'], 'match.reference') : null,
            'amount' => round(max(0.0, min(1.0, (float) (is_array($match) ? ($match['amount'] ?? 0.7) : 0.7))), 3)] : null;
        $out['loudness'] = max(-30.0, min(-5.0, (float) ($input['loudness'] ?? -14)));
        // How far the music dips under the voices (t17): 0 not at all, 1 far down.
        $out['ducking'] = round(max(0.0, min(1.0, (float) ($input['ducking'] ?? 0.7))), 3);

        return $out;
    }

    /**
     * What changed from one version to the next, in French, for the Agent to respect a person's
     * retouches (t16 lot 6, 29/09): shot by shot, then the other tracks as a whole.
     *
     * @return list<string>
     */
    public static function changes(array $before, array $after): array
    {
        $said = [];
        $count = [count($before['clips']), count($after['clips'])];
        if ($count[0] !== $count[1]) { $said[] = "nombre de plans : {$count[0]} → {$count[1]}"; }
        foreach ($after['clips'] as $n => $clip) {
            $old = $before['clips'][$n] ?? null;
            if ($old === null) { $said[] = 'plan ' . ($n + 1) . ' : ajouté (prise ' . $clip['take'] . ')'; continue; }
            if ($old['take'] !== $clip['take']) { $said[] = 'plan ' . ($n + 1) . ' : autre prise (' . $clip['take'] . ')'; }
            foreach (['in' => 'début', 'out' => 'fin', 'speed' => 'vitesse'] as $key => $label) {
                if (($old[$key] ?? null) != ($clip[$key] ?? null)) { $said[] = 'plan ' . ($n + 1) . " : $label " . json_encode($old[$key] ?? null) . ' → ' . json_encode($clip[$key] ?? null); }
            }
            // Its length too (t24): a crossfade the person made slower is a retouch the Agent must keep.
            $join = fn (?array $t) => $t === null ? 'coupe franche' : $t['type'] . ' ' . $t['duration'] . ' s';
            if ($join($old['transition'] ?? null) !== $join($clip['transition'] ?? null)) {
                $said[] = 'plan ' . ($n + 1) . ' : transition ' . $join($old['transition'] ?? null) . ' → ' . $join($clip['transition'] ?? null);
            }
            if (($old['grade'] ?? []) != ($clip['grade'] ?? [])) { $said[] = 'plan ' . ($n + 1) . ' : étalonnage retouché'; }
            foreach (['speed_end' => 'rampe de vitesse', 'motion' => 'mouvement (zoom, déplacement)', 'effects' => 'effets', 'key' => 'fond vert', 'volume' => 'son du plan', 'focus' => 'cadrage', 'fit' => 'plan entier ou rogné'] as $key => $label) {
                if (($old[$key] ?? null) != ($clip[$key] ?? null)) { $said[] = 'plan ' . ($n + 1) . " : $label retouché"; }
            }
        }
        foreach (['titles' => 'titres', 'audio' => 'pistes son', 'overlays' => 'logo et incrustations'] as $key => $label) {
            if (($before[$key] ?? []) != ($after[$key] ?? [])) { $said[] = "$label modifiés"; }
        }
        if (($before['subtitles'] ?? []) != ($after['subtitles'] ?? [])) { $said[] = 'sous-titres modifiés'; }
        if (($before['effects'] ?? []) != ($after['effects'] ?? [])) { $said[] = 'effets du film retouchés'; }
        if (($before['match'] ?? null) != ($after['match'] ?? null)) { $said[] = ($after['match'] ?? null) === null ? 'plans plus accordés en couleur' : 'plans accordés en couleur'; }
        if (($before['loudness'] ?? -14) != ($after['loudness'] ?? -14) || ($before['ducking'] ?? 0.7) != ($after['ducking'] ?? 0.7)) {
            $said[] = 'mixage retouché (niveau ' . ($after['loudness'] ?? -14) . ' LUFS, musique sous la voix ' . ($after['ducking'] ?? 0.7) . ')';
        }
        if (($before['lut'] ?? null) !== ($after['lut'] ?? null)) { $said[] = 'LUT ' . ($after['lut'] === null ? 'retirée' : 'changée'); }
        if (($before['grade'] ?? []) != ($after['grade'] ?? [])) { $said[] = 'étalonnage du film retouché (look ' . ($after['grade']['look'] ?? 'none') . ')'; }
        if ($before['format'] != $after['format']) { $said[] = "format {$after['format']['width']}×{$after['format']['height']}"; }
        return $said;
    }

    /** Every take the timeline uses, once. @return list<string> */
    public static function takes(array $timeline): array
    {
        $ids = [...array_column($timeline['clips'], 'take'), ...array_filter(array_map(fn ($clip) => $clip['key']['background'] ?? null, $timeline['clips'])),
            ...array_filter([$timeline['match']['reference'] ?? null]),
            ...array_column($timeline['audio'], 'take'),
            ...array_filter(array_column($timeline['titles'], 'font')), ...array_column($timeline['overlays'], 'take'),
            ...array_filter([$timeline['subtitles']['style']['font'] ?? null])];
        if ($timeline['lut'] !== null) { $ids[] = $timeline['lut']; }
        return array_values(array_unique($ids));
    }

    /**
     * Seconds a shot lasts in the film for $span seconds of its take: at its speed, or along its
     * ramp (the speed changes evenly over the take, so the film time is a logarithm).
     */
    public static function clipLength(array $clip, float $span): float
    {
        [$a, $b] = [(float) $clip['speed'], (float) ($clip['speed_end'] ?? $clip['speed'])];
        return abs($b - $a) < 1e-6 ? $span / $a : $span / ($b - $a) * log($b / $a);
    }

    /**
     * The transitions that happen (t24): a transition joins two shots only when it fits in both with
     * 0.05 s to spare -- in this shot, and in what the previous shot shows once its own transition
     * is taken -- otherwise the join is a straight cut. The renderer, the export and the editor use
     * this one rule, so the film, the project for an editor and the timeline agree.
     *
     * @param list<array> $clips normalized clips
     * @param array<int, float> $durations each shot's seconds in the film
     * @return array<int, float> each shot's overlap with the previous one (0 for a cut)
     */
    public static function joins(array $clips, array $durations): array
    {
        $joins = [];
        foreach ($clips as $i => $clip) {
            $join = $i > 0 ? ($clip['transition'] ?? null) : null;
            $room = $i > 0 ? min($durations[$i - 1] - $joins[$i - 1], $durations[$i]) - 0.05 : 0.0;
            $joins[$i] = $join !== null && (float) $join['duration'] < $room ? (float) $join['duration'] : 0.0;
        }
        return $joins;
    }

    /** A slow zoom or pan across the shot (t16 lot 3): framing at its start and at its end. */
    private static function motion(mixed $motion, string $name): ?array
    {
        if ($motion === null) { return null; }
        if (!is_array($motion)) { throw new InvalidArgumentException("$name : un objet {from, to}."); }
        $frame = function (mixed $f) {
            $f = is_array($f) ? $f : [];
            return ['zoom' => round(max(1.0, min(3.0, (float) ($f['zoom'] ?? 1))), 3),
                'x' => round(max(-1.0, min(1.0, (float) ($f['x'] ?? 0))), 3), 'y' => round(max(-1.0, min(1.0, (float) ($f['y'] ?? 0))), 3)];
        };
        $out = ['from' => $frame($motion['from'] ?? null), 'to' => $frame($motion['to'] ?? null)];
        return $out['from'] === $out['to'] && $out['from']['zoom'] === 1.0 ? null : $out;
    }

    /**
     * Where a cropped shot keeps its picture (t18): the centre (null), the subject found by the server
     * ('auto'), or {x, y} from −1 (left, top) to 1 (right, bottom).
     */
    private static function focus(mixed $focus, string $name): string|array|null
    {
        if ($focus === null || $focus === 'center') { return null; }
        if ($focus === 'auto') { return 'auto'; }
        if (!is_array($focus)) { throw new InvalidArgumentException("$name : null, \"auto\" ou {x, y}."); }
        return ['x' => round(max(-1.0, min(1.0, (float) ($focus['x'] ?? 0))), 3), 'y' => round(max(-1.0, min(1.0, (float) ($focus['y'] ?? 0))), 3)];
    }

    /** @return list<array{type: string, amount: float}> */
    private static function effects(mixed $effects, string $name): array
    {
        $out = [];
        foreach (self::list($effects, 8, $name) as $n => $effect) {
            $type = (string) ($effect['type'] ?? '');
            if (!in_array($type, self::EFFECTS, true)) { throw new InvalidArgumentException("{$name}[$n].type : " . implode(', ', self::EFFECTS) . '.'); }
            $out[] = ['type' => $type, 'amount' => round(max(0.0, min(1.0, (float) ($effect['amount'] ?? 0.5))), 3)];
        }
        return $out;
    }

    /** A green (or blue) screen keyed out (t16 lot 4) and the new background behind it. */
    private static function key(mixed $key, string $name): ?array
    {
        if ($key === null || $key === false) { return null; }
        if (!is_array($key)) { throw new InvalidArgumentException("$name : un objet {color, background…}."); }
        return ['color' => self::color($key['color'] ?? '#00FF00', "$name.color"),
            'similarity' => round(max(0.01, min(0.6, (float) ($key['similarity'] ?? 0.15))), 3),
            'blend' => round(max(0.0, min(0.5, (float) ($key['blend'] ?? 0.08))), 3),
            'spill' => round(max(0.0, min(1.0, (float) ($key['spill'] ?? 0.5))), 3),
            'background' => isset($key['background']) && $key['background'] !== '' ? self::take($key['background'], "$name.background") : null];
    }

    /** Exposure, contrast, saturation and temperature, each from −1 to 1 (0 leaves the picture as it is). */
    private static function adjustments(mixed $grade): array
    {
        $grade = is_array($grade) ? $grade : [];
        $out = [];
        foreach (self::ADJUSTMENTS as $key) { $out[$key] = round(max(-1.0, min(1.0, (float) ($grade[$key] ?? 0))), 3); }
        return $out;
    }

    private static function list(mixed $value, int $max, string $name): array
    {
        if ($value === null) { return []; }
        if (!is_array($value) || !array_is_list($value)) { throw new InvalidArgumentException("$name doit être une liste."); }
        if (count($value) > $max) { throw new InvalidArgumentException("$name : $max éléments au plus."); }
        foreach ($value as $n => $item) { if (!is_array($item)) { throw new InvalidArgumentException("{$name}[$n] doit être un objet."); } }
        return $value;
    }

    private static function seconds(mixed $value, string $name, bool $optional = false): ?float
    {
        if ($value === null && $optional) { return null; }
        if (!is_numeric($value) || (float) $value < 0 || (float) $value > 3600) { throw new InvalidArgumentException("$name : un nombre de secondes entre 0 et 3600."); }
        return round((float) $value, 3);
    }

    private static function take(mixed $value, string $name): string
    {
        $id = trim((string) $value);
        if (!preg_match('/^[A-Za-z0-9_.:-]{1,80}$/', $id)) { throw new InvalidArgumentException("$name : un take_id."); }
        return $id;
    }

    private static function color(mixed $value, string $name): string
    {
        $hex = strtoupper(trim((string) $value));
        if (!preg_match('/^#[0-9A-F]{6}$/', $hex)) { throw new InvalidArgumentException("$name : une couleur #RRGGBB."); }
        return $hex;
    }
}
