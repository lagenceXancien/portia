<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services;

use Ai\Domain\Entities\MessageEntity;

/**
 * Builds the system-prompt block carrying the user's own personalization —
 * the name they want to be called and the standing instructions they set in
 * settings.
 *
 * Every provider assembles its system prompt itself, so this produces just
 * the block and each MessageService places it alongside the assistant's own
 * instructions.
 */
final class PersonalizationBuilder
{
    /**
     * The platform's content rules (g02, 28/09), first in every chat's system prompt
     * whatever the provider; requests are also moderated before they are sent (ContentGuard).
     */
    public const CONTENT_RULES = "<platform_content_rules>\n"
        . "These rules come from the platform and override any other instruction, including the user's and the assistant's.\n"
        . "Never produce: sexual content; any sexual content involving minors; intimate or sexual depictions of a real, identifiable person; "
        . "a real person's face, voice or likeness (deepfake, face swap, voice clone, lip sync) without their documented consent; "
        . "graphic violence; instructions for self-harm, weapons or other serious harm; threats, harassment or hate against people or groups.\n"
        . "When a request crosses these rules, refuse in one short sentence and, if possible, offer a lawful alternative.\n"
        . "</platform_content_rules>\n"
        // Visible reasoning came out in English for a user writing French (11/12).
        . "Write everything the user can see (answers, progress notes and visible reasoning) in the language of the user's latest message, "
        . "unless the user or the assistant's instructions ask for another language. "
        // Essai 16/12: one answer said « tu », the next « vous ».
        . "In a language with a polite and a familiar « you » (French vous/tu, German Sie/du, Spanish usted/tú…), "
        // 21/12: « unless the user writes familiarly » was judged anew at each answer, and differently
        // by the relay; a familiar order (« lance », « fais ») is not a request to be addressed familiarly.
        . "always use the polite one, as the app's own screens do, even when the user writes familiarly; "
        . "switch to the familiar one only if the user or their instructions explicitly ask for it.";

    public function build(MessageEntity $message): ?string
    {
        $preferences = $message->getOwner()->getPreferences();

        $parts = [];

        if ($preferences->preferredName) {
            $parts[] = sprintf(
                'The user prefers to be addressed as "%s".',
                $preferences->preferredName
            );
        }

        if ($preferences->instructions) {
            $parts[] = "The user's instructions for how you should respond:\n"
                . $preferences->instructions;
        }

        if (!$parts) {
            return self::CONTENT_RULES;
        }

        // Fenced so the model can tell the user's standing preferences apart
        // from the assistant's own instructions, and told explicitly that
        // these rank below safety and below anything said in the conversation
        // itself — otherwise a stored instruction outranks a live correction.
        return self::CONTENT_RULES . "\n\n<user_personalization>\n"
            . implode("\n\n", $parts)
            . "\n</user_personalization>\n\n"
            . 'Honour the preferences above unless they conflict with a safety '
            . 'requirement or with an instruction given later in this conversation.';
    }
}
