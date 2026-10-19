<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools;

use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Parts\ToolPart;
use Ai\Infrastructure\Services\Tools\Media\VoiceCatalogue;
use Easy\Container\Attributes\Inject;
use Override;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Hands the choice of voice to the user, with something to listen to.
 *
 * A voice is the one thing in this product that cannot be described. "Emma
 * (female, middle-aged)" tells nobody whether Emma sounds right, so a model
 * that answers "what other voices do you have?" in prose is answering a
 * question the user cannot act on -- and every wrong guess costs a generation.
 * The card plays the samples instead, and what comes back is a voice the user
 * has actually heard.
 *
 * Like {@see AskQuestions}, this is resolved by the user: the agent loop yields
 * the call and ends the turn rather than executing it.
 */
class PickVoice extends AbstractTool implements InteractiveToolInterface
{
    public const LOOKUP_KEY = 'pick_voice';

    public function __construct(
        private VoiceCatalogue $voices,

        #[Inject('option.features.tools.generate_media.is_enabled')]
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
        return 'Shows the user a list of voices they can play and choose from,
        then continues once they pick one. Use it when the user asks what
        voices are available, rejects a voice, or wants a voice you cannot
        confidently choose for them -- a particular language, accent or
        character. Never answer a question about available voices by listing
        them in prose: the user cannot hear prose. Narrow the list with the
        filters so what they see is worth playing.';
    }

    #[Override]
    public function getSystemInstructions(
        ?MessageEntity $message = null
    ): ?string {
        return <<<TXT
        CHOOSING A VOICE: You can show the user a playable list of voices and
        continue once they have picked one.

        Use it when the choice is genuinely theirs: they asked what voices
        there are, they disliked the one you used, or they want a language,
        accent or character you cannot pick for them. Do not use it for a plain
        "read this aloud" -- read it in a suitable voice and let them ask for
        another. Never list voices in prose instead of opening the picker; a
        written list of names tells the user nothing about how any of them
        sound.

        Always set "language" to the language of the text being read, as a
        locale like "tr-TR" or "en-GB". It is the filter that matters most and
        the one you are most likely to leave out: a voice that does not speak
        the language will mispronounce every word of it, and the voices listed
        in your instructions do not all say which languages they cover.

        Set the other filters only where you actually have a preference from
        the conversation. Filtering to nothing shows the user an empty list, so
        prefer one or two filters over four.

        Say nothing before the call. The card carries its own line -- that is
        what "reason" is for -- so a sentence out here only repeats it, and in
        practice arrives after the user has already chosen, announcing a list
        they are looking at. Put the line in "reason" and call the tool.

        Once a voice comes back, use it immediately. If there is text waiting
        to be read, read it in that voice now. If the user only asked what
        voices were available, there is nothing to read yet: say in one line
        that the voice is set and ask what they would like read in it.

        Either way, do not ask the user to confirm the choice they just made,
        and do not say you are about to show them some voices -- they have
        already seen them and chosen.
        TXT;
    }

    #[Override]
    public function getDefinitions(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'language' => [
                    'type' => 'string',
                    'description' => 'The language the voice must speak, as a '
                        . 'locale such as "tr-TR", "en-GB" or "es-MX". Set it '
                        . 'to the language of the text being read.',
                ],
                'gender' => [
                    'type' => 'string',
                    'enum' => ['male', 'female', 'neutral'],
                    'description' => 'Only when the user asked for one.',
                ],
                'age' => [
                    'type' => 'string',
                    'enum' => ['young', 'middle-aged', 'old'],
                    'description' => 'Only when the user asked for one.',
                ],
                'query' => [
                    'type' => 'string',
                    'description' => 'Free text to match against voice names, '
                        . 'for when the user named a voice or a style. Leave '
                        . 'it out unless they did.',
                ],
                'reason' => [
                    'type' => 'string',
                    'description' => 'One short line shown above the list '
                        . 'saying what is being offered and why, in the '
                        . 'language of the conversation. For example "Voices '
                        . 'that speak Turkish -- have a listen."',
                ],
            ],
            'required' => [],
        ];
    }

    /**
     * What the user picked, checked against what was offered.
     *
     * The client posts a whole voice id. It is honoured only if the workspace
     * may actually use that voice -- {@see VoiceCatalogue::find()} applies the
     * same access, status and plan checks the picker was built from -- so a
     * posted id cannot reach a voice this plan does not grant.
     */
    #[Override]
    public function normalizeAnswer(
        ConversationEntity $conversation,
        ToolPart $call,
        array $answers,
    ): array {
        $id = $answers['voice'] ?? null;

        if (($answers['declined'] ?? false) || !is_string($id) || $id === '') {
            return ['declined' => true];
        }

        $voice = $this->voices->find(
            $conversation->getUser(),
            $conversation->getWorkspace(),
            $id
        );

        // Declining and picking something out of reach read the same to the
        // model, and should: in both cases nothing was chosen.
        if (!$voice) {
            return ['declined' => true];
        }

        // The whole id rather than the short reference: the voice the user
        // picked is very often not one of the twelve in the instructions, and
        // only the id reaches those.
        return [
            'declined' => false,
            'voice' => $voice->getId()->getValue()->toString(),
            'name' => $voice->getName()->value,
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
        // The user answers this one. Reaching here means an agent loop failed
        // to honour InteractiveToolInterface, which is a bug worth shouting
        // about rather than silently choosing on the user's behalf.
        throw new CallException(
            self::LOOKUP_KEY . ' is resolved by the user and must not be '
                . 'called by the agent loop.'
        );
    }
}
