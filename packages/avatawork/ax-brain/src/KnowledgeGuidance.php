<?php

declare(strict_types=1);

namespace Avatawork\AxBrain;

use Ai\Domain\Entities\MessageEntity;
use Ai\Infrastructure\Services\Tools\DynamicToolProviderInterface;
use Ai\Infrastructure\Services\Tools\ToolInstructionsProviderInterface;
use Ai\Infrastructure\Services\Tools\ToolInterface;
use Closure;
use Override;
use Throwable;

/**
 * What the model is told when AX BRAIN is *not* available to the person.
 *
 * When knowledge is not ready the search tool is simply absent, so the only
 * "connect something" guidance the model ever saw came from the connected
 * tools prompt — and it sent people wanting SharePoint documents to
 * « Outils connectés », a screen that connects mailboxes and gives no
 * SharePoint access at all. This names the real next step instead.
 */
final readonly class KnowledgeGuidance implements DynamicToolProviderInterface, ToolInstructionsProviderInterface
{
    /**
     * The availability service is final, so callers hand over its status()
     * as a closure and tests hand over a stub.
     *
     * @param Closure(\User\Domain\Entities\UserEntity, \Workspace\Domain\Entities\WorkspaceEntity): array{status:string,reason:string} $status
     */
    public function __construct(private Closure $status, private ?Closure $titles = null)
    {
    }

    /**
     * Ready: the documents whose titles share the question's words. Some
     * questions sound general (« sur quoi s'appuyer pour choisir un
     * influenceur ? ») and the model answered from culture although the
     * agency has a procedure for it (q22, 02/10). Titles only of documents
     * this person may open; nothing is searched here.
     */
    private function hint(MessageEntity $message, \User\Domain\Entities\UserEntity $user): ?string
    {
        if ($this->titles === null) {
            return null;
        }
        $words = self::words((string) $message->getContent()->value);
        $scores = [];
        foreach (($this->titles)($user, $message->getConversation()->getWorkspace()) as $title) {
            $shared = count($words) < 2 ? 0 : count(array_intersect_key($words, self::words($title)));
            if ($shared >= 2) {
                $scores[$title] = $shared;
            }
        }
        if ($scores === []) {
            // q29, 02/10: a question on how work is done, answered from general
            // practice as if it were the organization's rule.
            return 'WORKSPACE KNOWLEDGE: for a question on how work is done here (a method, a format, a duration, '
                . 'the steps of a task), search the workspace documents first. If you answer without them, start by '
                . 'saying in a few words that this is general practice, not this organization\'s own rule.';
        }
        arsort($scores);
        $names = array_map(static fn (string $title): string => '« ' . $title . ' »', array_slice(array_keys($scores), 0, 3));

        return 'WORKSPACE KNOWLEDGE: this workspace holds documents whose titles match this question: '
            . implode(', ', $names) . '. Search the workspace documents before answering, even if the question sounds '
            . 'general: the organization may have its own way of doing it.';
    }

    /** @return array<string,true> distinctive words: no accents, 4 letters or more, no common words */
    private static function words(string $text): array
    {
        $text = mb_strtolower(strtr($text, ['é' => 'e', 'è' => 'e', 'ê' => 'e', 'à' => 'a', 'â' => 'a', 'ç' => 'c', 'ô' => 'o', 'î' => 'i', 'ï' => 'i', 'û' => 'u', 'ù' => 'u', 'É' => 'e']));
        $stop = ['pour', 'dans', 'avec', 'quel', 'quels', 'quelle', 'quelles', 'comment', 'faut', 'faire', 'doit', 'dois',
            'sont', 'est-ce', 'cette', 'notre', 'votre', 'nous', 'vous', 'leur', 'leurs', 'plus', 'tout', 'tous', 'entre',
            'sans', 'selon', 'encore', 'procedure', 'agence', 'what', 'which', 'with', 'from', 'that', 'this', 'have'];
        $words = [];
        foreach (preg_split('/[^a-z0-9]+/', $text) ?: [] as $word) {
            if (strlen($word) >= 4 && !in_array($word, $stop, true) && !ctype_digit($word)) {
                $words[$word] = true;
            }
        }

        return $words;
    }

    #[Override]
    public function getToolsForMessage(MessageEntity $message): iterable
    {
        return [];
    }

    #[Override]
    public function find(string $key): ?ToolInterface
    {
        return null;
    }

    #[Override]
    public function owns(string $key): bool
    {
        return false;
    }

    #[Override]
    public function instructionsFor(MessageEntity $message): ?string
    {
        $conversation = $message->getConversation();
        $user = $message->getUser();
        if ($user === null || $conversation->isTemporary()) {
            return null;
        }

        try {
            $status = ($this->status)($user, $conversation->getWorkspace());
        } catch (Throwable) {
            return null;
        }
        if ($status['status'] === 'ready') {
            try {
                return $this->hint($message, $user);
            } catch (Throwable) {
                return null;
            }
        }
        // A personal workspace has no shared documents: nothing to explain.
        if ($status['status'] === 'forbidden'
            || $status['reason'] === 'PERSONAL_WORKSPACE_KNOWLEDGE_NOT_AVAILABLE') {
            return null;
        }

        // The buttons as the person sees them, in their language, where they
        // really are: the bar above the message box and the Sources page.
        $label = static fn (string $text): string => function_exists('__') ? __($text) : $text;
        $sources = function_exists('p__') ? p__('nav', 'Sources') : 'Sources';
        $step = match ($status['reason']) {
            'MICROSOFT_LINK_REQUIRED' => 'link their own Microsoft work account with the button « '
                . $label('Link my Microsoft account') . ' » shown just above the message box, or on '
                . 'the « ' . $sources . ' » page',
            'MICROSOFT_RECONNECT_REQUIRED' => 'renew their Microsoft connection with the button « '
                . $label('Renew my Microsoft connection') . ' » shown just above the message box, or '
                . 'on the « ' . $sources . ' » page',
            'KNOWLEDGE_SOURCE_ACCESS_REQUIRED' => 'ask the workspace owner to check the selected '
                . 'sources and their SharePoint rights',
            'KNOWLEDGE_PREPARING', 'SHAREPOINT_ACCESS_CHECK_IN_PROGRESS' => 'wait: the documents '
                . 'or their access rights are still being prepared',
            'MICROSOFT_WORKSPACE_CONNECTION_REQUIRED', 'KNOWLEDGE_SOURCE_REQUIRED',
            'WORKSPACE_KNOWLEDGE_DISABLED' => 'ask the workspace owner to finish setting up the '
                . 'knowledge from the « ' . $sources . ' » page',
            default => 'ask the workspace owner or the Avatawork administration: nothing on their '
                . 'side can enable it',
        };

        return 'WORKSPACE KNOWLEDGE: the SharePoint documents of this workspace are not searchable '
            . 'for this person right now (' . $status['reason'] . '), so you have no tool for them. '
            . 'If they ask about workspace documents or SharePoint, say so plainly and tell them to '
            . $step . '. Call it the workspace\'s knowledge, never by an internal name. Never send '
            . 'them to « Outils connectés » for this: that screen only '
            . 'connects mailbox-type accounts and gives no access to SharePoint knowledge. '
            // Recette 12/12: asked about a project's documents, the Chat answered with this
            // and wrote « (/app/sources) » to the person.
            . 'This is about the workspace\'s shared knowledge only, not about the documents of a project. '
            . 'Name a page or a button by its label, never by its address.';
    }
}
