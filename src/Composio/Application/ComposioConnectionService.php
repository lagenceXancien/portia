<?php

declare(strict_types=1);

namespace Composio\Application;

use Composio\Domain\Entities\ComposioConnectionEntity;
use Composio\Domain\Repositories\ComposioConnectionRepositoryInterface;
use Composio\Domain\ValueObjects\ComposioConnectionState;
use Composio\Infrastructure\Http\ComposioAccounts;
use Composio\Infrastructure\Http\ComposioToolkitDirectory;
use Doctrine\ORM\EntityManagerInterface;
use DomainException;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Connecting, refreshing and dropping one person's Composio accounts.
 *
 * The local row is a mapping, never a credential: it records that this person
 * authorized this toolkit and under which Composio account, so the tool layer
 * knows what to offer and account erasure knows what to revoke.
 */
final class ComposioConnectionService
{
    public function __construct(
        private ComposioAccounts $accounts,
        private ComposioConnectionRepositoryInterface $connections,
        private ComposioToolkits $toolkits,
        private ComposioToolkitDirectory $directory,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Whether this workspace's plan carries connected tools at all.
     *
     * Without it the screen offered a Connect button that led somewhere real,
     * took somebody's mailbox, and produced an assistant that never used it —
     * because the tool layer checks the plan and the screen did not.
     */
    public function isGrantedFor(WorkspaceEntity $workspace): bool
    {
        $plan = $workspace->getSubscription()?->getPlan()->getConfig();

        return $plan !== null && ($plan->tools['composio'] ?? false) === true;
    }

    /** Whether the plan also allows actions that change something. */
    public function allowsWritingFor(WorkspaceEntity $workspace): bool
    {
        $plan = $workspace->getSubscription()?->getPlan()->getConfig();

        return $plan !== null && ($plan->tools['composio_write'] ?? false) === true;
    }

    /**
     * Whether all Composio toolkits are automatically open without per-toolkit
     * activation by an administrator.
     */
    public function isOpenAll(): bool
    {
        return $this->toolkits->isOpenAll();
    }

    /**
     * What the person sees in their own connections / configured apps list.
     *
     * When `isOpenAll()` is active, the full catalogue (~1,500 apps) is loaded
     * lazily via the catalogue endpoint; `overview()` returns the person's own
     * connections plus any explicitly configured toolkits so the initial screen
     * renders immediately without 60+ synchronous HTTP calls.
     *
     * @return list<array{
     *     slug:string,
     *     label:string,
     *     state:string,
     *     connected:bool,
     *     configured:bool,
     *     writes:bool,
     *     description:string,
     *     logo:null|string,
     *     url:null|string,
     *     category:null|string,
     *     actions:null|int,
     *     since:null|string
     * }>
     */
    public function overview(UserEntity $user, WorkspaceEntity $workspace): array
    {
        $connections = $this->connections->listForUser(
            $workspace->getId(),
            $user->getId(),
        );

        $existing = [];
        foreach ($connections as $connection) {
            $existing[$connection->getToolkit()] = $connection;
        }

        $planWrites = $this->allowsWritingFor($workspace);
        $openAll = $this->toolkits->isOpenAll();

        $slugs = $this->toolkits->available();
        if ($openAll) {
            foreach (array_keys($existing) as $slug) {
                if ($this->toolkits->isAvailable($slug) && !in_array($slug, $slugs, true)) {
                    $slugs[] = $slug;
                }
            }
            sort($slugs);
        }

        $rows = [];
        foreach ($slugs as $slug) {
            $connection = $existing[$slug] ?? null;
            $described = $this->profile($slug);

            $rows[] = [
                'slug' => $slug,
                // Composio's own name where it has one: « GitHub », not the
                // « Github » a slug would produce.
                'label' => $described['name'],
                'state' => $connection?->getState()->value
                    ?? ComposioConnectionState::REVOKED->value,
                'connected' => $connection?->isUsable() ?? false,
                // Both gates have to open before an action that writes is
                // ever offered, so the badge has to name both.
                'writes' => $planWrites && $this->toolkits->allowsWriting($slug),
                // When open-all is active, auth configs are resolved/created on
                // demand when the person connects.
                'configured' => $openAll || $this->toolkits->authConfig($slug) !== null,
                'description' => $described['description'],
                'logo' => $described['logo'],
                'url' => $described['url'],
                'category' => $described['category'],
                'actions' => $described['actions'],
                'since' => $connection?->isUsable() === true
                    ? $connection->getUpdatedAt()->format('c')
                    : null,
            ];
        }

        return $rows;
    }

    /**
     * The last toolkits opened that this person could connect and has not,
     * newest first: an invitation, not a list. `more` says others wait on
     * the Connectors page.
     *
     * When `isOpenAll()` is active and no explicit toolkits were added, fills
     * from Composio's most-used catalogue page (cached 1h) so the empty chat
     * still offers immediate one-click suggestions.
     *
     * @return array{items: list<array{slug:string, label:string, logo:?string}>, more: bool}
     */
    public function suggestions(UserEntity $user, WorkspaceEntity $workspace, int $limit = 4): array
    {
        $connected = [];
        foreach ($this->connections->listForUser($workspace->getId(), $user->getId()) as $connection) {
            if ($connection->isUsable()) {
                $connected[$connection->getToolkit()] = true;
            }
        }

        $openAll = $this->toolkits->isOpenAll();
        $items = [];
        $seen = [];
        foreach ($this->toolkits->newestFirst() as $slug) {
            // Waiting on its auth configuration, nobody can connect it: no dead end.
            if (isset($connected[$slug]) || (!$openAll && $this->toolkits->authConfig($slug) === null)) {
                continue;
            }
            if (count($items) === $limit) {
                return ['items' => $items, 'more' => true];
            }
            $described = $this->profile($slug);
            $items[] = ['slug' => $slug, 'label' => $described['name'], 'logo' => $described['logo']];
            $seen[$slug] = true;
        }

        if ($openAll && count($items) < $limit) {
            try {
                $page = $this->directory->search('');
                foreach ($page['items'] as $entry) {
                    $slug = (string) ($entry['slug'] ?? '');
                    if (
                        $slug === ''
                        || isset($connected[$slug])
                        || isset($seen[$slug])
                        || ($entry['no_auth'] ?? false) === true
                        || !$this->toolkits->isAvailable($slug)
                    ) {
                        continue;
                    }
                    if (count($items) === $limit) {
                        return ['items' => $items, 'more' => true];
                    }
                    $items[] = [
                        'slug' => $slug,
                        'label' => (string) ($entry['name'] ?? $this->toolkits->label($slug)),
                        'logo' => is_string($entry['logo'] ?? null) ? $entry['logo'] : null,
                    ];
                    $seen[$slug] = true;
                }
            } catch (\Throwable) {
                // Catalogue unavailable: return whatever suggestions were gathered.
            }

            if ($items !== []) {
                return ['items' => $items, 'more' => true];
            }
        }

        return ['items' => $items, 'more' => false];
    }

    /**
     * What a screen shows of a toolkit: what the catalogue stored when it was
     * opened, or Composio's description (cached a day) for one opened before.
     *
     * @return array{name:string, description:string, logo:?string, url:?string, category:?string, actions:?int}
     */
    private function profile(string $slug): array
    {
        if ($this->toolkits->isDescribed($slug)) {
            return ['name' => $this->toolkits->label($slug), 'description' => (string) $this->toolkits->description($slug),
                'logo' => $this->toolkits->logo($slug), 'url' => null, 'category' => $this->toolkits->category($slug), 'actions' => null];
        }

        return $this->directory->describe($slug);
    }

    /**
     * Opens a hosted authorization and returns where to send the person.
     *
     * The pending row is created before they leave: coming back is the only
     * signal we get, and without a row there would be nothing to complete.
     */
    public function start(
        UserEntity $user,
        WorkspaceEntity $workspace,
        string $toolkit,
        string $callbackUrl,
    ): string {
        $toolkit = $this->assertAvailable($toolkit);

        // The screen hides the button, but the address is guessable and the
        // consequence of getting here anyway is a real credential handed over
        // for an assistant that would never be allowed to use it.
        if (!$this->isGrantedFor($workspace)) {
            throw new DomainException('This plan does not include connected tools.');
        }

        // Resolve or create the Composio auth configuration BEFORE touching
        // any existing live connection: if this toolkit cannot be authorized
        // automatically (e.g. requires a custom OAuth app), an active
        // connection must never be revoked or deleted.
        $authConfig = $this->toolkits->authConfig($toolkit);
        if ($authConfig === null) {
            if (!$this->toolkits->isOpenAll()) {
                throw new ComposioAuthConfigRequiredException(
                    'This Composio toolkit has no auth configuration yet.'
                );
            }

            $authConfig = $this->directory->resolveAuthConfig($toolkit);
        }

        $connection = $this->find($user, $workspace, $toolkit);

        if ($connection !== null) {
            $connection = match ($connection->getState()) {
                // Nobody ever authorized these: a second attempt just starts
                // over. This is the ordinary case of someone who closed
                // Composio's page and came back to try again.
                ComposioConnectionState::PENDING,
                ComposioConnectionState::FAILED => $this->restart($connection),

                // A live credential exists at Composio for both of these, and
                // reconnecting means replacing it. Revoking first is what
                // stops the old one being stranded there with nothing here
                // left to point at it.
                ComposioConnectionState::ACTIVE,
                ComposioConnectionState::REVOKED => $this->discard($connection),
            };
        }

        if ($connection === null) {
            $connection = new ComposioConnectionEntity($workspace, $user, $toolkit);
            $this->connections->add($connection);
            $this->entityManager->flush();
        }

        $link = $this->accounts->createAuthorizationLink(
            (string) $user->getId(),
            $authConfig,
            $callbackUrl,
        );

        $accountId = $link['connected_account_id'];
        if ($accountId !== null) {
            $connection->reserve($accountId);
            $this->entityManager->flush();
        }

        return $link['redirect_url'];
    }

    /**
     * Reconciles the local row with Composio after the person comes back.
     *
     * Nothing is trusted from the return itself: the state is read from
     * Composio, so an abandoned or refused authorization does not become a
     * connection just because the browser landed back here.
     */
    public function complete(
        UserEntity $user,
        WorkspaceEntity $workspace,
        string $toolkit,
    ): bool {
        $toolkit = $this->assertAvailable($toolkit);
        $connection = $this->find($user, $workspace, $toolkit);

        if ($connection === null) {
            return false;
        }

        $account = $this->readAccount($connection, (string) $user->getId(), $toolkit);

        if ($account === null || !$account['active']) {
            $connection->fail();
            $this->entityManager->flush();

            return false;
        }

        $connection->activate($account['id']);
        $this->entityManager->flush();

        return true;
    }

    /**
     * Revokes at Composio first, then drops the local row.
     *
     * The opposite order would leave a live credential with nothing left here
     * to point at it.
     */
    public function disconnect(
        UserEntity $user,
        WorkspaceEntity $workspace,
        string $toolkit,
    ): void {
        $connection = $this->find($user, $workspace, $this->normalize($toolkit));

        if ($connection === null) {
            return;
        }

        $accountId = $connection->getConnectedAccountId();
        if ($accountId !== null) {
            $this->accounts->revoke($accountId);
        }

        $this->connections->remove($connection);
        $this->entityManager->flush();
    }

    private function restart(ComposioConnectionEntity $connection): ComposioConnectionEntity
    {
        $connection->restart();
        $this->entityManager->flush();

        return $connection;
    }

    /**
     * Drops a connection that may still hold a credential at Composio, so a
     * fresh one can be opened. Revoking first: the row is the only thing that
     * knows the account id, and removing it blind would leave the credential
     * alive with nothing here able to name it again.
     */
    private function discard(ComposioConnectionEntity $connection): null
    {
        $accountId = $connection->getConnectedAccountId();

        if ($accountId !== null) {
            $this->accounts->revoke($accountId);
        }

        $this->connections->remove($connection);
        $this->entityManager->flush();

        return null;
    }

    /** @return null|array{id:string,active:bool} */
    private function readAccount(
        ComposioConnectionEntity $connection,
        string $userId,
        string $toolkit,
    ): ?array {
        $accountId = $connection->getConnectedAccountId();

        if ($accountId !== null) {
            $account = $this->accounts->read($accountId);

            return $account['id'] === null
                ? null
                : ['id' => $account['id'], 'active' => $account['active']];
        }

        return $this->accounts->findForUser($userId, $toolkit);
    }

    private function find(
        UserEntity $user,
        WorkspaceEntity $workspace,
        string $toolkit,
    ): ?ComposioConnectionEntity {
        return $this->connections->findForUserAndToolkit(
            $workspace->getId(),
            $user->getId(),
            $toolkit,
        );
    }

    private function assertAvailable(string $toolkit): string
    {
        $toolkit = $this->normalize($toolkit);

        if (!$this->toolkits->isAvailable($toolkit)) {
            throw new DomainException('This Composio toolkit is not available.');
        }

        return $toolkit;
    }

    private function normalize(string $toolkit): string
    {
        return strtolower(trim($toolkit));
    }
}
