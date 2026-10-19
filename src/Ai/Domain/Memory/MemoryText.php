<?php

declare(strict_types=1);

namespace Ai\Domain\Memory;

/**
 * Comparaison textuelle de deux souvenirs.
 *
 * Calque de WatchSemanticChangeDetector (Jaccard sur les jetons de trois
 * caracteres et plus), reecrit ici plutot que reutilise pour ne pas creer une
 * dependance du module Ai vers le module Watch.
 *
 * Ce que cette classe sait faire : reconnaitre une reformulation. Ce qu'elle
 * ne sait pas faire : distinguer une contradiction d'une simple variation.
 * « j'habite a Lyon » et « j'habite a Paris » sont aussi proches que « j'aime
 * le cafe » et « j'aime le the » ; c'est au modele de declarer la premiere
 * paire comme un remplacement.
 */
final class MemoryText
{
    /** Les jetons plus courts n'apportent rien et gonflent l'union. */
    private const MIN_TOKEN_LENGTH = 3;

    public function fingerprint(string $value): string
    {
        return self::hash($value);
    }

    public function compare(string $left, string $right): float
    {
        return self::similarity($left, $right);
    }

    public static function normalize(string $value): string
    {
        $value = mb_strtolower(trim($value));
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
        $value = $ascii !== false ? $ascii : $value;

        // Espaces et ponctuation ne doivent pas faire diverger deux ecritures
        // du meme fait.
        $collapsed = preg_replace('/[^a-z0-9]+/', ' ', $value);

        return trim($collapsed ?? $value);
    }

    /**
     * Empreinte stable d'un souvenir, utilisee pour rejeter un doublon exact
     * sans lire la moindre autre ligne.
     */
    public static function hash(string $value): string
    {
        return hash('sha256', self::normalize($value));
    }

    /** @return array<string,true> */
    public static function tokens(string $value): array
    {
        $parts = preg_split(
            '/[^\p{L}\p{N}]+/u',
            mb_strtolower($value),
            -1,
            PREG_SPLIT_NO_EMPTY
        ) ?: [];

        $tokens = [];
        foreach ($parts as $part) {
            if (mb_strlen($part) >= self::MIN_TOKEN_LENGTH) {
                $tokens[$part] = true;
            }
        }

        return $tokens;
    }

    /** Indice de Jaccard, entre 0.0 et 1.0. */
    public static function similarity(string $left, string $right): float
    {
        $leftTokens = self::tokens($left);
        $rightTokens = self::tokens($right);

        if ($leftTokens === [] && $rightTokens === []) {
            return 1.0;
        }

        if ($leftTokens === [] || $rightTokens === []) {
            return 0.0;
        }

        $intersection = count(array_intersect_key($leftTokens, $rightTokens));
        $union = count($leftTokens + $rightTokens);

        return round($intersection / $union, 4);
    }
}
