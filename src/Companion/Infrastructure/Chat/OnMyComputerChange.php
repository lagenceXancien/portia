<?php

declare(strict_types=1);

namespace Companion\Infrastructure\Chat;

use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Infrastructure\Services\Tools\CallResponse;
use Companion\Infrastructure\CompanionStore;
use Override;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The Chat changes something on the person's computer: writes a text file, runs a PowerShell command, or adds a
 * folder to the authorized ones. The person approves it in Portia first, unless a rule they keep on the computer
 * covers it.
 *
 * This form holds the request until the computer answers, up to 260 s, as before 14/12: it is offered when the
 * person's page does not listen on the event server, so nothing could wake a parked turn. When it listens, the
 * provider offers {@see ParkedOnMyComputerChange} under the same key instead.
 */
class OnMyComputerChange extends ComputerTool
{
    public const LOOKUP_KEY = 'on_my_computer_change';

    public const KINDS = CompanionStore::GATED;

    /** The person's approval (two minutes on the computer) plus a command's own two minutes. */
    public const WAIT_SECONDS = 260;

    #[Override]
    protected function kinds(): array
    {
        return self::KINDS;
    }

    #[Override]
    public function getDescription(): string
    {
        return 'Changes something on the user\'s own computer « ' . $this->deviceName() . ' » (Windows) through the Portia app '
            . 'installed there: write a text file, run a PowerShell command, or add a folder to the authorized ones '
            . '(add_folder, for a folder the user wants you to work in). It works in the authorized folders listed for '
            . OnMyComputer::LOOKUP_KEY . ', with absolute Windows paths. '
            . 'Every call asks the user to approve, and the conversation waits for the computer\'s answer, so give it a summary: '
            . 'one short sentence in the user\'s language that a non-technical person can judge '
            . '(what is read or changed, and where, e.g. « Lire le texte des 3 PDF de Devis, sans rien modifier »). '
            . 'The user approves on that sentence, so it must be true and complete: never hide a change in the command. '
            . 'Prefer reading and listing with ' . OnMyComputer::LOOKUP_KEY . ' to commands. '
            . self::UNTRUSTED;
    }

    #[Override]
    public function getDefinitions(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'action' => [
                    'type' => 'string',
                    'enum' => self::KINDS,
                    'description' => 'write_file needs path and content; run_command needs command and cwd; add_folder needs path.',
                ],
                'path' => ['type' => 'string', 'description' => 'Absolute path of the file or folder, inside an authorized folder (any folder for add_folder).'],
                'content' => ['type' => 'string', 'description' => 'Full text to write (write_file).'],
                'overwrite' => ['type' => 'boolean', 'description' => 'Replace the file if it exists (write_file). Defaults to false.'],
                'command' => ['type' => 'string', 'description' => 'PowerShell command to run (run_command).'],
                'cwd' => ['type' => 'string', 'description' => 'Authorized folder the command runs in (run_command).'],
                'summary' => [
                    'type' => 'string',
                    'description' => 'One plain sentence, in the user\'s language, saying what will be read or changed and where.',
                ],
            ],
            'required' => ['action'],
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
        if ($this->forSomeoneElse($user)) {
            return self::say(self::NOT_THEIRS);
        }
        $prepared = $this->prepare($params);
        if (is_string($prepared)) {
            return self::say($prepared);
        }
        if ($this->device === null) {
            return self::say('The computer is not connected right now. Tell the user.');
        }

        $id = $this->store->enqueue(
            $this->device,
            $workspace,
            $user,
            (string) $conversation->getTitle()->value,
            $prepared['kind'],
            $prepared['args'],
            $conversation->getId()->getValue()->toString(),
        );

        $outcome = $this->wait($id, self::WAIT_SECONDS);
        if (in_array($outcome['status'], ['pending', 'claimed'], true)) {
            // Still not finished: given up, then read again, since the computer may have taken it or finished it
            // since the last read (review of 14/12). Finished: its own result. Taken: it may have run (Sana, 14/12).
            $this->store->abandon($id);
            $outcome = $this->store->outcome($id);
        }

        return self::say(self::outcomeText($outcome) ?? self::NO_ANSWER);
    }
}
