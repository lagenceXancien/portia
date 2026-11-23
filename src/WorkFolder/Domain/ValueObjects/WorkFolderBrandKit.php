<?php

declare(strict_types=1);

namespace WorkFolder\Domain\ValueObjects;

use InvalidArgumentException;

/**
 * A Projet's brand kit (t13, 28/09; a client's until lot 1 of « Projets »): what the video Agent must use exactly and never
 * leave to a model — colors, typefaces, signature, legal lines, tone, and the real
 * files (logo, fonts, app screens, product photos) linked to the Projet.
 */
final class WorkFolderBrandKit
{
    public const ROLES = ['logo', 'font', 'screen', 'product', 'photo'];
    private const ROLE_LABELS = ['logo' => 'logo', 'font' => 'police', 'screen' => "capture d'écran de l'app", 'product' => 'photo produit', 'photo' => 'photo'];

    /** What a refused kit says to the person, from the reason normalize() gave. */
    public static function explain(InvalidArgumentException $refused): string
    {
        return match ($refused->getMessage()) {
            'brand_kit_color_invalid' => __('A color must be a hexadecimal code such as #1A2B3C.'),
            'brand_kit_too_long' => __('A field of the brand kit is too long.'),
            default => __('One of the kit’s files can no longer be found. Remove it and save again.'),
        };
    }

    /**
     * @return array{colors: list<array{name: string, hex: string}>, fonts: list<string>, tagline: string, legal: string, tone: string, files: list<array{id: string, role: string}>}
     * @throws InvalidArgumentException
     */
    public static function normalize(mixed $kit): array
    {
        $kit = is_array($kit) ? $kit : [];
        $text = static function (mixed $value, int $max): string {
            $value = trim(is_scalar($value) ? (string) $value : '');
            if (mb_strlen($value) > $max) { throw new InvalidArgumentException('brand_kit_too_long'); }
            return $value;
        };
        $colors = [];
        foreach (array_slice(is_array($kit['colors'] ?? null) ? $kit['colors'] : [], 0, 12) as $color) {
            $hex = strtoupper(trim((string) (is_array($color) ? ($color['hex'] ?? '') : $color)));
            if ($hex === '') { continue; }
            if (!preg_match('/^#[0-9A-F]{6}$/', $hex)) { throw new InvalidArgumentException('brand_kit_color_invalid'); }
            $colors[] = ['name' => $text(is_array($color) ? ($color['name'] ?? '') : '', 60), 'hex' => $hex];
        }
        $fonts = array_values(array_filter(array_map(fn ($font) => $text($font, 80), array_slice(is_array($kit['fonts'] ?? null) ? $kit['fonts'] : [], 0, 6))));
        $files = [];
        foreach (array_slice(is_array($kit['files'] ?? null) ? $kit['files'] : [], 0, 30) as $file) {
            $id = trim((string) ($file['id'] ?? ''));
            $role = (string) ($file['role'] ?? '');
            if ($id === '' || !in_array($role, self::ROLES, true)) { continue; }
            if (!preg_match('/^[0-9a-f-]{36}$/i', $id)) { throw new InvalidArgumentException('brand_kit_file_invalid'); }
            $files[$id] = ['id' => strtolower($id), 'role' => $role];
        }

        // Trained models (t13): written by BrandLoraTraining only, never by the edit form.
        $loras = [];
        foreach (array_slice(is_array($kit['loras'] ?? null) ? $kit['loras'] : [], 0, 10) as $lora) {
            if (!is_array($lora) || !preg_match('/^[0-9a-f-]{36}$/i', (string) ($lora['id'] ?? ''))) { continue; }
            $loras[] = ['id' => strtolower((string) $lora['id']), 'name' => $text($lora['name'] ?? '', 80), 'trigger' => $text($lora['trigger'] ?? '', 40),
                'status' => in_array($lora['status'] ?? '', ['training', 'ready', 'failed'], true) ? $lora['status'] : 'failed',
                'url' => (string) ($lora['url'] ?? ''), 'status_url' => (string) ($lora['status_url'] ?? ''), 'response_url' => (string) ($lora['response_url'] ?? ''),
                'credits' => (float) ($lora['credits'] ?? 0), 'created_at' => (int) ($lora['created_at'] ?? 0)];
        }

        return ['colors' => $colors, 'fonts' => $fonts, 'tagline' => $text($kit['tagline'] ?? '', 200),
            'legal' => $text($kit['legal'] ?? '', 2000), 'tone' => $text($kit['tone'] ?? '', 1000),
            // What the AI follows in every page of the folder (e13), in the person's own words.
            'instructions' => $text($kit['instructions'] ?? '', 4000),
            'files' => array_values($files), 'loras' => $loras];
    }

    public static function isEmpty(array $kit): bool
    {
        return ($kit['colors'] ?? []) === [] && ($kit['fonts'] ?? []) === [] && ($kit['files'] ?? []) === [] && ($kit['loras'] ?? []) === []
            && trim(($kit['tagline'] ?? '') . ($kit['legal'] ?? '') . ($kit['tone'] ?? '') . ($kit['instructions'] ?? '')) === '';
    }

