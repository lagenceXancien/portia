<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;

final class ChatFrontend41ContractTest extends TestCase
{
    public function testMessageTemplateSupportsCanonicalAndLegacyTextParts(): void
    {
        $template = $this->read('resources/views/snippets/cards/message.twig');

        self::assertStringContainsString("part.text ?? part.content ?? ''", $template);
        self::assertStringContainsString("rawPart.type === 'reasoning'", $template);
        self::assertStringContainsString("rawPart.type === 'tool_call'", $template);
        self::assertStringContainsString("type === 'source'", $template);
        self::assertStringContainsString("type === 'error'", $template);
    }

    public function testTemporaryConversationCanBeCreatedAndSaved(): void
    {
        $chat = $this->read('resources/assets/js/app/chat.js');

        self::assertStringContainsString('const temporary = this.isTemporary', $chat);
        self::assertStringContainsString('const data = temporary ? { temporary: true } : {};', $chat);
        self::assertStringContainsString('async saveTemporaryConversation()', $chat);
        self::assertStringContainsString('{ temporary: false }', $chat);
        self::assertStringContainsString("parts: text ? [{ type: 'text', text }] : []", $chat);
    }

    public function testHistoryUpdatesAreNormalizedAndPreserveLoadedMessages(): void
    {
        $chat = $this->read('resources/assets/js/app/chat.js');

        self::assertStringContainsString('conversation = this.normalizeConversation(conversation);', $chat);
        self::assertStringContainsString('mergeConversationState(', $chat);
        self::assertStringContainsString('messages: _nestedMessages,', $chat);
        self::assertStringContainsString('messages_loaded: _nestedMessagesLoaded,', $chat);
        self::assertStringContainsString('...conversationMetadata,', $chat);
        self::assertStringContainsString('messages_loaded: false,', $chat);
        self::assertStringNotContainsString('this.mergeConversation(conversation, msg.conversation);', $chat);
        self::assertStringContainsString('this.sortHistory();', $chat);
        self::assertStringContainsString('async toggleConversationPin(conversation)', $chat);
        self::assertStringContainsString('is_pinned: conversation.is_pinned', $chat);
    }

    public function testReasoningSummaryIsSanitizedAndLateStreamErrorsAreReconciled(): void
    {
        $chat = $this->read('resources/assets/js/app/chat.js');

        self::assertStringContainsString('function generateReasoningSummary(text)', $chat);
        self::assertStringContainsString('function reasoningPlainText(markdown)', $chat);
        self::assertStringContainsString('async refreshConversationAfterStreamError()', $chat);
        self::assertStringContainsString('await this.refreshConversationAfterStreamError();', $chat);
        self::assertStringContainsString("{ errorHandler: false, cache: 'no-store' }", $chat);
    }

    public function testConversationLibraryUsesPersistentPinning(): void
    {
        $list = $this->read('resources/assets/js/app/list.js');
        $handler = $this->read('src/Presentation/RequestHandlers/Api/Library/UpdateItemRequestHandler.php');
        $resource = $this->read('src/Presentation/Resources/Api/ConversationResource.php');

        self::assertStringContainsString('if (this.isConversationList())', $list);
        self::assertStringContainsString('is_pinned: object.is_pinned', $list);
        self::assertStringContainsString('Object.assign(object, this.hydrateResource(response.data))', $list);
        self::assertStringContainsString("property_exists(\$payload, 'is_pinned')", $handler);
        self::assertStringContainsString("'is_pinned' => \$conv->isPinned()", $resource);
        self::assertStringContainsString("'pinned_at' => new DateTimeResource", $resource);
    }

    public function testGlobalUsageCreditsModalLoadsItsAlpineComponent(): void
    {
        $entrypoint = $this->read('resources/assets/js/app/index.js');

        self::assertStringContainsString(
            "names: ['billing', 'plans', 'packs', 'customCredits', 'usageCredits']",
            $entrypoint
        );
    }

    public function testChatBootstrapUsesThePositionalAvataworkConfiguration(): void
    {
        $chat = $this->read('resources/assets/js/app/chat.js');
        $template = $this->read('resources/views/templates/app/chat.twig');

        self::assertStringNotContainsString('this.config.', $chat);
        self::assertStringContainsString('services.forEach(service => {', $chat);
        self::assertStringContainsString('if (conversation) {', $chat);
        self::assertStringContainsString('t.push(...types);', $chat);
        self::assertStringContainsString('attachmentsExpanded: false', $chat);
        self::assertStringNotContainsString('x-ref="config"', $template);
    }

    public function testChatFileValidationHelpersAreDefinedBeforeUse(): void
    {
        $chat = $this->read('resources/assets/js/app/chat.js');

        self::assertStringContainsString('function buildFileAccept(fileTypes)', $chat);
        self::assertStringContainsString('function isFileTypeAllowed(file, fileTypes)', $chat);
        self::assertStringContainsString('function needsImageNormalization(file)', $chat);
        self::assertStringContainsString('function normalizeImageFile(file)', $chat);
    }

    public function testChatComposerExposesTheScrollToBottomControl(): void
    {
        $chat = $this->read('resources/assets/js/app/chat.js');
        $template = $this->read('resources/views/templates/app/chat.twig')
            . $this->read('resources/views/snippets/chat/scroll-to-bottom.twig');

        self::assertStringContainsString('showScrollButton: false', $chat);
        self::assertStringContainsString("addEventListener('scroll', this._onContentScroll", $chat);
        self::assertStringContainsString('updateScrollButton()', $chat);
        self::assertStringContainsString('scrollToBottom()', $chat);
        self::assertStringContainsString('x-show="showScrollButton"', $template);
        self::assertStringContainsString('@click="scrollToBottom()"', $template);
        self::assertStringContainsString('getLastMessage()?.isProcessing', $template);
        self::assertStringContainsString(
            '{% include "snippets/typing.twig" with {size: \'20px\'} %}',
            $template
        );
        self::assertStringContainsString('aria-label="{{ __(\'Aller en bas\') }}"', $template);
    }

    public function testChatComposerExposesMotionEnhancementsWithoutChangingUploadActions(): void
    {
        $template = $this->read('resources/views/templates/app/chat.twig')
            . $this->read('resources/views/snippets/chat/attachment-stack.twig');

        self::assertStringContainsString("attachment_stack_testid|default('chat-attachment-stack')", $template);
        self::assertStringContainsString('files.slice(files.length > 3 ? -2 : 0)', $template);
        self::assertStringContainsString(':src="previewUrl(file)"', $template);
        self::assertStringContainsString('@click="modal.open(\'attachments\')"', $template);
        self::assertStringContainsString('data-testid="chat-composer-glow"', $template);
        self::assertStringContainsString('has-[textarea:focus]:shadow-lg', $template);
        self::assertStringContainsString('data-testid="chat-empty-state"', $template);
        self::assertStringContainsString(":class=\"isTemporary ? 'grayscale-100 opacity-90' : ''\"", $template);
    }

    public function testChatTemplateTagsRemainBalanced(): void
    {
        $template = $this->read('resources/views/templates/app/chat.twig');

        self::assertSame(
            substr_count($template, '<template'),
            substr_count($template, '</template>')
        );
        self::assertStringContainsString(
            '<template x-for="i in pinnedHistory"',
            $template
        );
    }

    private function read(string $relativePath): string
    {
        $contents = file_get_contents(dirname(__DIR__, 3) . '/' . $relativePath);
        self::assertIsString($contents);

        return $contents;
    }
}
