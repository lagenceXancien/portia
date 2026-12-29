<?php

declare(strict_types=1);

namespace Presentation\Services;

use AgentWork\Application\MissionFiles;
use AgentWork\Domain\AppStateException;
use AgentWork\Domain\MissionException;
use Composio\Application\ComposioActionKind;
use Composio\Application\ComposioRequestException;
use Composio\Application\ComposioToolkits;
use Composio\Domain\Entities\ComposioConnectionEntity;
use Composio\Domain\Repositories\ComposioConnectionRepositoryInterface;
use Composio\Domain\ValueObjects\ComposioConnectionState;
use Composio\Infrastructure\Http\ComposioCatalog;
use Mcp\Application\Services\ConnectorPolicy;
use Mcp\Domain\Entities\ConnectionEntity;
use Mcp\Domain\Repositories\ConnectionRepositoryInterface;
use Mcp\Domain\ValueObjects\Permission;
use Mcp\Domain\ValueObjects\Status;
use Mcp\Domain\ValueObjects\ToolName;
use Mcp\Infrastructure\Client\Exceptions\McpTransportException;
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
        private ?ConnectorPolicy $policy = null,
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

        throw new RuntimeException($this->notConnected($app, $workspace, $user));
    }

    private function notConnected(string $app, WorkspaceEntity $workspace, UserEntity $user): string
    {
        // Connected once, no longer open: signed in again, not « connected first » (29/12).
        foreach ($this->composio->listForUser($workspace->getId(), $user->getId()) as $connection) {
            $label = $this->toolkits->label($connection->getToolkit());
            if (
                $connection->getState() === ComposioConnectionState::FAILED
                && in_array(self::key($app), [self::key($connection->getToolkit()), self::key($label)], true)
            ) {
                return __('The :app connection must be signed in again.', [':app' => $label]);
            }
        }
        $names = implode(', ', array_column($this->apps($workspace, $user), 'label'));

        return $names === ''
            ? __('Connect “:app” first: you have no application connected yet.', [':app' => $app])
            : __('“:app” is not an application you connected (yours: :names).', [':app' => $app, ':names' => $names]);
    }

    /**
     * The action as this person may run it: its fields, whether it writes, whether they asked to approve it.
     *
     * @param array{app:string,action:string} $tool
     * @return array{kind:string,app:string,action:string,label:string,fields:array<string,mixed>,
     *     required:list<string>,read_only:bool,asks:bool,account:string}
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
        throw $this->absent((string) $tool['app'], $workspace, $user);
    }

    /**
     * How the action stands for this person, without running it (28/12): connected, to connect, signed out, refused or
     * closed by the plan; and, once connected, whether it writes and whether they want to approve it.
     *
     * @param array{app?:string,action?:string} $tool
     * @return array{state:string,message?:string,writes?:bool,asks?:bool}
     */
    public function state(array $tool, WorkspaceEntity $workspace, UserEntity $user): array
    {
        try {
            $found = $this->find(
                ['app' => (string) ($tool['app'] ?? ''), 'action' => (string) ($tool['action'] ?? '')],
                $workspace,
                $user,
            );
        } catch (AppStateException $stop) {
            return ['state' => $stop->state, 'message' => $stop->getMessage()];
        }

        return ['state' => 'connected', 'writes' => !$found['read_only'], 'asks' => $found['asks']];
    }

    /** Why an application is not among those this person may act in. */
    private function absent(string $app, WorkspaceEntity $workspace, UserEntity $user): AppStateException
    {
        $wanted = self::key($app);
        $plan = self::plan($workspace)['composio'];
        foreach ($this->composio->listForUser($workspace->getId(), $user->getId()) as $connection) {
            $label = $this->toolkits->label($connection->getToolkit());
            if (!in_array($wanted, [self::key($connection->getToolkit()), self::key($label)], true)) {
                continue;
            }
            if (!$plan || !$this->toolkits->isAvailable($connection->getToolkit())) {
                return new AppStateException(
                    AppStateException::PLAN,
                    __('“:app” is not open to this workspace.', [':app' => $label]),
                );
            }
            if ($connection->getState() !== ComposioConnectionState::PENDING) {
                return self::signedOut($label);
            }
        }
        foreach ($this->mcp->filterByWorkspace($workspace)->filterByUser($user) as $connection) {
            $name = (string) $connection->getConnector()->getName()->value;
            if (self::key($name) !== $wanted || $connection->getStatus() !== Status::ACTIVE) {
                continue;
            }

            return $this->isOpen($connection)
                ? self::signedOut($name)
                : new AppStateException(
                    AppStateException::PLAN,
                    __('“:app” is not open to this workspace.', [':app' => $name]),
                );
        }

        return new AppStateException(AppStateException::TO_CONNECT, $this->notConnected($app, $workspace, $user));
    }

    private static function signedOut(string $label): AppStateException
    {
        return new AppStateException(
            AppStateException::EXPIRED,
            __('The :app connection must be signed in again.', [':app' => $label]),
        );
    }

    /** What the plan and the workspace's own list say of a server. */
    private function isOpen(ConnectionEntity $connection): bool
    {
        return $this->policy === null || ($this->policy->isAvailable(
            $connection->getWorkspace(),
            $connection->getUser(),
        )
            && $this->policy->allows($connection->getWorkspace(), $connection->getConnector()));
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
        $typed = self::ready($found, $arguments);

        return $found['kind'] === 'composio'
            ? $this->runComposio($found, $typed, $workspace, $user)
            : $this->runMcp($found, $typed, $workspace, $user);
    }

    /**
     * The fields as the application reads them (28/12): an empty one is left out, one it requires or cannot read stops
     * the action before anything leaves. The value itself is never told.
     *
     * @param array{fields:array<string,mixed>,required:list<string>} $found
     * @param array<string,string> $arguments
     * @return array<string,mixed>
     * @throws ProcessActionException
     */
    public static function ready(array $found, array $arguments): array
    {
        $typed = [];
        foreach ($arguments as $field => $value) {
            if (trim($value) === '') {
                continue;
            }
            $schema = (array) ($found['fields'][$field] ?? []);
            $typed[$field] = self::typed($value, $schema)
                ?? throw new ProcessActionException(
                    'type',
                    ['field' => (string) $field, 'expected' => self::expected($schema)],
                );
        }
        foreach ($found['required'] as $field) {
            if (!array_key_exists($field, $typed)) {
                throw new ProcessActionException('required', ['field' => (string) $field]);
            }
        }

        return $typed;
    }

    /** A field of an answer by its path (« id », « value.0.webLink »), as text; null when the answer holds none. */
    public static function at(array $output, string $path): ?string
    {
        $value = $output;
        foreach (explode('.', trim($path)) as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                return null;
            }
            $value = $value[$part];
        }

        return match (true) {
            $value === null, $value === [] => null,
            // « No » is an answer (28/12): it was read as nothing at all.
            is_bool($value) => $value ? '1' : '0',
            is_scalar($value) => (string) $value,
            default => (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        };
    }

    private function composioAction(array $app, string $action, WorkspaceEntity $workspace, UserEntity $user): array
    {
        $connection = $this->composio->findForUserAndToolkit($workspace->getId(), $user->getId(), $app['app']);
        try {
            $actions = $this->catalog->actions($app['app']);
        } catch (ComposioRequestException $error) {
            // In words the person understands (29/12): the client's own are for the log.
            throw new RuntimeException(
                __('The connection service is unavailable right now. Try again in a moment.'),
                previous: $error,
            );
        }
        foreach ($actions as $one) {
            if (self::key($one['slug']) !== self::key($action)) {
                continue;
            }
            $readOnly = $this->kind->isReadOnly($one['slug'], $one['read_only']);
            if (!$readOnly && (!self::plan($workspace)['composio_write'] || !$this->toolkits->allowsWriting($app['app']))) {
                throw new AppStateException(
                    AppStateException::PLAN,
                    __('Writing in :app is not open to this workspace.', [':app' => $app['label']]),
                );
            }
            $permission = $connection?->permission($one['slug'], $readOnly);
            if ($permission === ComposioConnectionEntity::NEVER) {
                throw new AppStateException(
                    AppStateException::REFUSED,
                    __('You refused “:action” in :app.', [':action' => $one['slug'], ':app' => $app['label']]),
                );
            }

            return ['kind' => 'composio', 'app' => $app['app'], 'action' => $one['slug'], 'label' => $app['label'] . ' · ' . $one['slug'],
                'fields' => (array) ($one['parameters']['properties'] ?? []), 'required' => array_values((array) ($one['parameters']['required'] ?? [])),
                'read_only' => $readOnly, 'asks' => $permission === ComposioConnectionEntity::ASK,
                'account' => (string) $connection?->getConnectedAccountId()];
        }

        throw self::unknownAction($action, $app, array_column($actions, 'slug'));
    }

    /** @param list<string> $names the actions it has */
    private static function unknownAction(string $action, array $app, array $names): AppStateException
    {
        $message = __('“:action” is not an action of :app (some: :names).', [
            ':action' => $action, ':app' => $app['label'], ':names' => implode(', ', array_slice($names, 0, 40)),
        ]);

        return new AppStateException(AppStateException::UNKNOWN, $message);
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

                throw self::unknownAction($action, $app, $names);
            }
            if ($tool->getPermission() === Permission::NEVER) {
                throw new AppStateException(
                    AppStateException::REFUSED,
                    __('You refused “:action” in :app.', [':action' => $action, ':app' => $app['label']]),
                );
            }
            $schema = json_decode((string) json_encode($tool->getInputSchema()), true);

            return ['kind' => 'mcp', 'app' => $app['app'], 'action' => $action, 'label' => $app['label'] . ' · ' . $action,
                'fields' => (array) ($schema['properties'] ?? []),
                'required' => array_values((array) ($schema['required'] ?? [])),
                'read_only' => $tool->getAnnotations()->isReadOnly(),
                'asks' => $tool->getPermission() === Permission::ASK,
                'account' => (string) $connection->getId(),
                'tool' => $tool,
            ];
        }

        throw $this->absent((string) $app['app'], $workspace, $user);
    }

    /** Whether the application answered that it did nothing: any other silence may hide an action done. */
    private static function isRefused(?int $status): bool
    {
        return $status !== null && $status >= 400 && $status < 500 && $status !== 408;
    }

    private function runComposio(array $found, array $arguments, WorkspaceEntity $workspace, UserEntity $user): array
    {
        $sent = false;
        try {
            // A document of Portia in a file field (verrou 7): sent to the application first.
            if ($this->files !== null) {
                $arguments = $this->files->forComposio($arguments, $this->catalog, $found['app'], $found['action'], $workspace, $user);
            }
            $sent = true;
            $result = $this->catalog->execute($found['action'], $found['account'], (string) $user->getId(), $arguments);
        } catch (MissionException $error) {
            throw new RuntimeException($error->getMessage() ?: $error->reason);
        } catch (ComposioRequestException $error) {
            // No answer, or not a readable one: the action may have gone through (28/12).
            if ($sent && !self::isRefused($error->statusCode) && !$found['read_only']) {
                throw new ProcessActionException(ProcessActionException::UNCERTAIN);
            }
            throw new RuntimeException($error->needsReauthorization()
                ? __('The :app connection must be signed in again.', [':app' => $this->toolkits->label($found['app'])])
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
            if ($error->getPrevious() instanceof McpTransportException && !$found['read_only']) {
                throw new ProcessActionException(ProcessActionException::UNCERTAIN);
            }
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
            if ($connection->isUsable() && $this->isOpen($connection)) {
                yield $connection;
            }
        }
    }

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

    /** What a field expects, in words. */
    private static function expected(array $schema): string
    {
        $input = self::input($schema);

        return match (true) {
            $input['input'] === 'choice' => __(
                'one of: :names',
                [':names' => implode(', ', array_slice($input['options'], 0, 12))],
            ),
            $input['input'] === 'switch' => __('yes or no'),
            $input['input'] === 'number' => __('a number'),
            $input['input'] === 'list' => __('a list'),
            default => __('an object written in JSON'),
        };
    }

    /**
     * A field written as text, read as its schema wants: a number, a yes / no, a list, an object in JSON. Null when it
     * cannot be: « soon » is not sent for a number, nor « maybe » as a no (28/12).
     *
     * @SuppressWarnings(PHPMD.CyclomaticComplexity)
     * @SuppressWarnings(PHPMD.NPathComplexity)
     */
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
        $choices = self::input($schema)['options'] ?? [];
        if ($choices !== [] && !in_array($value, $choices, true)) {
            return null;
        }
        // « 1 250,50 », as people write it here.
        $number = preg_match('/^-?\d{1,3}(?:[ \x{A0}\x{202F}]\d{3})*(?:,\d{1,2})?$/u', $value) === 1
            ? str_replace(',', '.', (string) preg_replace('/[ \x{A0}\x{202F}]/u', '', $value))
            : $value;
        $isNumber = is_numeric($number);
        $word = ProcessTags::plain($value);
        $isWritten = $types === [] || in_array('string', $types, true);

        return match (true) {
            (in_array('array', $types, true) || in_array('object', $types, true)) && is_array($json) => $json,
            in_array('array', $types, true) => self::items($value, (array) ($schema['items'] ?? [])),
            in_array(
                'integer',
                $types,
                true,
            ) && $isNumber && (float) $number === floor((float) $number) => (int) $number,
            in_array('number', $types, true) && $isNumber => (float) $number,
            in_array('boolean', $types, true) && in_array(
                $word,
                ['oui', 'yes', 'true', '1', 'vrai', ProcessTags::plain(__('Yes'))],
                true,
            ) => true,
            in_array('boolean', $types, true) && in_array(
                $word,
                ['non', 'no', 'false', '0', 'faux', ProcessTags::plain(__('No'))],
                true,
            ) => false,
            $isWritten => $value,
            default => null,
        };
    }

    /** @return list<mixed>|null « a, b »: a list, each item read as the list wants it */
    private static function items(string $value, array $schema): ?array
    {
        $items = [];
        foreach (array_filter(array_map('trim', explode(',', $value)), 'strlen') as $item) {
            $items[] = self::typed($item, $schema);
        }

        return $items === [] || in_array(null, $items, true) ? null : $items;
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
