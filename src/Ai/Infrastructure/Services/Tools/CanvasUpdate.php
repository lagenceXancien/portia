<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools;

use Ai\Application\Commands\UpdateArtifactCommand;
use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\Entities\ArtifactEntity;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\ValueObjects\ArtifactKind;
use Billing\Domain\ValueObjects\CreditCount;
use Easy\Container\Attributes\Inject;
use Override;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

class CanvasUpdate extends AbstractTool implements ToolInterface
{
    public const LOOKUP_KEY = 'canvas_update';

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
        return 'Edits a document that is already open in Canvas, addressed by
        its identifier. Prefer targeted edits: each edit replaces one exact
        snippet with new text, so only the part that changes is rewritten.
        Provide "content" instead of "edits" only when the change is so
        sweeping that rewriting the whole document is genuinely simpler.';
    }

    #[Override]
    public function getDefinitions(): array
    {
        return [
            "type" => "object",

            // A changed kind leads, ahead of the edits it comes with, for the
            // same reason it leads in CanvasCreate: it moves the document
            // between the conversation and the panel, and the sooner that is
            // known the less the reader sees of it in the wrong place.
            "properties" => [
                "kind" => [
                    "type" => "string",
                    "description" => "A new kind, only if the document has "
                        . "genuinely become something else — a draft note that "
                        . "is now an email, say. Omit it to leave the document "
                        . "where the reader last saw it; changing the kind "
                        . "moves it between the conversation and the panel.",
                    "enum" => array_map(
                        fn(ArtifactKind $k): string => $k->value,
                        ArtifactKind::cases()
                    ),
                ],
                "identifier" => [
                    "type" => "string",
                    "description" => "The identifier of the document to edit.",
                ],
                "edits" => [
                    "type" => "array",
                    "description" => "The edits to apply, in order. Each "
                        . "old_string must appear exactly once in the "
                        . "document; include surrounding context to make it "
                        . "unique.",
                    "items" => [
                        "type" => "object",
                        "properties" => [
                            "old_string" => [
                                "type" => "string",
                                "description" => "The exact text to replace, "
                                    . "copied verbatim from the document.",
                            ],
                            "new_string" => [
                                "type" => "string",
                                "description" => "The text to put in its "
                                    . "place. Use an empty string to delete.",
                            ],
                        ],
                        "required" => ["old_string", "new_string"],
                    ],
                ],
                "content" => [
                    "type" => "string",
                    "description" => "A complete replacement for the "
                        . "document. Only for sweeping rewrites; prefer "
                        . "\"edits\".",
                ],
                "title" => [
                    "type" => "string",
                    "description" => "A new title, if it should change.",
                ],
            ],
            "required" => ["identifier"]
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

        if ($identifier === '') {
            throw new CallException('An identifier is required.');
        }

        $edits = is_array($params['edits'] ?? null) ? $params['edits'] : [];
        $content = $params['content'] ?? null;
        $title = $params['title'] ?? null;

        if (!$edits && !is_string($content)) {
            throw new CallException(
                'Provide either "edits" or "content" to change the document.'
            );
        }

        $cmd = new UpdateArtifactCommand(
            $conversation,
            $identifier,
            array_values($edits),
            is_string($content) ? $content : null,
            is_string($title) && trim($title) !== '' ? trim($title) : null,
            ArtifactKind::tryFrom((string) ($params['kind'] ?? '')),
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
                    ? 'The document was updated in the conversation. Do not '
                    . 'repeat its contents in your reply.'
                    : 'The document was updated in the Canvas panel. Do not '
                    . 'repeat its contents in your reply.',
            ], JSON_PRETTY_PRINT),
            new CreditCount(0),
            $artifact
        );
    }
}
