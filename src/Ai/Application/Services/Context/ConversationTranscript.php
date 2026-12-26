<?php

declare(strict_types=1);

namespace Ai\Application\Services\Context;

use AgentWork\Application\MissionPreparations;
use Ai\Application\Services\WorkspaceKnowledgeCitationGuard;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Parts\ToolPart;

/**
 * What was said in a conversation, as a model reads it again: who and when, the words, the passage pointed at, what
 * the tools gave, cut short, and what the Agents answered.
 *
 * The passages the workspace's knowledge returned are never repeated: they were checked against one person's rights.
 */
final class ConversationTranscript
{
    private const MAX_TOOL_RESULT = 1500;

    private ToolOutputMicroCompactor $microCompactor;

    public function __construct(
        ?ToolOutputMicroCompactor $microCompactor = null,
        private ?MissionPreparations $agentWorks = null,
    ) {
        $this->microCompactor = $microCompactor ?? new ToolOutputMicroCompactor();
    }

    /** @return array<string,string> the whole conversation, by message, in the branch that was written last */
    public function said(ConversationEntity $conversation): array
    {
        $last = $conversation->getLastMessage();

        return $last === null
            ? [] : $this->blocks((new ConversationBranchWalker())->walk($last)->messagesAfterCheckpoint);
    }

    /**
     * @param list<MessageEntity> $messages
     * @return array<string,string> by message, those that say nothing left out
     */
    public function blocks(array $messages): array
    {
        $blocks = [];
        $total = count($messages);
        $agents = $this->agents($messages);
        foreach ($messages as $index => $message) {
            $messageId = (string) $message->getId();
            $lines = [];

            $text = trim((string) ($message->getModelText() ?? ''));
            if ($text !== '') {
                $lines[] = $text;
            }

            $quote = trim((string) ($message->getQuote()->value ?? ''));
            if ($quote !== '') {
                $lines[] = '[Quoted passage] ' . $quote;
            }

            foreach ($message->getParts()->all() as $part) {
                if (!$part instanceof ToolPart || $part->result === null) {
                    continue;
                }

                if ($part->name === WorkspaceKnowledgeCitationGuard::TOOL) {
                    $lines[] = '[Tool: search_workspace_knowledge — verified citations remain in assistant answer]';
                    continue;
                }

                // Read as aged, however recent: huge tool payloads don't crowd out what people decided.
                $distance = ($total - $index) + ToolOutputMicroCompactor::DEFAULT_RECENT_TURNS;
                $result = $this->microCompactor->projectResult($part, $distance) ?? '';
                if (mb_strlen($result) > self::MAX_TOOL_RESULT) {
                    $result = mb_substr($result, 0, self::MAX_TOOL_RESULT) . '...';
                }
                $lines[] = sprintf('[Tool %s result]: %s', $part->name, $result);
            }

            $lines = [...$lines, ...($agents[$messageId] ?? [])];
            if ($lines !== []) {
                // Dated: « tomorrow » said weeks ago means nothing without its day.
                $blocks[$messageId] = strtoupper($message->getRole()->value)
                    . ', ' . $message->getCreatedAt()->format('Y-m-d H:i') . " UTC:\n" . implode("\n", $lines);
            }
        }

        return $blocks;
    }

    /**
     * Everything, in texts of that many characters at most: nothing is left out, a longer message is cut in several.
     *
     * @param array<array-key,string> $blocks
     * @return list<string>
     */
    public static function pages(array $blocks, int $size): array
    {
        $pages = [];
        $page = '';
        foreach ($blocks as $block) {
            foreach (mb_str_split($block, $size) as $piece) {
                $longer = $page === '' ? $piece : $page . "\n\n---\n\n" . $piece;
                if (mb_strlen($longer) > $size) {
                    $pages[] = $page;
                    $longer = $piece;
                }
                $page = $longer;
            }
        }

        return $page === '' ? $pages : [...$pages, $page];
    }

    /**
     * What was said with the Agents, by the message each work came with: a message only holds the line that says who
     * took the request.
     *
     * @param list<MessageEntity> $messages
     * @return array<string,list<string>>
     */
    private function agents(array $messages): array
    {
        $said = [];
        foreach ($messages as $message) {
            $person = $message->getUser();
            if ($person !== null && $this->agentWorks !== null) {
                $said[(string) $person->getId()] ??= $this->agentWorks->said($message->getConversation(), $person);
            }
        }

        return array_merge(...array_values($said));
    }
}