    /** The kit as a screen gets it: the trained models without the provider's queue addresses. */
    public static function forScreen(array $kit): array
    {
        $kit['loras'] = array_map(fn ($lora) => array_intersect_key($lora, array_flip(['id', 'name', 'trigger', 'status', 'credits', 'created_at'])), $kit['loras'] ?? []);
        return $kit;
    }

    /** The kit's logo, one of the project's images. */
    public static function logoId(array $kit): ?string
    {
        foreach ($kit['files'] ?? [] as $file) {
            if (($file['role'] ?? '') === 'logo') { return $file['id']; }
        }
        return null;
    }

    /**
     * What « Avec le style du projet » adds to an image's or a video's prompt (lot 8 of « Projets »): the colours and
     * the tone, and the logo when it rides along as a reference image. Empty when the kit says none of them.
     */
    public static function forPicture(array $kit, bool $withLogo = false): string
    {
        $parts = [];
        if ($kit['colors'] ?? []) {
            $parts[] = 'Use the brand colours ' . implode(', ', array_map(static fn (array $color): string => trim($color['name'] . ' ' . $color['hex']), $kit['colors']));
        }
        if (($kit['tone'] ?? '') !== '') { $parts[] = 'Mood: ' . rtrim($kit['tone'], ". \n"); }
        if ($withLogo) { $parts[] = 'Place the brand logo from the reference image discreetly, unchanged'; }

        return $parts === [] ? '' : implode('. ', $parts) . '.';
    }

    /**
     * What « Avec le style du projet » asks of the Chat (lot 8 of « Projets »): the project's style in what it writes
     * and in the prompts of what it makes. Empty when the kit holds nothing.
     */
    public static function forWriting(array $kit, string $project): string
    {
        $lines = [];
        if ($kit['colors'] ?? []) {
            $lines[] = '- Colours: ' . implode(', ', array_map(static fn (array $color): string => trim($color['name'] . ' ' . $color['hex']), $kit['colors']));
        }
        if (($kit['tone'] ?? '') !== '') { $lines[] = '- Tone: ' . $kit['tone']; }
        if ($kit['fonts'] ?? []) { $lines[] = '- Typefaces: ' . implode(', ', $kit['fonts']); }
        if (($kit['tagline'] ?? '') !== '') { $lines[] = '- Signature: « ' . $kit['tagline'] . ' »'; }
        if (($kit['legal'] ?? '') !== '') { $lines[] = '- Legal lines, word for word: ' . $kit['legal']; }
        if (($kit['instructions'] ?? '') !== '') { $lines[] = '- Instructions: ' . $kit['instructions']; }
        if (($logo = self::logoId($kit)) !== null) {
            $lines[] = '- Logo: the library image ' . $logo . '; where a tool takes a reference image, give it this one and ask to place it unchanged.';
        }
        if ($lines === []) {
            return '';
        }

        return "The person turned on « With the project's style » for this message. Follow the style of the project « $project » "
            . "in what you write and in the prompts of the images and videos you make:\n" . implode("\n", $lines);
    }

    /** The kit as the Agent reads it, in French, with the file ids it mounts. */
    public static function describe(array $kit, string $client): string
    {
        $lines = ["Kit de marque du projet « $client » (à respecter exactement, jamais laissé à un modèle) :"];
        if ($kit['colors'] ?? []) { $lines[] = '- Couleurs : ' . implode(', ', array_map(fn ($c) => trim($c['name'] . ' ' . $c['hex']), $kit['colors'])); }
        if ($kit['fonts'] ?? []) { $lines[] = '- Polices : ' . implode(', ', $kit['fonts']); }
        if (($kit['tagline'] ?? '') !== '') { $lines[] = '- Signature : « ' . $kit['tagline'] . ' »'; }
        if (($kit['tone'] ?? '') !== '') { $lines[] = '- Ton : ' . $kit['tone']; }
        if (($kit['legal'] ?? '') !== '') { $lines[] = '- Mentions légales, telles quelles : ' . $kit['legal']; }
        if (($kit['instructions'] ?? '') !== '') { $lines[] = '- Consignes : ' . $kit['instructions']; }
        foreach ($kit['files'] ?? [] as $file) { $lines[] = '- Fichier ' . self::ROLE_LABELS[$file['role']] . ' : ' . $file['id'] . ' (mount_takes pour l’utiliser au montage, frames ou images comme référence)'; }
        foreach ($kit['loras'] ?? [] as $lora) {
            if ($lora['status'] !== 'ready' || $lora['url'] === '') { continue; }
            $lines[] = '- Modèle entraîné « ' . $lora['name'] . ' » : pour chaque image où il apparaît, generate_image avec le modèle fal-ai/flux-2/lora, '
                . 'params.loras = [{"path":"' . $lora['url'] . '","scale":0.9}] et le mot « ' . $lora['trigger'] . ' » dans le prompt ; puis anime cette image.';
        }
        return implode("\n", $lines);
    }
}
