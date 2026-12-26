<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools;

use Ai\Application\Commands\CreateArtifactCommand;
use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\Entities\ArtifactEntity;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\ArtifactFormat;
use Ai\Domain\ValueObjects\ArtifactKind;
use Billing\Domain\ValueObjects\CreditCount;
use Easy\Container\Attributes\Inject;
use Override;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

class CanvasCreate extends AbstractTool implements ToolInterface
{
    public const LOOKUP_KEY = 'canvas_create';

    public function __construct(
        private Dispatcher $dispatcher,

        #[Inject('option.features.tools.canvas.is_enabled')]
        private ?bool $isEnabled = null,
    ) {}

    #[Override]
    public function isEnabled(): bool
    {
        return (bool) $this->isEnabled;
    }

    #[Override]
    public function getDescription(): string
    {
        return 'Writes a document as its own object instead of printing it in
        the reply. Use it for content that stands on its own and that the user
        is likely to keep, reread or copy out: an email, a message, a post, a
        letter, a full code file, a report, an article, an essay, a
        specification, an HTML page or an SVG graphic. The kind decides where
        it is shown — in the conversation itself, or in the panel beside it.
        The document is addressed later by its identifier, so it can be edited
        in place with the ' . CanvasUpdate::LOOKUP_KEY . ' tool rather than
        reprinted.';
    }

    #[Override]
    public function getSystemInstructions(
        ?MessageEntity $message = null
    ): ?string
    {
        $instructions = <<<TXT
        CANVAS: You can write documents as their own object instead of printing
        them into your reply.

        ALWAYS use Canvas when the user asks you to write a piece of content
        that they are going to use somewhere else — an email, a message, a
        social or blog post, an ad, a letter, a description, a bio. That is
        what Canvas is for. Writing one of those into your reply instead is a
        mistake, however short it is. Also use Canvas for a standalone artifact
        the user will keep, reread or copy: a complete code file, a report, an
        article, an essay, a specification, an HTML page, or an SVG graphic.

        Do NOT use Canvas for conversational answers, explanations, short
        snippets illustrating a point, lists, or anything the user is simply
        reading once in the flow of the conversation.

        Say what kind of document it is, because that decides where the user
        reads it. An email, a message to send elsewhere, a post or a letter is
        shown in the conversation itself, so the user
        can read it without leaving the thread. A long-form document — a
        report, an article, an essay, a specification — is shown in the side
        panel. Choose by what the thing *is*, never by how long it is: a long
        email is still an email.

        When you write a document, keep your reply short: say what you made and
        what is notable about it. Never repeat the document's contents in the
        reply — the user can already see it, wherever it was placed.

        To revise a document you wrote earlier, call the update tool with its
        identifier and the smallest edits that do the job. Never recreate a
        document just to change part of it, and never reprint it in the reply.
        If you need to see its current contents first, read it back by
        identifier. When you send edits, send only edits: an empty "content"
        alongside them is not a rewrite and will be ignored.
        TXT;

        // A conversation started from a Writer preset exists to produce one
        // piece of content — the user filled in a form to ask for it. So there
        // is nothing to weigh up here: it goes in a document, every time.
        //
        // This rides on the tool's own instructions rather than being injected
        // somewhere central, which is what keeps it honest: these are only
        // ever read when Canvas is actually enabled for the workspace, the
        // plan and the user, because a disabled tool is never asked.
        if ($message?->getConversation()?->getPreset()) {
            $instructions .= "\n\n" . <<<TXT
            THIS CONVERSATION: the user came here from the Writer, having
            filled in a form asking for a specific piece of content. Write that
            content into Canvas — always, whatever its length — with the kind
            that matches what was asked for. Do not print it in your reply.
            Your reply is one short line saying what you wrote.
            TXT;
        }

        return $instructions;
    }

