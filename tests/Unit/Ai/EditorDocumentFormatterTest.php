<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Services\EditorDocumentFormatter;
use PHPUnit\Framework\TestCase;

final class EditorDocumentFormatterTest extends TestCase
{
    public function testMarkdownTableBecomesEditorTableBlock(): void
    {
        $formatter = new EditorDocumentFormatter();

        $value = $formatter->markdownToEditorValue(implode("\n", [
            '# Action items',
            '',
            '| Action | Owner | Due date | Evidence / timestamp |',
            '| --- | --- | --- | --- |',
            '| Define the target audience | Non precise | Non precise | [00:00] |',
            '| Recruit ambassadors | Non precise | Non precise | [00:29] |',
        ]));

        self::assertSame('header', $value['blocks'][0]['type']);
        self::assertSame('table', $value['blocks'][1]['type']);
        self::assertSame([
            ['Action', 'Owner', 'Due date', 'Evidence / timestamp'],
            ['Define the target audience', 'Non precise', 'Non precise', '[00:00]'],
            ['Recruit ambassadors', 'Non precise', 'Non precise', '[00:29]'],
        ], $value['blocks'][1]['data']['content']);
    }

    public function testMarkdownTableRoundTripsThroughEditorValue(): void
    {
        $formatter = new EditorDocumentFormatter();
        $markdown = implode("\n", [
            '| Action | Owner |',
            '| --- | --- |',
            '| Send **proposal** | Alice |',
        ]);

        $roundTrip = $formatter->editorValueToMarkdown(
            $formatter->markdownToEditorValue($markdown)
        );

        self::assertStringContainsString('| Action | Owner |', $roundTrip);
        self::assertStringContainsString('| Send **proposal** | Alice |', $roundTrip);
    }
}
