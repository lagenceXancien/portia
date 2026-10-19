<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools\Media;

use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Infrastructure\Services\StoredFileUpload;
use Ai\Infrastructure\Services\Tools\AbstractTool;
use File\Domain\Entities\AbstractFileEntity;
use File\Infrastructure\FileService;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UploadedFileInterface;
use Shared\Infrastructure\Services\ModelRegistry;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * What the tools that make things have in common.
 *
 * Four tools, one capability: an image, a video, a voice-over and a
 * transcript are all "the chat made me something", which is why one key gates
 * them (see ToolCollection) and one card draws them (cards/media.twig). This
 * holds the parts of that they genuinely share -- naming models in a schema an
 * LLM will accept, keeping to the models a workspace actually has, and turning
 * a reference the model wrote back into a file a provider can read.
 *
 * Extracted once four tools existed rather than when the first one did, so it
 * is shaped by what they really share and not by what one of them looked like.
 */
abstract class AbstractMediaTool extends AbstractTool
{
    /** LLM tool JSON encodes "/" as "\/"; some models reject that. Expose "/" as this token in enums instead. */
    protected const MODEL_SLASH_TOKEN = '__SLASH__';

    /** Beyond this the references stop helping and start confusing the model. */
    protected const MAX_REFERENCES = 4;

    /** @var list<string> */
    protected array $models = [];

    public function __construct(
        protected ConversationMediaCatalogue $catalogue,
        protected FileService $files,
        protected StreamFactoryInterface $streamFactory,
        protected ModelRegistry $registry,
    ) {}

    /**
     * Fill {@see $models} from every registered service of one kind.
     *
     * Called by each tool's constructor rather than here, because the service
     * interface is the one thing that differs and the container hands each
     * tool its own dependencies.
     *
     * @param class-string $serviceInterface
     */
    protected function loadModels(
        AiServiceFactoryInterface $factory,
        string $serviceInterface,
    ): void {
        foreach ($factory->list($serviceInterface) as $service) {
            foreach ($service->getSupportedModels() as $model) {
                $this->models[] = $model->value;
            }
        }
    }

    /**
     * The models this workspace may actually use.
     *
     * The schema cannot be filtered per workspace -- getDefinitions() takes no
     * arguments and the tool is built once by the container -- so the enum
     * lists everything and the narrowing happens in the two places that do
     * have a workspace: the instructions say what is available, and call()
     * refuses to send anything else.
     *
     * @return list<string>
     */
    protected function grantedModels(WorkspaceEntity $workspace): array
    {
        return array_values(array_filter(
            $this->models,
            fn(string $m): bool => $workspace->isModelGranted($m)
        ));
    }

    /**
     * The model to actually run, and whether that is the one asked for.
     *
     * A model the plan does not grant used to travel all the way to the
     * command handler and come back as a ModelNotAccessibleException, which
     * the user read as a bare error. Substituting and saying so is the better
     * failure.
     *
     * @param list<string> $granted
     * @return array{model: string, substituted: bool}
     */
    protected function resolveModel(mixed $requested, array $granted): array
    {
        $asked = is_string($requested)
            ? $this->decodeModelIdFromToolCall($requested)
            : null;

        $substituted = $asked !== null && !in_array($asked, $granted, true);

        return [
            'model' => ($asked !== null && !$substituted) ? $asked : $granted[0],
            'substituted' => $substituted,
        ];
    }

    /**
     * How many reference files this model takes, from its registry card.
     * Zero means it cannot take any.
     *
     * `$key` is the block the card records them under: images name theirs
     * `images`, video models name theirs `frames`.
     */
    protected function referenceLimit(string $model, string $key = 'images'): int
    {
        foreach ($this->registry['directory'] ?? [] as $service) {
            foreach ($service['models'] ?? [] as $card) {
                if (($card['key'] ?? null) !== $model) {
                    continue;
                }

                $block = $card['config'][$key] ?? null;

                // Every model that takes references declares them, OpenAi's
                // included, so an absent block genuinely means it cannot.
                return is_array($block)
                    ? (int) ($block['limit'] ?? 1)
                    : 0;
            }
        }

        return 0;
    }

