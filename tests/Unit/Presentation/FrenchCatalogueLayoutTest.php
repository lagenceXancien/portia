<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;

final class FrenchCatalogueLayoutTest extends TestCase
{
    /**
     * 11/12: an entry glued to the one before it (no blank line) is merged with
     * it by the loader the app uses, and the first translation is lost.
     */
    public function testEveryEntryStartsAfterABlankLine(): void
    {
        $lines = file(dirname(__DIR__, 3) . '/locale/fr-FR/LC_MESSAGES/messages.po', FILE_IGNORE_NEW_LINES) ?: [];
        $glued = [];

        foreach ($lines as $index => $line) {
            $previous = $lines[$index - 1] ?? '';
            $starts = str_starts_with($line, 'msgctxt ')
                || (str_starts_with($line, 'msgid ') && !str_starts_with($previous, 'msgctxt '));

            if ($starts && $previous !== '' && !str_starts_with($previous, '#')) {
                $glued[] = ($index + 1) . ': ' . $line;
            }
        }

        self::assertSame([], $glued);
    }
}
