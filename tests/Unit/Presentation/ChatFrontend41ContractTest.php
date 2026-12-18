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

    public function testPrivateModeDecidesWhetherAConversationIsTemporary(): void
    {
        // Portia 5.1: private mode rides on the request header (api.js), the
        // chat no longer asks for a temporary conversation, and Save lives in
        // the head bar (snippets/head.twig), not in an incognito bar.
        $chat = $this->read('resources/assets/js/app/chat.js');
        $api = $this->read('resources/assets/js/api.js');
        $head = $this->read('resources/views/snippets/head.twig');

        self::assertStringContainsString("api.post(this.conversationEndpoint || '/ai/conversations', {})", $chat);
        self::assertStringNotContainsString('saveTemporaryConversation', $chat);
        self::assertStringNotContainsString('isTemporary', str_replace('isTemporaryConversation', '', $chat));
        self::assertStringContainsString("opts.headers['X-Private-Mode'] = header;", $api);
        self::assertStringContainsString("shown_item ~ ' && item.is_temporary'", $head);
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
        // Pinning moved to the V5 Recents menu (recents.js togglePin).
        $recents = (string) file_get_contents(dirname(__DIR__, 3) . '/resources/assets/js/app/recents.js');
        self::assertStringContainsString('togglePin(item)', $recents);
        self::assertStringContainsString('is_pinned: pinned', $recents);
    }

    public function testReasoningSummaryIsSanitizedAndLateStreamErrorsAreReconciled(): void
    {
        $chat = $this->read('resources/assets/js/app/chat.js');

        // The model's reasoning notes are no longer shown (11/12): a neutral label only.
        self::assertStringContainsString("getReasoningSummary() {\n            return this.thinkingLabel;", $chat);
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
        $template = $this->read('resources/views/snippets/chat/composer.twig');

        self::assertStringContainsString('function buildFileAccept(fileTypes)', $chat);
        self::assertStringContainsString('function isFileTypeAllowed(file, fileTypes)', $chat);
        self::assertStringContainsString('function needsImageNormalization(file)', $chat);
        self::assertStringContainsString('function normalizeImageFile(file)', $chat);
        self::assertStringContainsString("parts.push('image/*')", $chat);
        self::assertStringContainsString("['heic', 'heif'].includes(extension)", $chat);
        self::assertStringContainsString(':accept="adapter.file_accept"', $template);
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
        self::assertStringContainsString('aria-label="{{ __(\'Jump to bottom\') }}"', $template);
    }

    public function testChatComposerIsTheSharedV5ComposerWithItsInPlaceAttachments(): void
    {
        $page = $this->read('resources/views/templates/app/chat.twig');
        $template = $page
            . $this->read('resources/views/snippets/chat/composer.twig')
            . $this->read('resources/views/snippets/chat/attachment-stack.twig');

        self::assertStringContainsString('{% include "snippets/chat/composer.twig"', $page);
        self::assertStringContainsString('<x-composer-input', $template);
        self::assertStringContainsString('has-[[contenteditable]:focus]:shadow-chat-composer-focus', $template);
        self::assertStringContainsString("attachment_stack_testid|default('chat-attachment-stack')", $template);
        // Every file is its own card since 14/12 (beeed9dcc), no more pile of the last two.
        self::assertStringContainsString('x-for="(file, index) in files"', $template);
        // Object URLs go through previewUrl(), which revokes them when a file
        // leaves the composer.
        self::assertStringContainsString(':src="previewUrl(file)"', $template);
        self::assertStringNotContainsString('URL.createObjectURL', $template);
        // The cards show in place (14/12): nothing to unfold, and no attachments modal.
        self::assertStringNotContainsString('attachmentsExpanded = true', $template);
        self::assertStringNotContainsString('<modal-element name="attachments', $template);
        self::assertStringContainsString('data-testid="chat-empty-state"', $template);
        self::assertStringContainsString('{% include "/snippets/private-note.twig" %}', $template);
    }

    public function testChatTemplateTagsRemainBalanced(): void
    {
        $template = $this->read('resources/views/templates/app/chat.twig');

        self::assertSame(
            substr_count($template, '<template'),
            substr_count($template, '</template>')
        );
    }

    private function read(string $relativePath): string
    {
        $contents = file_get_contents(dirname(__DIR__, 3) . '/' . $relativePath);
        self::assertIsString($contents);

        return $contents;
    }
}
