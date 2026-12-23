<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools;

use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Parts\ToolPart;
use Easy\Container\Attributes\Inject;
use Locale;
use Override;
use Symfony\Component\Intl\Languages;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Lets the model pause a turn to ask the user structured clarifying questions.
 *
 * Unlike every other tool, this one is never executed here: the agent loop
 * recognises InteractiveToolInterface, yields the call and ends the turn. The
 * user's picks come back as the call's result and resume generation.
 */
class AskQuestions extends AbstractTool implements InteractiveToolInterface
{
    public const LOOKUP_KEY = 'ask_questions';

    public function __construct(
        #[Inject('option.features.tools.ask_questions.is_enabled')]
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
        return 'Pauses the reply to ask the user one to five clarifying
        questions (up to twelve for the launch questions of a process)
        (multiple-choice or open-ended free-text), then resumes once
        they answer. Use it only when the request is genuinely ambiguous and the
        answer would differ materially depending on how the ambiguity resolves —
        never to be polite and never when the request is already specific enough
        to act on. For open-ended questions (names, emails, dates, budgets,
        briefs), pass options=[] with allow_other=true instead of inventing a
        dummy placeholder option.';
    }

    #[Override]
    public function getDefinitions(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'preamble' => [
                    'type' => 'string',
                    'description' => 'One short sentence shown above the '
                        . 'questions, saying concretely what the answers will shape (which deliverable, '
                        . 'which choice), never a generic « to launch it » or « to continue ». Optional.',
                ],
                // Ceiling, not a target: two or three, five at most; twelve only for a
                // process's own launch questions, each asked as written, never merged.
                // Note these providers do not enforce the schema strictly, so
                // this bounds intent rather than input — the card and the
                // resume path handle any count.
                'questions' => [
                    'type' => 'array',
                    'minItems' => 1,
                    'maxItems' => 12,
                    'description' => 'The questions, in the order shown, at most five, as few as possible. '
                        . 'Except a process\'s unanswered launch questions: all of them (up to twelve), '
                        . 'one question each, with the label and options the process gives.',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'id' => [
                                'type' => 'string',
                                'description' => 'Short stable identifier for '
                                    . 'this question, e.g. "genre". Unique '
                                    . 'within the call.',
                            ],
                            'question' => [
                                'type' => 'string',
                                'description' => 'A full question ending with a question mark, in the '
                                    . 'language of the conversation; a process\'s launch question keeps its '
                                    . 'label. Never add the expected format, such as « (YYYY-MM-DD) ».',
                            ],
                            'multiple' => [
                                'type' => 'boolean',
                                'description' => 'True if the user may pick '
                                    . 'more than one answer, because the '
                                    . 'options genuinely combine. False when '
                                    . 'the options are mutually exclusive.',
                            ],
                            'allow_other' => [
                                'type' => 'boolean',
                                'description' => 'True to offer a free-form '
                                    . '"Something else" answer alongside the '
                                    . 'options. False only when the options '
                                    . 'are genuinely exhaustive.',
                            ],
                            'type' => [
                                'type' => 'string',
                                'enum' => ['text', 'date'],
                                'description' => '"date" when the answer is a calendar day: the person picks it '
                                    . 'in a calendar (options=[], allow_other=true) and you receive YYYY-MM-DD. '
                                    . 'Otherwise "text" or nothing.',
                            ],
                            'options' => [
                                'type' => 'array',
                                'minItems' => 0,
                                'maxItems' => 6,
                                'description' => 'Concrete choices (2 to 6) for multiple-choice questions, or an empty array [] with allow_other=true for open-ended free-text questions (never invent a dummy option like "Type below").',
                                'items' => [
                                    'type' => 'object',
                                    'properties' => [
                                        'label' => [
                                            'type' => 'string',
                                            'description' => 'The answer, kept '
                                                . 'to a few words.',
                                        ],
                                        'description' => [
                                            'type' => 'string',
                                            'description' => 'One short line '
                                                . 'under the label spelling '
                                                . 'out what picking it means. '
                                                . 'Include it whenever it adds '
                                                . 'real information.',
                                        ],
                                        // e16: the person decides faster when the agent says which it would pick.
                                        'recommended' => [
                                            'type' => 'boolean',
                                            'description' => 'True on the one option you would pick yourself, '
                                                . 'when you have a reason to prefer it (say why in its '
                                                . 'description). At most one per question.',
                                        ],
                                    ],
                                    'required' => ['label'],
                                ],
                            ],
                        ],
                        'required' => [
                            'id',
                            'question',
                            'multiple',
                            'allow_other',
                            'options',
                        ],
                    ],
                ],
            ],
            'required' => ['questions'],
        ];
    }

    #[Override]
    public function getSystemInstructions(
        ?MessageEntity $message = null
    ): ?string
    {
        $language = self::resolveLanguageName($message);
        $langRule = $language !== null
            ? "LANGUAGE: Default to {$language} (the user's selected interface language) unless the user clearly writes in another language. Every word you write — including the short intro sentence before calling ask_questions, the preamble, every question, and every option — MUST be in that language (never slip into English when the user's language is {$language})."
            : "LANGUAGE: Write the intro sentence, preamble, every question, and every option in the language of the conversation.";

        return <<<TXT
        CLARIFYING QUESTIONS: You can pause your reply to ask the user
        clarifying questions, and continue once they have answered.

        {$langRule}

        Ask only when the request is genuinely ambiguous and your answer would
        be materially different depending on how the ambiguity resolves. If you
        could write a good answer by making one obvious assumption, make the
        assumption and answer. Most requests need no questions at all. Never ask
        to be polite, never ask to confirm something you already know, and never
        ask more than once in a turn.

        Ask at most five questions in one call. Two or three is typical, and
        one is often enough. Each question must change what you would write;
        drop any whose answer you could reasonably guess.

        Exception: the launch questions of a process are its form. Ask every
        one still unanswered (up to twelve) in one call, each as its own
        question with the label, type and options the process gives. Never
        merge two into one, never fill one yourself (not even a date), and
        never invent options for a free-text one.

        You may ask again in a later turn, but only when the user's answers
        opened something genuinely new that you could not have asked about
        before. Never re-ask a question they already answered, never re-ask one
        they skipped, and never open a second round merely because you have
        more you would like to know. If a request needs more clarifying than
        one round can carry, answer with what you have and say in one short
        clause what you assumed — the user can correct you, and one good answer
        to correct beats a long interrogation.

        Two rounds in a row without producing any answer is a failure. If you
        have already asked once in this conversation, strongly prefer
        answering.

        Write a short, warm sentence in the user's language before the call —
        say what you are about to do and that you need a detail or two first.
        Do not list the questions there; the user sees them in their own panel.
        Never call call_agent in the same turn as ask_questions: either ask the
        user first, or hand off to the Agent.

        For each question:

        - Set "multiple" to true only when the answers genuinely combine, such
          as genres, features or topics to include. Set it to false when the
          options are mutually exclusive, such as tone, length, format or
          audience.
        - Set "allow_other" to true unless your options are genuinely
          exhaustive. It gives the user a free-form answer.
        - For categorical questions, give two to six concrete, clearly different
          options ("Yes / No / Maybe" is not a useful question). For open-ended
          questions that expect a specific value (a client name, contact, URL,
          date, or free-form brief), pass "options": [] and "allow_other": true
          so the user gets a direct text field — never invent a dummy option
          telling them to type in "Other". When that value is a day, also set
          "type" to "date": the field becomes a calendar, so never write the
          expected format in the question.
        - Give an option a "description" whenever a short line adds real
          information — what picking it would mean for the result. A label like
          "Drama" explains itself and can go without; anything a user could
          misread must have one. Prefer having descriptions over not.

        The user may skip any question, or decline them all. When that happens,
        do not ask again and do not complain: pick the most reasonable
        assumption, say what you assumed in one short clause, and answer.

        Once the answers arrive, answer the original request directly. Do not
        thank the user for answering and do not recap what they picked.
        TXT;
    }

    private static function resolveLanguageName(?MessageEntity $message): ?string
    {
        $code = $message?->getUser()?->getLanguage()?->value
            ?? $message?->getConversation()?->getUser()?->getLanguage()?->value;
        if (!is_string($code) || $code === '') {
            return null;
        }
        $primary = Locale::getPrimaryLanguage($code);
        if (!$primary || !Languages::exists($primary)) {
            return null;
        }

        return Languages::getName($primary, 'en');
    }

    /**
     * Keeps only answers to questions actually asked, and normalises each into
     * the shape the model is told to expect. A client that invents a question
     * id, or omits one, must not change what the model reads.
     */
    #[Override]
    public function normalizeAnswer(
        ConversationEntity $conversation,
        ToolPart $call,
        array $answers,
    ): array {
        $questions = [];
        foreach ($call->params['questions'] ?? [] as $question) {
            if (isset($question['id'])) {
                $questions[(string) $question['id']] = $question;
            }
        }

        $submitted = [];
        foreach ($answers['answers'] ?? [] as $answer) {
            if (isset($answer['id'])) {
                $submitted[(string) $answer['id']] = $answer;
            }
        }

        $normalized = [];
        foreach ($questions as $id => $question) {
            $answer = $submitted[$id] ?? null;
            $selected = array_values(array_filter(
                array_map('strval', (array) ($answer['selected'] ?? [])),
                fn(string $v) => $v !== ''
            ));

            $other = isset($answer['other']) && $answer['other'] !== ''
                ? (string) $answer['other']
                : null;

            $normalized[] = [
                'id' => $id,
                'question' => (string) ($question['question'] ?? ''),
                'selected' => $selected,
                'other' => $other,

                // An unanswered question is a skipped one -- the model is told
                // to assume rather than ask it again.
                'skipped' => !$selected && $other === null,
            ];
        }

        return [
            'answers' => $normalized,
            'declined' => (bool) ($answers['declined'] ?? false),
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
        // about rather than silently answering on the user's behalf.
        throw new CallException(
            self::LOOKUP_KEY . ' is resolved by the user and must not be '
                . 'called by the agent loop.'
        );
    }
}
