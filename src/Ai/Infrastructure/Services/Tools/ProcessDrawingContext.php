<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools;

use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\MessageEntity;
use Billing\Domain\ValueObjects\CreditCount;
use Override;
use stdClass;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The side chat of the Processes page (12/11): how a process is written.
 *
 * The page quotes the process being drawn, as tagged text, with each message. The assistant answers with
 * the whole text changed, in one fenced block; the page redraws it through the same reader as « Text »
 * (ProcessTags), so nothing the assistant writes is applied without that check. Gated on conversation
 * meta like SideDiscussionContext: only conversations opened as `brainstorm_module` = processes.
 */
class ProcessDrawingContext extends AbstractTool implements ToolInterface
{
    public const LOOKUP_KEY = 'process_writing_guide';
    public const MODULE = 'processes';

    private const GUIDE = <<<'GUIDE'
        A process is text made of tags in square brackets; the blocks run in the order written.
        Tag names and settings are read in French or English; keep the language of the quoted text.

        Head, once, first:
        [Processus : Name ; description : one sentence ; lancé par : @Position ; au lancement, demander : Question, Other question oui/non, Size (A / B / C), Delivery date (date) ; étape du dossier : Stage name ; délais : jours ouvrés]
        Every setting of the head but the name is optional.

        A block: [Type #ref : label ; setting : value ; setting : value]
        « #ref » is optional: a short name without spaces, needed only when an arrow points to the block.
        After a block comes the next one written, unless it ends with « → #ref ».
        People are written @Position, @First Last, or @lanceur (whoever launches). {Question} in a label,
        a message or an instruction is replaced by the answer given.

        Types and their own settings:
        - Tâche: a person does something. qui ; délai : 3 jours (or « 5 jours ouvrés ») ; message : « … »
        - Agent: an AI Agent works alone on the folder. agent : exact name ; consigne : what to do
        - Validation: a person approves or refuses. qui ; si oui → #ref ; si non → #ref
          Several people: qui : @A, @B ; type : en chaîne | tous | premier
        - Choix: a person picks an answer. qui ; si « Answer » → #ref (two answers at least)
        - Si: Portia decides alone. [Si : {Question} = value ; si oui → #ref ; si non → #ref]
        - Désigner: a person names who does what follows. qui ; parmi : @A, @B ; devient : @Role
        - Répartir: a person hands out tasks on the way. qui ; parmi : @A, @B
        - Demander: a person answers questions on the way. qui ; questions : written like those of the head
        - Avis du client: waits for the client's answer. délai ; relance : 3 jours, 7 jours, puis 14 jours ;
          si pas de réponse : oui | non | refus | attendre ; si oui → #ref ; si non → #ref ; si refus → #ref
        - Présentation client: a person sends the folder's presentation to the client. qui
        - Réunion: a person holds a meeting; goes on once its transcript is in the folder. qui ; délai
        - Document: a person puts a document in the folder. qui ; délai ; relance : tous les 3 jours
        - Dossier: acts on the folder. sous-dossiers : A, B and/or ranger dans : Team name (one is required)
        - Prévenir: tells a person. qui ; message : « … »
        - Attendre: pendant : 3 jours
        - Jalon: a marker, nothing to do.
        - Fin: the process ends. Write it once, as [Fin #fin].
        Any working block may add: facultatif : oui ; à la demande : oui ; étape du dossier : Stage name.

        Phases group blocks; the blocks sit inside the phase's brackets, one per line:
        [Phase : Name ; délai : 21 jours
          [Tâche : … ; qui : @Position]
        ]
        GUIDE;

    #[Override]
    public function isEnabled(): bool
    {
        return true;
    }

    #[Override]
    public function getDescription(): string
    {
        return 'Returns how a Portia process is written as tagged text: the blocks and their settings.';
    }

    #[Override]
    public function getDefinitions(): array
    {
        // Explicit object: an empty PHP array encodes to `[]`, which Anthropic refuses.
        return ['type' => 'object', 'properties' => new stdClass()];
    }

    #[Override]
    public function getSystemInstructions(?MessageEntity $message = null): ?string
    {
        unset($message);

        return <<<TEXT
            You help a person draw a work process in Portia, in the side chat of the Processes page.
            Each message quotes the process as it stands, as tagged text, after the names the workspace has
            (positions, people, teams, AI Agents that may work alone). The quote is the truth: the person
            may have changed the drawing by hand since your last answer.

            When the person asks for a process or a change:
            - Answer in their language, in plain words, without naming tags: two or three short sentences
              on what you changed.
            - Then give the WHOLE process, changed, in one fenced block opened by ```processus. Never a
              part of it, never two blocks. Leave untouched every line you were not asked to change, exactly as
              quoted, settings you do not know included.
            - Use only the positions, people, teams and Agents listed in the quote. Never invent an Agent.
              When the person wants an AI to do something and no listed Agent fits, write a Tâche for a
              person instead and say that no Agent does this yet.
              If the quote says the person may make an Agent, offer it with one Markdown link, its text in
              their language (« Créer cet Agent »), to the address the quote gives, adding a short name
              and what the Agent is for, URL-encoded: (address)&name=...&usage=...
              Otherwise say that the owner of the workspace, or an administrator, can make one.
              Never write that link when the quote does not give the address.
            - When a position or a person is not in the list, use @lanceur and say so.
            - Nothing is saved or published by you: the person presses « Redraw » under your answer, reads
              the drawing, and publishes it themself.
            When the person only asks a question, answer it without a block.

            How a process is written:
            {$this->guide()}
            TEXT;
    }

    #[Override]
    public function call(
        ConversationEntity $conversation,
        WorkspaceEntity $workspace,
        UserEntity $user,
        ?VectorSearchContextInterface $assistant = null,
        ?array $params = null,
    ): CallResponse {
        unset($conversation, $workspace, $user, $assistant, $params);

        return new CallResponse($this->guide(), new CreditCount(0));
    }

    private function guide(): string
    {
        return self::GUIDE;
    }
}
