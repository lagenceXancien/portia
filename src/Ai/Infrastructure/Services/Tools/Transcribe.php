<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools;

use Ai\Application\Commands\GenerateTranscriptionCommand;
use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\Entities\TranscriptionEntity;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\Transcription\TranscriptionServiceInterface;
use Ai\Infrastructure\Services\Tools\Media\AbstractMediaTool;
use Ai\Infrastructure\Services\Tools\Media\ConversationMediaCatalogue;
use Ai\Infrastructure\Services\Tools\Media\MediaResult;
use Billing\Domain\ValueObjects\CreditCount;
use Easy\Container\Attributes\Inject;
use File\Infrastructure\FileService;
use Override;
use Psr\Http\Message\StreamFactoryInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Services\ModelRegistry;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Writes down what was said in a recording the user attached.
 *
 * The odd one of the four: it makes something out of what is already in the
 * conversation rather than out of a prompt. It reaches it through the same
 * reference space the image tools use, which is why StoredFileUpload was
 * typed against AbstractFileEntity rather than ImageFileEntity.
 */
class Transcribe extends AbstractMediaTool implements ToolInterface
{
    /** The tool the model calls. Gated by `generate_media`, like its siblings. */
    public const LOOKUP_KEY = 'transcribe_media';

    /**
     * How much of the transcript rides back in the tool result.
     *
     * It goes in the result rather than being fetched by the card, unlike a
     * Canvas document: a transcript is usually the thing the user wants
     * discussed next, and a model that cannot read what it just transcribed
     * is no use. The cap is what keeps that from growing without limit in the
     * history re-read every turn -- the whole text is on the item either way.
     */
    private const MAX_TRANSCRIPT_CHARS = 20000;

    public function __construct(
        private Dispatcher $dispatcher,
        AiServiceFactoryInterface $aiServiceFactory,
        ConversationMediaCatalogue $catalogue,
        FileService $files,
        StreamFactoryInterface $streamFactory,
        ModelRegistry $registry,

        #[Inject('option.features.tools.generate_media.is_enabled')]
        private ?bool $isEnabled = null,
        private ?\Ai\Application\Services\ModelGate $gate = null,
    ) {
        parent::__construct($catalogue, $files, $streamFactory, $registry);

        $this->loadModels(
            $aiServiceFactory,
            TranscriptionServiceInterface::class
        );
    }

    /**
     * The plan's model that hears best and is switched on: the meeting models (speakers) before the
     * text ones, Scribe v2 before OpenAI's that stop on 26/02/2027 (10/11). Was the first in the list.
     *
     * @param non-empty-list<string> $granted
     */
    private function preferred(array $granted): string
    {
        $order = [...\Ai\Application\Services\AudioTranscriptionService::MEETING_MODELS, ...\Ai\Application\Services\AudioTranscriptionService::TEXT_MODELS];
        foreach ($order as $key) {
            if (in_array($key, $granted, true) && ($this->gate === null || $this->gate->isUsable(new \Ai\Domain\ValueObjects\Model($key)))) {
                return $key;
            }
        }

        return $granted[0];
    }

    #[Override]
    public function isEnabled(): bool
    {
        return (bool) $this->isEnabled && count($this->models) > 0;
    }

    #[Override]
    public function getDescription(): string
    {
        return 'Transcribes an audio or video file the user attached to this
        conversation. Use it when the user asks what was said in a recording,
        for a transcript, or to summarise or answer questions about something
        they attached. It works only on files already in the conversation --
        it cannot fetch a URL and cannot record anything.';
    }

    #[Override]
    public function getSystemInstructions(
        ?MessageEntity $message = null
    ): ?string {
        if (!$message) {
            return null;
        }

        $catalogue = $this->catalogue->renderAudible(
            $message->getConversation(),
            $message
        );

        // Silent when there is nothing to transcribe, which is most
        // conversations -- this text would otherwise ride on every request
        // advertising a tool with nothing to work on.
        if (!$catalogue) {
            return null;
        }

        return "TRANSCRIPTION\n\n" . $catalogue . "\n\n"
            . 'Pass the reference of the recording to transcribe. The '
            . 'transcript comes back to you, so answer from it directly '
            . 'rather than transcribing again -- and do not reprint the whole '
            . 'transcript in your reply, since the user can already read it '
            . 'in the conversation.';
    }

    #[Override]
    public function getDefinitions(): array
    {
        return [
            "type" => "object",
            "properties" => [
                "file" => [
                    "type" => "string",
                    "description" => "Reference of the recording to "
                        . "transcribe, as listed in the conversation "
                        . "instructions (for example \"aud_9f3ac1b2\").",
                ],
                "language" => [
                    "type" => "string",
                    "description" => "ISO-639-1 code of the spoken language, "
                        . "when it is known. Omit to let the model detect it.",
                ],
            ],
            "required" => ["file"]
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
        $granted = $this->grantedModels($workspace);

        if ($granted === []) {
            throw new CallException(
                'No transcription models are available on this plan.'
            );
        }

        $ref = isset($params['file']) && is_string($params['file'])
            ? $params['file']
            : '';

        $file = $ref !== ''
            ? $this->catalogue->resolve($conversation, $ref)
            : null;

        // Falling back to the only candidate rather than failing: a model
        // that names it loosely, or not at all, still means the one recording
        // in front of it.
        if (!$file) {
            $audible = $this->catalogue->audible($conversation);

            if (count($audible) !== 1) {
                throw new CallException(
                    $audible === []
                        ? 'There is no audio or video attached to this '
                        . 'conversation. Ask the user to attach the recording.'
                        : 'That does not name one of the attached recordings. '
                        . 'Ask the user which one they mean.'
                );
            }

            $file = reset($audible)->file;
        }

        $cmd = new GenerateTranscriptionCommand(
            $workspace,
            $user,
            $this->upload($file),
            $this->preferred($granted)
        );

        if (isset($params['language']) && is_string($params['language'])) {
            $cmd->param('language', $params['language']);
        }

        try {
            /** @var TranscriptionEntity */
            $transcription = $this->dispatcher->dispatch($cmd);
        } catch (Throwable $th) {
            throw new CallException($th->getMessage(), previous: $th);
        }

        // The cost is already calculated in the command
        $cost = new CreditCount(0);

        return new CallResponse(
            MediaResult::forTranscription(
                $transcription,
                self::MAX_TRANSCRIPT_CHARS
            ),
            $cost,
            $transcription
        );
    }
}
