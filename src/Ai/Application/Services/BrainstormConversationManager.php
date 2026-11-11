<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\ExternalId;
use Ai\Domain\ValueObjects\Title;
use Shared\Domain\ValueObjects\Id;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Opens or creates the persistent conversation behind a Brainstorm surface.
 */
final class BrainstormConversationManager
{
    /** @var array<string,string> */
    private const MODULES = [
        'imagine' => 'Images',
        'video' => 'Videos',
        'composer' => 'Music tracks',
        'chat' => 'Side conversation',
        'processes' => 'Processes',
    ];

    /** Labels of titles written before English became the source text. */
    private const LEGACY_LABELS = [
        'chat' => 'Discussion annexe',
    ];

    /** @var list<string> */
    private const CONTEXT_SCOPED = ['chat'];

    public function __construct(
        private LibraryItemRepositoryInterface $libraryItems,
        private AiContextAccessService $contextAccess,
    ) {
    }

    public function supports(string $module): bool
    {
        return array_key_exists($module, self::MODULES);
    }

    public function requiresContext(string $module): bool
    {
        return in_array($module, self::CONTEXT_SCOPED, true);
    }

    /**
     * @return array{conversation:ConversationEntity,created:bool}|null
     */
    public function open(
        string $module,
        string $contextId,
        WorkspaceEntity $workspace,
        UserEntity $user,
    ): ?array {
        $state = $this->prepare($module, $contextId, $workspace, $user);
        if ($state === null) {
            return null;
        }

        if ($state['existing'] instanceof ConversationEntity) {
            $this->libraryItems->flush();

            return [
                'conversation' => $state['existing'],
                'created' => false,
            ];
        }

        return $this->create($module, $workspace, $user, $state);
    }

    /**
     * @return array{conversation:ConversationEntity,created:bool}|null
     */
    public function startNew(
        string $module,
        string $contextId,
        WorkspaceEntity $workspace,
        UserEntity $user,
    ): ?array {
        $state = $this->prepare($module, $contextId, $workspace, $user);
        if ($state === null) {
            return null;
        }

        $state['existing']?->setExternalId(new ExternalId());

        return $this->create($module, $workspace, $user, $state);
    }

    /**
     * @return array{
     *   externalId:ExternalId,
     *   context:?ConversationEntity,
     *   existing:?ConversationEntity
     * }|null
     */
    private function prepare(
        string $module,
        string $contextId,
        WorkspaceEntity $workspace,
        UserEntity $user,
    ): ?array {
        $resolved = $this->resolveContext(
            $module,
            $contextId,
            $workspace,
            $user,
        );
        if (!$resolved['valid']) {
            return null;
        }

        $context = $resolved['conversation'];
        $externalId = $this->workspaceExternalId($module, $workspace, $user, $context);
        $existing = $this->existingConversation(
            $externalId,
            $this->legacyExternalId($module, $user, $context),
            $workspace,
            $user,
        );

        return compact('externalId', 'context', 'existing');
    }

    /**
     * @return array{valid:bool,conversation:?ConversationEntity}
     */
    private function resolveContext(
        string $module,
        string $contextId,
        WorkspaceEntity $workspace,
        UserEntity $user,
    ): array {
        if (!$this->requiresContext($module)) {
            return ['valid' => true, 'conversation' => null];
        }

        try {
            $found = $this->libraryItems->ofId(new Id($contextId));
        } catch (Throwable) {
            return ['valid' => false, 'conversation' => null];
        }

        if (
            !$found instanceof ConversationEntity
            || !$this->contextAccess->canReadConversation($user, $workspace, $found)
        ) {
            return ['valid' => false, 'conversation' => null];
        }

        return ['valid' => true, 'conversation' => $found];
    }

