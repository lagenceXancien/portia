<?php

declare(strict_types=1);

namespace Presentation\Services;

use AgentWork\Application\MissionFiles;
use AgentWork\Domain\MissionException;
use Composio\Application\ComposioActionKind;
use Composio\Application\ComposioRequestException;
use Composio\Application\ComposioToolkits;
use Composio\Domain\Entities\ComposioConnectionEntity;
use Composio\Domain\Repositories\ComposioConnectionRepositoryInterface;
use Composio\Infrastructure\Http\ComposioCatalog;
use Mcp\Domain\Entities\ConnectionEntity;
use Mcp\Domain\Repositories\ConnectionRepositoryInterface;
use Mcp\Domain\ValueObjects\Permission;
use Mcp\Domain\ValueObjects\ToolName;
use Mcp\Infrastructure\Tools\ToolRunner;
use RuntimeException;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The « Action » block of a process (08/12): one action of an application the person connected, Composio or MCP,
 * found by the names a sheet writes (« Outlook », « OUTLOOK_CREATE_DRAFT ») and run with their account. Nothing
 * here is written for one application. A failure is a RuntimeException whose message is the step's reason.
 */
final class ProcessActions
{
    public function __construct(
        private ComposioCatalog $catalog,
        private ComposioConnectionRepositoryInterface $composio,
        private ComposioToolkits $toolkits,
        private ComposioActionKind $kind,
        private ConnectionRepositoryInterface $mcp,
        private ToolRunner $runner,
        private ?MissionFiles $files = null,
    ) {
    }

    /**
     * The applications this person may act in, by the name a sheet writes.
     *
     * @return list<array{app:string,label:string,kind:string}>
     */
    public function apps(WorkspaceEntity $workspace, UserEntity $user): array
    {
        $apps = [];
        if (self::plan($workspace)['composio']) {
            foreach ($this->composio->listForUser($workspace->getId(), $user->getId()) as $connection) {
                if ($connection->isUsable() && $connection->getConnectedAccountId() !== null && $this->toolkits->isAvailable($connection->getToolkit())) {
                    $apps[] = ['app' => $connection->getToolkit(), 'label' => $this->toolkits->label($connection->getToolkit()), 'kind' => 'composio'];
                }
            }
        }
        foreach ($this->mcpConnections($workspace, $user) as $connection) {
            $name = (string) $connection->getConnector()->getName()->value;
            $apps[] = ['app' => $name, 'label' => $name, 'kind' => 'mcp'];
        }

        return $apps;
    }

    /**
     * The actions of one application, for the menus.
     *
     * @return list<array{action:string,description:string}>
     */
    public function actions(string $app, WorkspaceEntity $workspace, UserEntity $user): array
    {
        $short = static fn (string $text): string => mb_strimwidth($text, 0, 160, '…');
        foreach ($this->apps($workspace, $user) as $one) {
            if (self::key($one['app']) !== self::key($app)) {
                continue;
            }
            if ($one['kind'] === 'composio') {
                return array_map(static fn (array $action): array => ['action' => $action['slug'], 'description' => $short((string) $action['description'])],
                    $this->catalog->actions($one['app']));
            }
            foreach ($this->mcpConnections($workspace, $user) as $connection) {
                if ((string) $connection->getConnector()->getName()->value === $one['app']) {
                    $list = [];
                    foreach ($connection->getTools() as $tool) {
                        $list[] = ['action' => $tool->getRemoteName()->value, 'description' => $short((string) $tool->getDescription()->value)];
                    }

                    return $list;
                }
            }
        }

        throw new RuntimeException(__('“:app” is not an application you connected (yours: :names).', [
            ':app' => $app, ':names' => implode(', ', array_column($this->apps($workspace, $user), 'label')) ?: '—',
        ]));
    }

    /**
     * The action as this person may run it: its fields, whether it writes, whether they asked to approve it.
     *
     * @param array{app:string,action:string} $tool
     * @return array{kind:string,app:string,action:string,label:string,fields:array<string,mixed>,required:list<string>,read_only:bool,asks:bool}
     */
    public function find(array $tool, WorkspaceEntity $workspace, UserEntity $user): array
    {
        $wanted = self::key((string) $tool['app']);
        foreach ($this->apps($workspace, $user) as $app) {
            if (self::key($app['app']) !== $wanted && self::key($app['label']) !== $wanted) {
                continue;
            }

            return $app['kind'] === 'composio'
                ? $this->composioAction($app, (string) $tool['action'], $workspace, $user)
                : $this->mcpAction($app, (string) $tool['action'], $workspace, $user);
        }
        $names = implode(', ', array_column($this->apps($workspace, $user), 'label'));

        throw new RuntimeException(__('“:app” is not an application you connected (yours: :names).', [
            ':app' => $tool['app'], ':names' => $names !== '' ? $names : '—',
        ]));
    }

