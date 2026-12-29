<?php

declare(strict_types=1);

namespace Composio\Application;

use Composio\Domain\Entities\ComposioConnectionEntity;
use Composio\Domain\Repositories\ComposioConnectionRepositoryInterface;
use Composio\Infrastructure\Http\ComposioCatalog;
use Composio\Infrastructure\Tools\ComposioToolProvider;
use Doctrine\ORM\EntityManagerInterface;
use DomainException;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * What a person decides for each action of an app they connected (k07):
 * run it, ask first, or never. The list is the one the chat is offered --
 * same order, same write gate, same cap -- so the screen never sets a rule
 * for an action the assistant would not have anyway.
 */
final class ComposioActionPermissions
{
    public function __construct(
        private ComposioCatalog $catalog,
        private ComposioConnectionRepositoryInterface $connections,
        private ComposioToolkits $toolkits,
        private ComposioActionKind $kind,
        private EntityManagerInterface $entityManager,
    ) {}

    /**
     * Every action of the app, in the order the AI is offered them; « offered » says whether it is
     * within the first 20 (trou n°17); the AI finds the others by searching (Agents 08/12, Chat 29/12).
     *
     * @return list<array{slug:string,description:string,read_only:bool,permission:string,offered:bool}>
     */
    public function list(UserEntity $user, WorkspaceEntity $workspace, string $toolkit): array
    {
        $connection = $this->connection($user, $workspace, $toolkit);
        $plan = $workspace->getSubscription()?->getPlan()->getConfig();
        $writes = ($plan?->tools['composio_write'] ?? false) === true && $this->toolkits->allowsWriting($connection->getToolkit());

        $priority = array_flip(ComposioToolProvider::MAIL_ACTIONS);
        $actions = $connection->offerOrder($this->catalog->actions($connection->getToolkit()), $priority);

        $rows = [];
        $offered = 0;
        foreach ($actions as $action) {
            $readOnly = $this->kind->isReadOnly($action['slug'], $action['read_only']);
            if (!$readOnly && !$writes) { continue; }
            $permission = $connection->permission($action['slug'], $readOnly);
            // A refused action frees its place, as in the provider: it stays listed so it can be given back.
            $inCap = $permission !== ComposioConnectionEntity::NEVER
                && ++$offered <= ComposioToolProvider::MAX_ACTIONS_PER_TOOLKIT;
            $rows[] = [
                'slug' => $action['slug'], 'description' => (string) $action['description'],
                'read_only' => $readOnly, 'permission' => $permission, 'offered' => $inCap,
            ];
        }

        return $rows;
    }

    public function set(UserEntity $user, WorkspaceEntity $workspace, string $toolkit, string $slug, string $permission): void
    {
        $connection = $this->connection($user, $workspace, $toolkit);
        $action = null;
        foreach ($this->catalog->actions($connection->getToolkit()) as $candidate) {
            if ($candidate['slug'] === $slug) { $action = $candidate; break; }
        }
        if ($action === null) {
            throw new DomainException('Unknown action.');
        }

        $connection->setPermission($slug, $permission, $this->kind->isReadOnly($slug, $action['read_only']));
        $this->entityManager->flush();
    }

    private function connection(UserEntity $user, WorkspaceEntity $workspace, string $toolkit): ComposioConnectionEntity
    {
        $toolkit = strtolower(trim($toolkit));
        $connection = $this->connections->findForUserAndToolkit($workspace->getId(), $user->getId(), $toolkit);
        if ($connection === null || !$connection->isUsable() || !$this->toolkits->isAvailable($toolkit)) {
            throw new DomainException('This app is not connected.');
        }

        return $connection;
    }
}
