<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services;

/**
 * Wraps volatile per-turn context (semantic memory recalls, work-folder
 * query-ranked blocks, live editor document, UTC clock, live Agent work) into
 * a non-persisted `<turn_context>` block attached to the latest user turn.
 *
 * Placing this block at the tail of the prompt rather than inside the top
 * `system` prompt keeps the static system prefix and conversation history
 * byte-identical across turns for Prompt Caching.
 */
final class TurnContextFormatter
{
    /**
     * @param list<string> $dynamicBlocks
     */
    public function format(array $dynamicBlocks): ?string
    {
        $clean = array_values(array_filter(
            array_map('trim', $dynamicBlocks),
            static fn(string $block): bool => $block !== '',
        ));

        if ($clean === []) {
            return null;
        }

        return "<turn_context>\n"
            . "The private context below applies to the current turn only. "
            . "Use it naturally without announcing, repeating, or quoting this wrapper.\n\n"
            . implode("\n\n", $clean)
            . "\n</turn_context>";
    }

    /**
     * @param array<int, array<string, mixed>> $messages
     * @param list<string> $dynamicBlocks
     * @return array<int, array<string, mixed>>
     */
    public function attachToAnthropicMessages(array $messages, array $dynamicBlocks): array
    {
        $formatted = $this->format($dynamicBlocks);
        if ($formatted === null) {
            return $messages;
        }

        for ($i = count($messages) - 1; $i >= 0; $i--) {
            if (($messages[$i]['role'] ?? null) !== 'user') {
                continue;
            }

            $content = $messages[$i]['content'] ?? [];
            if (is_string($content)) {
                $messages[$i]['content'] = [
                    ['type' => 'text', 'text' => $formatted],
                    ['type' => 'text', 'text' => $content],
                ];
            } elseif (is_array($content)) {
                // Skip tool_result-only turns when looking for the user prompt.
                if ($this->isToolResultOnly($content)) {
                    continue;
                }
                // The results of the last tools open the turn: Claude refuses
                // the request when anything comes before them.
                $results = array_keys(array_column($content, 'type'), 'tool_result', true);
                $place = $results === [] ? 0 : max($results) + 1;
                array_splice($content, $place, 0, [['type' => 'text', 'text' => $formatted]]);
                $messages[$i]['content'] = $content;
            }

            return $messages;
        }

        $messages[] = [
            'role' => 'user',
            'content' => [['type' => 'text', 'text' => $formatted]],
        ];

        return $messages;
    }

    /**
     * @param array<int, array<string, mixed>> $input
     * @param list<string> $dynamicBlocks
     * @return array<int, array<string, mixed>>
     */
    public function attachToOpenAiInput(array $input, array $dynamicBlocks): array
    {
        $formatted = $this->format($dynamicBlocks);
        if ($formatted === null) {
            return $input;
        }

        for ($i = count($input) - 1; $i >= 0; $i--) {
            if (
                ($input[$i]['type'] ?? null) === 'message'
                && ($input[$i]['role'] ?? null) === 'user'
            ) {
                $content = $input[$i]['content'] ?? [];
                if (is_array($content)) {
                    array_unshift($content, [
                        'type' => 'input_text',
                        'text' => $formatted,
                    ]);
                    $input[$i]['content'] = $content;

                    return $input;
                }
            }
        }

        $input[] = [
            'role' => 'user',
            'type' => 'message',
            'content' => [
                ['type' => 'input_text', 'text' => $formatted],
            ],
        ];

        return $input;
    }

    /**
     * @param array<int, array<string, mixed>> $messages
     * @param list<string> $dynamicBlocks
     * @return array<int, array<string, mixed>>
     */
    public function attachToChatCompletionsMessages(array $messages, array $dynamicBlocks): array
    {
        $formatted = $this->format($dynamicBlocks);
        if ($formatted === null) {
            return $messages;
        }

        for ($i = count($messages) - 1; $i >= 0; $i--) {
            if (($messages[$i]['role'] ?? null) !== 'user') {
                continue;
            }

            $content = $messages[$i]['content'] ?? '';
            if (is_string($content)) {
                $messages[$i]['content'] = $formatted . "\n\n" . $content;
            } elseif (is_array($content)) {
                array_unshift($content, [
                    'type' => 'text',
                    'text' => $formatted,
                ]);
                $messages[$i]['content'] = $content;
            }

            return $messages;
        }

        $messages[] = [
            'role' => 'user',
            'content' => $formatted,
        ];

        return $messages;
    }

    /**
     * @param array<int, mixed> $blocks
     */
    private function isToolResultOnly(array $blocks): bool
    {
        if ($blocks === []) {
            return false;
        }

        foreach ($blocks as $block) {
            if (!is_array($block) || ($block['type'] ?? null) !== 'tool_result') {
                return false;
            }
        }

        return true;
    }
}
