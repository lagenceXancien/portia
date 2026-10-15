<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services;

/**
 * L'invite que le Studio envoie au modèle, composée côté serveur pour les Agents.
 *
 * Le Studio ajoute le style puis les choix Cinéma dans le navigateur
 * (studio-prompt.js, studio-cinema.js) : le serveur n'en voit que le texte.
 * Un Agent, lui, n'a pas de navigateur. Même catalogue (config/studio/cinema.json),
 * même résultat : les cas de tests/fixtures/studio-prompt-*.json tiennent les deux d'accord.
 */
final class StudioPrompt
{
    private const DEFAULTS = ['camera' => 'standard', 'lens' => 'standard', 'focal' => 'standard', 'aperture' => 'standard',
        'shot' => '', 'stock' => '', 'look' => '', 'light' => '', 'palette' => ''];

    /** Une palette de l'utilisateur se choisit sous la forme « custom:<id> », ses couleurs dans paletteColors. */
    private const CUSTOM = 'custom:';

    private static ?array $groups = null;

    /** @return list<array{key:string,label:string,options:list<array{value:string,label:string,prompt:string}>}> */
    public static function groups(): array
    {
        return self::$groups ??= json_decode((string) file_get_contents(dirname(__DIR__, 4) . '/config/studio/cinema.json'), true, 512, JSON_THROW_ON_ERROR)['groups'];
    }

    /** La consigne, puis le rendu du style (composeStyledPrompt). */
    public static function styled(?string $prompt, ?string $template): ?string
    {
        $base = self::trim($prompt);
        $suffix = self::trim($template);
        if ($suffix === '') { return $base !== '' ? $base : null; }
        if ($base === '') { return $suffix; }

        return self::stripEnd($base) . '. ' . $suffix;
    }

    /** La consigne, puis « Cinematic: … » si un choix a été fait (composeCinemaPrompt). */
    public static function cinematic(?string $prompt, array $choices): ?string
    {
        $base = self::trim($prompt);
        $fragments = self::fragments($choices);
        if ($fragments === []) { return $base !== '' ? $base : null; }
        $suffix = 'Cinematic: ' . implode(', ', $fragments) . '.';

        return $base !== '' ? self::stripEnd($base) . '. ' . $suffix : $suffix;
    }

    /** @return list<string> Les phrases à ajouter, dans l'ordre du catalogue, sans les « Standard ». */
    public static function fragments(array $choices): array
    {
        $fragments = [];
        foreach (self::groups() as $group) {
            $value = $choices[$group['key']] ?? self::DEFAULTS[$group['key']] ?? '';
            if ($group['key'] === 'palette' && str_starts_with((string) $value, self::CUSTOM)) {
                $colors = array_values(array_filter((array) ($choices['paletteColors'] ?? []), 'is_string'));
                $prompt = $colors !== [] ? 'colour palette limited to ' . implode(', ', $colors) : '';
            } else {
                $option = null;
                foreach ($group['options'] as $candidate) { if ($candidate['value'] === (string) $value) { $option = $candidate; break; } }
                $prompt = ($option ?? $group['options'][0])['prompt'];
            }
            if ($prompt !== '') { $fragments[] = $prompt; }
        }

        return $fragments;
    }

    /** Comme String.prototype.trim : tout espace Unicode. */
    private static function trim(?string $text): string
    {
        return (string) preg_replace('/^\s+|\s+$/u', '', (string) $text);
    }

    private static function stripEnd(string $text): string
    {
        return (string) preg_replace('/[.\s]+$/u', '', $text);
    }
}