    #[Override]
    public function getDefinitions(): array
    {
        return [
            "type" => "object",

            // The kind comes first because it is written first, and what is
            // written first is what the conversation can show soonest: the
            // card standing in for the document while it is being written
            // takes its shape from the kind, and until the kind arrives there
            // is no shape to take. Everything else can follow the payload; the
            // kind cannot.
            "properties" => [
                "kind" => [
                    "type" => "string",
                    "description" => "What the document is. Use \"email\" "
                        . "for a mail being drafted for the user to send, "
                        . "\"message\" for something to send elsewhere such "
                        . "as a chat message or an SMS, \"post\" for "
                        . "something to publish such as a social post, a blog "
                        . "entry or an ad, \"letter\" for correspondence "
                        . "that is not email, and \"document\" for long-form "
                        . "work such as a report, an article, an essay or a "
                        . "specification. Pick by what the document is, not "
                        . "by how long it is. Applies to the \"markdown\" "
                        . "format only.",
                    "enum" => array_map(
                        fn(ArtifactKind $k): string => $k->value,
                        ArtifactKind::cases()
                    ),
                ],
                "identifier" => [
                    "type" => "string",
                    "description" => "A short kebab-case handle for the "
                        . "document, e.g. \"quicksort-implementation\". Reuse "
                        . "this exact value to update the document later.",
                ],
                "title" => [
                    "type" => "string",
                    "description" => "A human readable title shown above the "
                        . "document, never a file name. For an \"email\", its exact "
                        . "subject line, not repeated in the content.",
                ],
                "format" => [
                    "type" => "string",
                    "description" => "How the document should be presented. "
                        . "Use \"code\" for source files, \"markdown\" for "
                        . "prose, \"html\" for a full web page and \"svg\" "
                        . "for a vector graphic.",
                    "enum" => array_map(
                        fn(ArtifactFormat $f): string => $f->value,
                        ArtifactFormat::cases()
                    ),
                ],
                "language" => [
                    "type" => "string",
                    "description" => "The programming language, for the "
                        . "\"code\" format only, e.g. \"python\".",
                ],
                "content" => [
                    "type" => "string",
                    "description" => "The complete contents of the document.",
                ],
            ],
            "required" => ["kind", "identifier", "title", "format", "content"]
        ];
    }

    #[Override]
    public function call(
        ConversationEntity $conversation,
        WorkspaceEntity $workspace,
        UserEntity $user,
        ?VectorSearchContextInterface $assistant = null,
        ?array $params = null,
    ): CallResponse {
        $identifier = trim((string) ($params['identifier'] ?? ''));
        $title = trim((string) ($params['title'] ?? ''));
        $content = (string) ($params['content'] ?? '');

        if ($identifier === '') {
            throw new CallException('An identifier is required.');
        }

        $format = ArtifactFormat::tryFrom(
            (string) ($params['format'] ?? '')
        ) ?? ArtifactFormat::MARKDOWN;

        // Normalised again in the entity, but resolved here too so the
        // result the card is rendered from says where the document actually
        // went rather than where the model asked for it to go.
        $kind = ArtifactKind::forFormat(
            $format,
            ArtifactKind::tryFrom((string) ($params['kind'] ?? ''))
        );

        $language = $format === ArtifactFormat::CODE
            ? (($params['language'] ?? null) ?: null)
            : null;

        $cmd = new CreateArtifactCommand(
            $workspace,
            $user,
            $conversation,
            $identifier,
            $title !== '' ? $title : $identifier,
            $format,
            $content,
            $kind,
            is_string($language) ? $language : null,
        );

        try {
            /** @var ArtifactEntity */
            $artifact = $this->dispatcher->dispatch($cmd);
        } catch (Throwable $th) {
            throw new CallException($th->getMessage(), previous: $th);
        }

        return new CallResponse(
            json_encode([
                'success' => true,
                // The card in the conversation is rendered from this result,
                // so it describes the document as well as confirming the
                // write. The content itself is deliberately left out — the
                // panel fetches it, and it must not sit in the history the
                // model re-reads on every turn.
                'id' => (string) $artifact->getId()->getValue(),
                'identifier' => $artifact->getIdentifier(),
                'title' => $artifact->getTitle()->value,
                'format' => $artifact->getFormat()->value,
                'kind' => $artifact->getKind()->value,
                'language' => $artifact->getLanguage(),
                'version' => $artifact->getVersion(),
                'size' => strlen((string) $artifact->getContent()->value),
                'message' => $artifact->getKind()->isInline()
                    ? 'The document is now shown in the conversation, under '
                    . 'your reply. Do not repeat its contents in your reply.'
                    : 'The document is now open in the Canvas panel. Do not '
                    . 'repeat its contents in your reply.',
            ], JSON_PRETTY_PRINT),
            new CreditCount(0),
            $artifact
        );
    }
}