    /**
     * The references the model named, resolved to stored files and capped at
     * what the chosen model will actually take.
     *
     * A reference that resolves to nothing is dropped rather than fatal: the
     * generation is still worth running, and the result tells the model which
     * ones were honoured.
     *
     * @return array{files: list<AbstractFileEntity>, refs: list<string>}
     */
    protected function resolveReferences(
        ConversationEntity $conversation,
        mixed $requested,
        int $limit,
    ): array {
        if (!is_array($requested) || $requested === [] || $limit < 1) {
            return ['files' => [], 'refs' => []];
        }

        $limit = min($limit, self::MAX_REFERENCES);

        $files = [];
        $refs = [];
        $seen = [];

        foreach ($requested as $ref) {
            if (!is_string($ref) || count($files) >= $limit) {
                continue;
            }

            $file = $this->catalogue->resolve($conversation, $ref);

            if (!$file) {
                continue;
            }

            // Models sometimes name the same file twice -- once by the
            // reference and once by a prefix of it.
            $id = $file->getId()->getValue()->toString();

            if (isset($seen[$id])) {
                continue;
            }

            $seen[$id] = true;
            $files[] = $file;
            $refs[] = ConversationMediaCatalogue::ref($file);
        }

        return ['files' => $files, 'refs' => $refs];
    }

    /** A stored file, handed to a command that expects an upload. */
    protected function upload(AbstractFileEntity $file): UploadedFileInterface
    {
        return new StoredFileUpload(
            $file,
            $this->files,
            $this->streamFactory
        );
    }

    /**
     * The models available here, and which of them accept references -- which
     * an id does not reveal and the model cannot guess.
     *
     * @param list<string> $granted
     */
    protected function describeModels(
        array $granted,
        string $referenceKey,
        string $noun,
    ): array {
        $lines = [];

        $lines[] = 'Models available to this workspace: '
            . implode(', ', $granted) . '.';

        $editable = array_values(array_filter(
            $granted,
            fn(string $m): bool => $this->referenceLimit($m, $referenceKey) > 0
        ));

        $lines[] = $editable === []
            ? 'None of these accepts a reference image, so every request '
            . 'produces a new ' . $noun . ' from the prompt alone. If the user '
            . 'asks to change one that already exists, say that is not '
            . 'available with the models on this plan rather than quietly '
            . 'making an unrelated one.'
            : 'Only these accept reference images: '
            . implode(', ', $editable) . '. When the user asks to change, '
            . 'adjust or build on something that already exists, name it and '
            . 'choose one of those models. Writing a fresh prompt instead '
            . 'loses everything the user liked about the original.';

        return $lines;
    }

    /** Les réglages du Studio choisis dans le chat pour ce message : le modèle n'a plus à les choisir. */
    protected function describeBrief(?MessageEntity $message, string $kind): array
    {
        $brief = $message ? \Ai\Infrastructure\Services\StudioBrief::ofMessage($message, $kind) : null;
        if (!$brief) {
            return [];
        }

        return ['STUDIO SETTINGS: the person chose the ' . $kind . ' model and settings in the Studio mode of the chat (model '
            . $brief->model . '). Generate with this tool, writing the prompt from their request: the model, settings, style and '
            . 'camera choices are applied automatically. Do not pick another model.'];
    }

    /** The catalogue of what this conversation already holds, when it holds any. */
    protected function describeCatalogue(?MessageEntity $message): array
    {
        if (!$message) {
            return [];
        }

        $catalogue = $this->catalogue->render(
            $message->getConversation(),
            $message
        );

        if (!$catalogue) {
            return [];
        }

        return [
            $catalogue,
            'Refer to these by their reference, exactly as written above. '
            . '"It", "that one" and "the last one" mean the most recent entry '
            . 'unless the user says otherwise.',
        ];
    }

    protected function encodeModelIdForToolSchema(string $model): string
    {
        return str_replace('/', self::MODEL_SLASH_TOKEN, $model);
    }

    protected function decodeModelIdFromToolCall(string $model): string
    {
        return str_replace(self::MODEL_SLASH_TOKEN, '/', $model);
    }

    /** The model enum as the schema advertises it. */
    protected function modelEnum(): array
    {
        return array_map(
            fn(string $m): string => $this->encodeModelIdForToolSchema($m),
            $this->models
        );
    }
}