    private function workspaceExternalId(
        string $module,
        WorkspaceEntity $workspace,
        UserEntity $user,
        ?ConversationEntity $context,
    ): ExternalId {
        if ($context instanceof ConversationEntity) {
            return new ExternalId(sprintf(
                'brainstorm:%s:workspace:%s:context:%s:user:%s',
                $module,
                $workspace->getId(),
                $context->getId(),
                $user->getId(),
            ));
        }

        return new ExternalId(sprintf(
            'brainstorm:%s:workspace:%s:user:%s',
            $module,
            $workspace->getId(),
            $user->getId(),
        ));
    }

    private function legacyExternalId(
        string $module,
        UserEntity $user,
        ?ConversationEntity $context,
    ): ExternalId {
        return new ExternalId($context instanceof ConversationEntity
            ? sprintf('brainstorm:%s:%s:user:%s', $module, $context->getId(), $user->getId())
            : sprintf('brainstorm:%s:user:%s', $module, $user->getId()));
    }

    private function existingConversation(
        ExternalId $externalId,
        ExternalId $legacyExternalId,
        WorkspaceEntity $workspace,
        UserEntity $user,
    ): ?ConversationEntity {
        $existing = $this->ownedConversationOfExternalId(
            $externalId,
            $workspace,
            $user,
        );
        if ($existing instanceof ConversationEntity) {
            return $existing;
        }

        $legacy = $this->ownedConversationOfExternalId(
            $legacyExternalId,
            $workspace,
            $user,
        );
        $legacy?->setExternalId($externalId);

        return $legacy;
    }

    private function ownedConversationOfExternalId(
        ExternalId $externalId,
        WorkspaceEntity $workspace,
        UserEntity $user,
    ): ?ConversationEntity {
        try {
            $found = $this->libraryItems->ofExternalId($externalId);
        } catch (LibraryItemNotFoundException) {
            return null;
        }

        if (
            !$found instanceof ConversationEntity
            || !$found->getWorkspace()->getId()->equals($workspace->getId())
            || !$found->getUser()->getId()->equals($user->getId())
        ) {
            return null;
        }

        return $found;
    }

    /**
     * @param array{
     *   externalId:ExternalId,
     *   context:?ConversationEntity,
     *   existing:?ConversationEntity
     * } $state
     * @return array{conversation:ConversationEntity,created:bool}
     */
    private function create(
        string $module,
        WorkspaceEntity $workspace,
        UserEntity $user,
        array $state,
    ): array {
        $context = $state['context'];
        $conversation = new ConversationEntity($workspace, $user);
        $conversation->setExternalId($state['externalId']);
        $conversation->setTitle(new Title($this->titleFor($module, $context)));
        $conversation->addMeta('brainstorm_module', $module);

        if ($context instanceof ConversationEntity) {
            $conversation->addMeta('brainstorm_context_id', (string) $context->getId());
            $folder = $context->getWorkFolder();
            if (
                $folder !== null
                && $this->contextAccess->canReadWorkFolder($user, $workspace, $folder)
            ) {
                $conversation->setWorkFolder($folder);
            }
        }

        $this->libraryItems->add($conversation);
        $this->libraryItems->flush();

        return ['conversation' => $conversation, 'created' => true];
    }

    private function titleFor(string $module, ?ConversationEntity $context): string
    {
        if (!$context instanceof ConversationEntity) {
            return sprintf('Brainstorm - %s', __(self::MODULES[$module]));
        }

        $label = __(self::MODULES[$module]);
        $source = trim((string) ($context->getTitle()->value ?? ''));
        if ($source === '' || $this->isLabelled($source, [$label, self::MODULES[$module], self::LEGACY_LABELS[$module] ?? null])) {
            return $source === '' ? $label : $source;
        }

        return sprintf('%s - %s', $label, $source);
    }

    /** @param list<?string> $labels */
    private function isLabelled(string $title, array $labels): bool
    {
        foreach ($labels as $label) {
            if ($label !== null && str_starts_with($title, $label . ' - ')) {
                return true;
            }
        }

        return false;
    }
}
