<?php

declare(strict_types=1);

namespace Companion\Infrastructure\Chat;

use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Infrastructure\Services\Tools\AbstractTool;
use Ai\Infrastructure\Services\Tools\CallResponse;
use Ai\Infrastructure\Services\Tools\ToolInterface;
use Billing\Domain\ValueObjects\CreditCount;
use Companion\Infrastructure\CompanionStore;
use Override;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The Chat acts on the person's own computer through the Portia app installed there.
 *
 * The call waits for the computer's answer: the app checks the path is in a folder the person authorized, and
 * asks them on the computer before any write or command. Nothing runs on Portia's servers.
 */
final class OnMyComputer extends AbstractTool implements ToolInterface
{
    public const LOOKUP_KEY = 'on_my_computer';

    private const KINDS = ['list_folder', 'read_file', 'write_file', 'run_command', 'add_folder'];

    /** The person's approval (two minutes on the computer) plus a command's own two minutes. */
    private const WAIT_SECONDS = 260;

    /**
     * @param list<array{path:string,label:string}> $projectFolders the computer folders filed in the conversation's
     *   project; when there are some, they are the folders the Chat works in
     */
    public function __construct(private CompanionStore $store, private array $device, private array $projectFolders = [])
    {
    }

    #[Override]
    public function isEnabled(): bool
    {
        return true;
    }

    #[Override]
    public function getDescription(): string
    {
        $folders = array_map(
            fn (array $f): string => '- ' . $f['label'] . ' : ' . $f['path'],
            $this->projectFolders !== [] ? $this->projectFolders : CompanionStore::folders($this->device)
        );
        if ($this->projectFolders !== []) {
            $folders[] = '(these are the folders of this project; work in them unless the user names another authorized folder)';
        }

        $places = array_map(
            fn (array $f): string => '- ' . $f['label'] . ' : ' . $f['path'],
            CompanionStore::places($this->device)
        );

        return 'Acts on the user\'s own computer « ' . $this->device['name'] . ' » (Windows) through the Portia app installed there: '
            . 'list a folder, read a text file, write a text file, run a PowerShell command, or add a folder to the authorized ones. '
            . 'Only these authorized folders can be reached:' . "\n"
            . ($folders === [] ? '(none yet)' : implode("\n", $folders)) . "\n"
            . 'When the user wants you to work in another folder, use add_folder with its absolute path: the user approves it in a card. '
            . 'Their usual folders are:' . "\n"
            . ($places === [] ? '(unknown: ask the user for the path)' : implode("\n", $places)) . "\n"
            . 'System folders (Windows, Program Files, AppData…) and whole drives are always refused by the computer. '
            . 'The user can also manage folders on Settings › My computers. '
            . 'Use absolute Windows paths inside them. Reading and listing happen at once; every write and every command asks the user '
            . 'to approve, so give it a summary: one short sentence in the user\'s language that a non-technical person can judge '
            . '(what is read or changed, and where, e.g. « Lire le texte des 3 PDF de Devis, sans rien modifier »). '
            . 'The user approves on that sentence, so it must be true and complete: never hide a change in the command. '
            . 'Prefer reading and listing to commands. '
            . 'Never use this tool for files that were attached to the conversation: those are already on Portia.';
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
                    'description' => 'list_folder, read_file and add_folder need path; write_file needs path and content; run_command needs command and cwd.',
                ],
                'path' => ['type' => 'string', 'description' => 'Absolute path of the folder or file, inside an authorized folder.'],
                'content' => ['type' => 'string', 'description' => 'Full text to write (write_file).'],
                'overwrite' => ['type' => 'boolean', 'description' => 'Replace the file if it exists (write_file). Defaults to false.'],
                'command' => ['type' => 'string', 'description' => 'PowerShell command to run (run_command).'],
                'cwd' => ['type' => 'string', 'description' => 'Authorized folder the command runs in (run_command).'],
                'summary' => [
                    'type' => 'string',
                    'description' => 'For write_file and run_command: one plain sentence, in the user\'s language, saying what will be read or changed and where.',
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
        $kind = (string) ($params['action'] ?? '');
        if (!in_array($kind, self::KINDS, true)) {
            return self::say('Unknown action. Use one of: ' . implode(', ', self::KINDS) . '.');
        }

        $args = match ($kind) {
            'list_folder', 'read_file', 'add_folder' => ['path' => (string) ($params['path'] ?? '')],
            'write_file' => [
                'path' => (string) ($params['path'] ?? ''),
                'content' => (string) ($params['content'] ?? ''),
                'overwrite' => ($params['overwrite'] ?? false) === true,
            ],
            'run_command' => ['command' => (string) ($params['command'] ?? ''), 'cwd' => (string) ($params['cwd'] ?? '')],
        };
        if (in_array('', array_filter($args, 'is_string'), true) && !($kind === 'write_file' && $args['path'] !== '')) {
            return self::say('Missing parameter for ' . $kind . '.');
        }
        if ($kind === 'write_file' && strlen($args['content']) > 1_000_000) {
            return self::say('The content is too long to write in one call (1 MB at most).');
        }

        $summary = trim((string) ($params['summary'] ?? ''));
        if ($summary !== '' && in_array($kind, ['write_file', 'run_command', 'add_folder'], true)) {
            $args['summary'] = mb_substr($summary, 0, 300);
        }

        $id = $this->store->enqueue(
            $this->device,
            $workspace,
            $user,
            (string) $conversation->getTitle()->value,
            $kind,
            $args,
            $conversation->getId()->getValue()->toString(),
        );

        set_time_limit(self::WAIT_SECONDS + 30);
        $until = microtime(true) + self::WAIT_SECONDS;
        do {
            usleep(500_000);
            $outcome = $this->store->outcome($id);
        } while (in_array($outcome['status'], ['pending', 'claimed'], true) && microtime(true) < $until);

        return match ($outcome['status']) {
            'done' => self::say(json_encode($outcome['output'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)),
            'refused' => self::say('Refused on the computer: ' . ($outcome['error'] ?? 'the user said no.') . ' Do not retry the same action unless the user asks.'),
            'failed' => self::say('Failed on the computer: ' . ($outcome['error'] ?? 'unknown error.')),
            default => $this->gaveUp($id),
        };
    }

    private function gaveUp(string $id): CallResponse
    {
        $this->store->abandon($id);

        return self::say('The computer did not answer in time. The Portia app may be closed, or nobody approved the request. Tell the user.');
    }

    private static function say(string $content): CallResponse
    {
        return new CallResponse($content, new CreditCount(0));
    }
}
