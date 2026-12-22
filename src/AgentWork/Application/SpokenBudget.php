<?php

declare(strict_types=1);

namespace AgentWork\Application;

/**
 * The most a person said a work may spend (« 2 crédits maximum », « budget de 1 500 crédits », « up to 40 credits »).
 * The chat's model is asked to pass it on and sometimes forgets, and a message sent straight to an Agent never
 * meets that model: what the person wrote is read here, once, for both ways.
 */
final class SpokenBudget
{
    private const AMOUNT = '(\d{1,3}(?:[ \x{00A0}\x{202F}]\d{3})+|\d+(?:[.,]\d+)?)\s*(?:cr[ée]dits?|credits?)\b';
    private const LIMIT = '(?:maximum|maxi|max|au plus|grand maximum|at most|tops)\b';
    private const BEFORE = '(?:budget|plafond|limite|limit|cap|maximum|maxi|max|au plus|pas plus|jusqu[’\']à'
        . '|no more than|at most|up to)';
    private const LINK = '\s*(?:de|of|:|est|is|à|to)?\s*(?:max(?:imum|i)?\s*(?:de|of|:)?\s*)?';

    public function read(string $text): ?float
    {
        $found = preg_match('/' . self::AMOUNT . '\s*(?:au\s+)?' . self::LIMIT . '/iu', $text, $match) === 1
            || preg_match('/\b' . self::BEFORE . self::LINK . self::AMOUNT . '/iu', $text, $match) === 1;
        if (!$found) {
            return null;
        }
        $amount = (float) str_replace(',', '.', (string) preg_replace('/[ \x{00A0}\x{202F}]/u', '', $match[1]));

        return $amount > 0 ? $amount : null;
    }
}
