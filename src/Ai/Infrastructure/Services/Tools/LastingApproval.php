<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools;

/**
 * Whether « Always allow » may be given to a connected app's action. What cannot be undone (a deletion, a message
 * sent) is approved each time, and so is a tool that takes the method of the call: allowed once for a reading, it
 * would delete without asking. The settings of a connection still let its owner choose otherwise, knowingly.
 */
final class LastingApproval
{
    /** Kept in step with IRREVERSIBLE in agent-operations.js, which hides the button. */
    private const IRREVERSIBLE = [
        'delete', 'trash', 'remove', 'destroy', 'purge', 'send', 'forward', 'reply', 'publish', 'pay',
    ];

    /** @param array<string,mixed>|null $params the arguments of the call being approved */
    public function allows(string $action, ?array $params = null): bool
    {
        // « deleteFile », « delete-file » and « DELETE_FILE » name the same action.
        $words = preg_split('/[^a-z]+/', strtolower((string) preg_replace('/([a-z])([A-Z])/', '$1 $2', $action))) ?: [];
        if (array_intersect($words, self::IRREVERSIBLE) !== []) {
            return false;
        }
        foreach ($params ?? [] as $value) {
            if (is_string($value) && preg_match('/^(get|post|put|patch|delete)$/i', trim($value)) === 1) {
                return false;
            }
        }

        return true;
    }
}
