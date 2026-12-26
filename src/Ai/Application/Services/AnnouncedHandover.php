<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Parts\ToolPart;

/**
 * t26 (02/10): the chat wrote « Je confie la réalisation de ce film court au Studio vidéo, il s'en occupe
 * dès maintenant » without calling call_agent, and nothing was started. This reads a chat answer for such
 * an announcement: one sentence that says a named Agent is taking the work, not a question or an offer. It only
 * decides whether to show the button that hands the work over: the person starts it.
 * « Je lance une recherche » names no Agent: the chat is doing it itself.
 */
final class AnnouncedHandover
{
    // A launch in the first person only: « le Studio vidéo s'en occupe toujours » answers about a work already running.
    private const ANNOUNCE = '/\bje\s+(?:\S+\s+){0,3}?(confie|transmets|lance|passe\s+la\s+main)\b|\bI(?:[’\']m|\s+am|[’\']ll|\s+will)\s+(?:now\s+)?(hand|handing|pass|passing)\b/iu';

    // Launching a workspace process (« Je lance le processus « Introduction d'un nouveau prospect » »)
    // is handled by the workflow tool, not an uncalled Agent handover whose name happens to appear in the title.
    private const PROCESS_LAUNCH = '/\b(?:le|ce|un)\s+processus\b|\b(?:the|this|a)\s+process\b/iu';

    /**
     * @param list<array{id:string,name:string}> $agents the Agents the chat could hand work to
     * @return string|null the announced Agent's id, or null when no sentence hands the work to one
     */
    public static function agentFor(string $text, array $agents): ?string
    {
        foreach (preg_split('/(?<=[.!?…])\s+/u', trim($text)) ?: [] as $sentence) {
            // « Voulez-vous que je le confie au Studio vidéo ? » is an offer, not a launch.
            if (str_ends_with(rtrim($sentence), '?') || !preg_match(self::ANNOUNCE, $sentence) || preg_match(self::PROCESS_LAUNCH, $sentence)) { continue; }
            $named = array_values(array_filter($agents, fn ($a) => trim($a['name']) !== '' && mb_stripos($sentence, $a['name']) !== false));
            // The longest name wins when one contains another (« Studio » and « Studio vidéo »).
            usort($named, fn ($a, $b) => mb_strlen($b['name']) <=> mb_strlen($a['name']));
            if ($named !== [] && (count($named) === 1 || mb_stripos($named[0]['name'], $named[1]['name']) !== false)) { return $named[0]['id']; }
        }
        return null;
    }

    /**
     * What the person asks with a message. A click on the button above says « Yes, hand it to Portia »: the request is
     * the one they had written, with its files, its limit and its settings.
     */
    public static function request(MessageEntity $message): MessageEntity
    {
        $asked = $message->getPersonMessage();
        $before = $asked->getParent();
        foreach ($before?->getParts()->all() ?? [] as $part) {
            $isOffer = $part instanceof ToolPart && $part->name === 'suggest_follow_ups';
            foreach ($isOffer ? json_decode((string) $part->result, true)['items'] ?? [] : [] as $item) {
                if (isset($item['agent_id']) && ($item['label'] ?? null) === trim((string) $asked->getText())) {
                    return self::request($before);
                }
            }
        }

        return $asked;
    }
}