    /**
     * Runs the action with fields written as text: a number, a yes / no or a list is read as the field wants it.
     *
     * @param array{app:string,action:string} $tool
     * @param array<string,string> $arguments
     * @return array<string,mixed> what the application answered
     */
    public function run(array $tool, array $arguments, WorkspaceEntity $workspace, UserEntity $user): array
    {
        $found = $this->find($tool, $workspace, $user);
        $typed = [];
        foreach ($arguments as $field => $value) {
            if (trim($value) !== '') {
                $typed[$field] = self::typed($value, $found['fields'][$field] ?? []);
            }
        }

        return $found['kind'] === 'composio'
            ? $this->runComposio($found, $typed, $workspace, $user)
            : $this->runMcp($found, $typed, $workspace, $user);
    }

    /** A field of an answer by its path (« id », « value.0.webLink »), as text. */
    public static function at(array $output, string $path): ?string
    {
        $value = $output;
        foreach (explode('.', trim($path)) as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                return null;
            }
            $value = $value[$part];
        }

        return is_scalar($value) ? (string) $value : (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function composioAction(array $app, string $action, WorkspaceEntity $workspace, UserEntity $user): array
    {
        $connection = $this->composio->findForUserAndToolkit($workspace->getId(), $user->getId(), $app['app']);
        $actions = $this->catalog->actions($app['app']);
        foreach ($actions as $one) {
            if (self::key($one['slug']) !== self::key($action)) {
                continue;
            }
            $readOnly = $this->kind->isReadOnly($one['slug'], $one['read_only']);
            if (!$readOnly && (!self::plan($workspace)['composio_write'] || !$this->toolkits->allowsWriting($app['app']))) {
                throw new RuntimeException(__('Writing in :app is not open to this workspace.', [':app' => $app['label']]));
            }
            $permission = $connection?->permission($one['slug'], $readOnly);
            if ($permission === ComposioConnectionEntity::NEVER) {
                throw new RuntimeException(__('You refused “:action” in :app.', [':action' => $one['slug'], ':app' => $app['label']]));
            }

            return ['kind' => 'composio', 'app' => $app['app'], 'action' => $one['slug'], 'label' => $app['label'] . ' · ' . $one['slug'],
                'fields' => (array) ($one['parameters']['properties'] ?? []), 'required' => array_values((array) ($one['parameters']['required'] ?? [])),
                'read_only' => $readOnly, 'asks' => $permission === ComposioConnectionEntity::ASK,
                'connected_account_id' => (string) $connection?->getConnectedAccountId()];
        }

        throw new RuntimeException(__('“:action” is not an action of :app (some: :names).', [
            ':action' => $action, ':app' => $app['label'], ':names' => implode(', ', array_slice(array_column($actions, 'slug'), 0, 40)),
        ]));
    }

    private function mcpAction(array $app, string $action, WorkspaceEntity $workspace, UserEntity $user): array
    {
        foreach ($this->mcpConnections($workspace, $user) as $connection) {
            if ((string) $connection->getConnector()->getName()->value !== $app['app']) {
                continue;
            }
            $tool = null;
            try {
                $tool = $connection->findTool(new ToolName($action));
            } catch (Throwable) {
            }
            if ($tool === null) {
                $names = [];
                foreach ($connection->getTools() as $one) {
                    $names[] = $one->getRemoteName()->value;
                }

                throw new RuntimeException(__('“:action” is not an action of :app (some: :names).', [
                    ':action' => $action, ':app' => $app['label'], ':names' => implode(', ', array_slice($names, 0, 40)),
                ]));
            }
            if ($tool->getPermission() === Permission::NEVER) {
                throw new RuntimeException(__('You refused “:action” in :app.', [':action' => $action, ':app' => $app['label']]));
            }
            $schema = json_decode((string) json_encode($tool->getInputSchema()), true);

            return ['kind' => 'mcp', 'app' => $app['app'], 'action' => $action, 'label' => $app['label'] . ' · ' . $action,
                'fields' => (array) ($schema['properties'] ?? []), 'required' => array_values((array) ($schema['required'] ?? [])),
                'read_only' => $tool->getAnnotations()->isReadOnly(),
                'asks' => $tool->getPermission() === Permission::ASK, 'tool' => $tool];
        }

        throw new RuntimeException(__('“:app” is not an application you connected (yours: :names).', [':app' => $app['app'], ':names' => '—']));
    }

    private function runComposio(array $found, array $arguments, WorkspaceEntity $workspace, UserEntity $user): array
    {
        try {
            // A document of Portia in a file field (verrou 7): sent to the application first.
            if ($this->files !== null) {
                $arguments = $this->files->forComposio($arguments, $this->catalog, $found['app'], $found['action'], $workspace, $user);
            }
            $result = $this->catalog->execute($found['action'], $found['connected_account_id'], (string) $user->getId(), $arguments);
        } catch (MissionException $error) {
            throw new RuntimeException($error->getMessage() ?: $error->reason);
        } catch (ComposioRequestException $error) {
            throw new RuntimeException($error->needsReauthorization()
                ? __('The :app connection must be signed in again.', [':app' => $found['label']])
                : __('“:action” could not run: :why', [':action' => $found['label'], ':why' => mb_substr($error->getMessage(), 0, 200)]));
        }
        if (($result['successful'] ?? $result['success'] ?? null) === false) {
            throw new RuntimeException(__('“:action” could not run: :why', [
                ':action' => $found['label'], ':why' => mb_substr(trim((string) ($result['error'] ?? '')), 0, 200),
            ]));
        }

        return is_array($result['data'] ?? null) ? $result['data'] : $result;
    }

    private function runMcp(array $found, array $arguments, WorkspaceEntity $workspace, UserEntity $user): array
    {
        try {
            $result = $this->runner->call($found['tool'], $arguments);
        } catch (Throwable $error) {
            throw new RuntimeException(__('“:action” could not run: :why', [':action' => $found['label'], ':why' => mb_substr($error->getMessage(), 0, 200)]));
        }
        $text = implode("\n", array_map(
            static fn (mixed $part): string => is_array($part) && ($part['type'] ?? '') === 'text' ? (string) $part['text'] : '',
            (array) ($result['content'] ?? []),
        ));
        if (($result['isError'] ?? false) === true) {
            throw new RuntimeException(__('“:action” could not run: :why', [':action' => $found['label'], ':why' => mb_substr($text, 0, 200)]));
        }
        $decoded = json_decode($text, true);

        return is_array($result['structuredContent'] ?? null) ? $result['structuredContent'] : (is_array($decoded) ? $decoded : ['text' => $text]);
    }

    /** @return iterable<ConnectionEntity> */
    private function mcpConnections(WorkspaceEntity $workspace, UserEntity $user): iterable
    {
        foreach ($this->mcp->filterByWorkspace($workspace)->filterByUser($user) as $connection) {
            if ($connection->isUsable()) {
                yield $connection;
            }
        }
    }

    /** A field written as text, read as its schema wants: a number, a yes / no, a list, an object in JSON. */
    /**
     * How a person fills a field (08/12): a file of the Library, a yes / no, one of set choices, a number, a list, or text.
     *
     * @return array{input:string,options?:list<string>}
     */
    public static function input(array $schema): array
    {
        $types = self::types($schema);
        $items = (array) ($schema['items'] ?? []);
        $enum = array_values(array_filter((array) ($schema['enum'] ?? []), 'is_scalar'));

        return match (true) {
            self::file($schema) => ['input' => in_array('array', $types, true) ? 'files' : 'file'],
            in_array('array', $types, true) && self::file($items) => ['input' => 'files'],
            $enum !== [] => ['input' => 'choice', 'options' => array_map('strval', $enum)],
            in_array('boolean', $types, true) => ['input' => 'switch'],
            in_array('integer', $types, true) || in_array('number', $types, true) => ['input' => 'number'],
            in_array('array', $types, true) => ['input' => 'list'],
            default => ['input' => 'text'],
        };
    }

    /** Whether a field takes a file, which a document of Portia fills (verrou 7). */
    private static function file(array $schema): bool
    {
        $text = (string) json_encode($schema);

        return str_contains($text, ComposioCatalog::PORTIA_FILE) || str_contains($text, '"file_uploadable":true');
    }

    /** @return list<string> */
    private static function types(array $schema): array
    {
        return array_values(array_filter(array_merge((array) ($schema['type'] ?? []),
            array_merge(...array_map(static fn ($one): array => is_array($one) ? (array) ($one['type'] ?? []) : [], (array) ($schema['anyOf'] ?? []))))));
    }

    private static function typed(string $value, array $schema): mixed
    {
        $types = self::types($schema);
        $value = trim($value);
        $json = json_decode($value, true);
        // A file is written as the id of a document of Portia, or several split by commas.
        if (!is_array($json) && (self::file($schema) || self::file((array) ($schema['items'] ?? [])))) {
            $files = array_map(static fn (string $id): array => [ComposioCatalog::PORTIA_FILE => $id], array_values(array_filter(array_map('trim', explode(',', $value)), 'strlen')));

            return in_array('array', $types, true) ? $files : ($files[0] ?? $value);
        }
        return match (true) {
            (in_array('array', $types, true) || in_array('object', $types, true)) && is_array($json) => $json,
            in_array('array', $types, true) => array_values(array_filter(array_map('trim', explode(',', $value)), 'strlen')),
            in_array('integer', $types, true) && is_numeric($value) => (int) $value,
            in_array('number', $types, true) && is_numeric($value) => (float) $value,
            in_array('boolean', $types, true) => in_array(ProcessTags::plain($value), ['oui', 'yes', 'true', '1', 'vrai'], true),
            default => $value,
        };
    }

    private static function key(string $name): string
    {
        return (string) preg_replace('/[^a-z0-9]/', '', ProcessTags::plain($name));
    }

    /** @return array{composio:bool,composio_write:bool} */
    private static function plan(WorkspaceEntity $workspace): array
    {
        $tools = $workspace->getSubscription()?->getPlan()->getConfig()->tools ?? [];

        return ['composio' => ($tools['composio'] ?? false) === true, 'composio_write' => ($tools['composio_write'] ?? false) === true];
    }
}
