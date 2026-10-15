<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools;

use Ai\Application\Commands\GenerateSpeechCommand;
use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\Entities\SpeechEntity;
use Ai\Infrastructure\Services\Tools\Media\MediaResult;
use Ai\Infrastructure\Services\Tools\Media\VoiceCatalogue;
use Billing\Domain\ValueObjects\CreditCount;
use Easy\Container\Attributes\Inject;
use Override;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Reads text aloud, in one of the workspace's voices.
 *
 * Does not extend AbstractMediaTool: it has no model enum of its own and no
 * reference media. What it picks is a voice, and a voice is not a model -- it
 * carries one. VoiceCatalogue does for voices what the media catalogue does
 * for images, and that is the whole of what this shares with its siblings.
 */
class GenerateSpeech extends AbstractTool implements ToolInterface
{
    /** The tool the model calls. Gated by `generate_media`, like its siblings. */
    public const LOOKUP_KEY = 'generate_speech';

    /**
     * Long enough for a script, short of a whole article. Providers charge by
     * the character and reject the rest, so a cap here fails clearly instead
     * of expensively.
     */
    private const MAX_CHARS = 5000;

    public function __construct(
        private Dispatcher $dispatcher,
        private VoiceCatalogue $voices,

        #[Inject('option.features.tools.generate_media.is_enabled')]
        private ?bool $isEnabled = null,
        private ?\Ai\Infrastructure\Services\Tools\Media\MediaApproval $approval = null,
    ) {}

    #[Override]
    public function isEnabled(): bool
    {
        return (bool) $this->isEnabled;
    }

    #[Override]
    public function getDescription(): string
    {
        return 'Reads text aloud in a chosen voice and puts the audio in the
        conversation. Use it when the user asks for a voice-over, narration, an
        audio version of something, or to hear something spoken. The text is
        read exactly as given, so send the words to be spoken and nothing
        else -- no stage directions, no markdown, no commentary.';
    }

    #[Override]
    public function getSystemInstructions(
        ?MessageEntity $message = null
    ): ?string {
        if (!$message) {
            return null;
        }

        $conversation = $message->getConversation();

        $catalogue = $this->voices->render(
            $conversation->getUser(),
            $conversation->getWorkspace()
        );

        if (!$catalogue) {
            return null;
        }

        return "VOICE-OVER\n\n" . $catalogue . "\n\n"
            . 'Pass the reference of the voice that suits what is being read. '
            . 'Omit it and the first is used. The text is spoken verbatim: '
            . 'send only the words, never markdown, headings or notes about '
            . 'how to read them.';
    }

    #[Override]
    public function getDefinitions(): array
    {
        return [
            "type" => "object",
            "properties" => [
                "text" => [
                    "type" => "string",
                    "description" => "The words to speak, exactly as they "
                        . "should be read aloud. No markdown and no stage "
                        . "directions -- everything sent here is spoken."
                ],
                "voice" => [
                    "type" => "string",
                    "description" => "Reference of the voice to use, as "
                        . "listed in the conversation instructions (for "
                        . "example \"voice_9f3ac1b2\"). Omit for the default.",
                ],
                "confirmed" => \Ai\Infrastructure\Services\Tools\Media\MediaApproval::definition(),
            ],
            "required" => ["text"]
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
        $text = trim((string) ($params['text'] ?? ''));

        if ($text === '') {
            throw new CallException('There is nothing to read aloud.');
        }

        if (mb_strlen($text) > self::MAX_CHARS) {
            throw new CallException(
                'That is too long to read in one go (over '
                . self::MAX_CHARS . ' characters). Offer to read a section of '
                . 'it instead, and ask which.'
            );
        }

        $voice = $this->voices->resolve(
            $user,
            $workspace,
            isset($params['voice']) && is_string($params['voice'])
                ? $params['voice']
                : null
        );

        if (!$voice) {
            throw new CallException(
                'No voices are available on this plan.'
            );
        }

        // For a page, the price first above the threshold (e12): the voice's model, per character.
        $ask = $this->approval?->ask($conversation, $this->approval->price($voice->getModel()->value, mb_strlen($text)), $params, 'voice-over');
        if ($ask !== null) {
            return $ask;
        }

        $cmd = new GenerateSpeechCommand($workspace, $user, $voice);
        $cmd->param('prompt', $text);

        try {
            /** @var SpeechEntity */
            $speech = $this->dispatcher->dispatch($cmd);
        } catch (Throwable $th) {
            throw new CallException($th->getMessage(), previous: $th);
        }

        // The cost is already calculated in the command
        $cost = new CreditCount(0);

        return new CallResponse(
            MediaResult::forSpeech($speech, $voice),
            $cost,
            $speech
        );
    }
}
