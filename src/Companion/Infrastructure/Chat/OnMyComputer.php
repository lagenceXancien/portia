<?php

declare(strict_types=1);

namespace Companion\Infrastructure\Chat;

use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Infrastructure\Services\Tools\CallResponse;
use Override;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The Chat reads on the person's own computer through the Portia app installed there: list a folder, read a text
 * file. The app checks the path is in a folder the person authorized; nothing is asked of them, so the call waits
 * for the answer in the request, briefly (Sana, 14/12: 20 s). Changes go through {@see OnMyComputerChange}.
 */
final class OnMyComputer extends ComputerTool
{
    public const LOOKUP_KEY = 'on_my_computer';

    public const KINDS = ['list_folder', 'read_file'];

    /** A read needs no approval: the computer answers in seconds, or it is busy or gone. */
    public const WAIT_SECONDS = 20;

    #[Override]
    protected function kinds(): array
    {
        return self::KINDS;
    }

    #[Override]
    public function getDescription(): string
    {
        return 'Reads on the user\'s own computer « ' . $this->deviceName() . ' » (Windows) through the Portia app installed there: '
            . 'list a folder or read a text file. Only these authorized folders can be reached:' . "\n"
            . $this->folderLines() . "\n"
            . 'When the user wants you to work in another folder, use ' . OnMyComputerChange::LOOKUP_KEY . ' with add_folder '
            . 'and its absolute path: the user approves it in a card. Their usual folders are:' . "\n"
            . $this->placeLines() . "\n"
            . 'System folders (Windows, Program Files, AppData…) and whole drives are always refused by the computer. '
            . 'The user can also manage folders on Settings › My computers. '
            . 'Use absolute Windows paths inside them. Reading and listing happen at once, without asking the user. '
            . 'To write a file, run a command or add a folder, use ' . OnMyComputerChange::LOOKUP_KEY . '. '
            . 'Never use this tool for files that were attached to the conversation: those are already on Portia. '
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
                    'description' => 'list_folder and read_file need path.',
                ],
                'path' => ['type' => 'string', 'description' => 'Absolute path of the folder or file, inside an authorized folder.'],
            ],
            'required' => ['action', 'path'],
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
        $text = self::outcomeText($outcome);
        if ($text !== null && $outcome['status'] !== 'expired') {
            return self::say($text);
        }

        // Still waiting: whatever the computer had not started is dropped, so it does not read for nobody later.
        $busy = $this->store->busyWithAnother($this->device, $id);
        $this->store->abandon($id);

        return self::say($busy
            ? 'Your computer is busy with another request (a command or an approval still open), so it could not read this in time. '
                . 'Tell the user, and try again once that request is done.'
            : 'The computer did not answer in time. The Portia app may be closed. Tell the user.');
    }
}
