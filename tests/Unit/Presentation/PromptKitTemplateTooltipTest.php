<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;

final class PromptKitTemplateTooltipTest extends TestCase
{
    /**
     * @dataProvider promptKitTemplates
     */
    public function testAiTooltipUsesHtmlAttributeEscapingOnly(string $template): void
    {
        $contents = file_get_contents(dirname(__DIR__, 3) . '/' . $template);

        self::assertIsString($contents);
        self::assertStringContainsString(
            'x-tooltip.raw="{{ __(\'Describe the PromptKit template with AI\') }}"',
            $contents
        );
        self::assertStringContainsString(
            'aria-label="{{ __(\'Describe the PromptKit template with AI\') }}"',
            $contents
        );
        self::assertStringNotContainsString(
            "__('Describe the PromptKit template with AI')|e('js')",
            $contents
        );
    }

    /**
     * @return iterable<string,array{string}>
     */
    public static function promptKitTemplates(): iterable
    {
        yield 'creation page' => ['resources/views/templates/app/promptkit-template-create.twig'];
        yield 'editing page' => ['resources/views/templates/app/promptkit-template.twig'];
    }

    public function testCreationPageShowsPersistentProgressFeedback(): void
    {
        $root = dirname(__DIR__, 3);
        $template = (string) file_get_contents(
            $root . '/resources/views/templates/app/promptkit-template-create.twig'
        );
        $script = (string) file_get_contents(
            $root . '/resources/assets/js/app/promptkit-template-create.js'
        );

        self::assertStringContainsString('data-testid="promptkit-creation-progress"', $template);
        self::assertStringContainsString('aria-live="polite"', $template);
        self::assertStringContainsString('creationStatusLabel()', $template);
        self::assertStringContainsString("creationStage: 'idle'", $script);
        self::assertStringContainsString("this.creationStage = 'saving'", $script);
        self::assertStringContainsString("this.creationStage = 'opening'", $script);
    }

    public function testWriterCreatesAnEditorDocumentFromGeneratedContentBeforeOpening(): void
    {
        $root = dirname(__DIR__, 3);
        $template = (string) file_get_contents(
            $root . '/resources/views/templates/app/writer.twig'
        );
        $script = (string) file_get_contents(
            $root . '/resources/assets/js/app/writer.js'
        );

        self::assertStringContainsString('@click="openDocumentInEditor(docs[index])"', $template);
        self::assertStringNotContainsString(':href="`app/editor/${docs[index].id}`"', $template);
        self::assertStringContainsString("api.post('/editor/documents'", $script);
        self::assertStringContainsString('content: doc.content', $script);
        self::assertStringContainsString('window.location.href = `/app/editor/${editorDocumentId}`', $script);
    }

    public function testClientPresentationUsesOneCommentControlWithAnIntegratedCount(): void
    {
        $template = (string) file_get_contents(
            dirname(__DIR__, 3) . '/resources/views/templates/app/client-presentation.twig'
        );

        self::assertStringNotContainsString("__('Commentaires ouverts')", $template);
        self::assertStringContainsString('x-text="openComments > 99 ? \'99+\' : openComments"', $template);
        self::assertStringContainsString(
            '$refs.presentationCommentsMenu.toggleAttribute(\'data-open\')',
            $template
        );
    }
}
