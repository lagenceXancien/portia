<?php

declare(strict_types=1);

namespace Preset\Application\Services;

use Preset\Domain\Repositories\PresetRepositoryInterface;
use Preset\Domain\ValueObjects\Scope;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

class PromptKitPlanService
{
    public function __construct(
        private PresetRepositoryInterface $presetRepo,
    ) {}

    public function isEnabled(WorkspaceEntity $workspace): bool
    {
        return (bool) $this->getWriterConfigValue($workspace, 'isEnabled', false);
    }

    public function getCustomTemplatesLimit(WorkspaceEntity $workspace): ?int
    {
        return $this->normalizeNullableInt(
            $this->getWriterConfigValue($workspace, 'customTemplatesLimit')
        );
    }

    public function allowsWorkspaceTemplates(WorkspaceEntity $workspace): bool
    {
        return (bool) $this->getWriterConfigValue(
            $workspace,
            'workspaceTemplatesEnabled',
            false
        );
    }

    public function canCreateTemplate(
        WorkspaceEntity $workspace,
        UserEntity $user,
    ): bool {
        $limit = $this->getCustomTemplatesLimit($workspace);
        if ($limit === null) {
            return true;
        }

        return $this->countOwnedTemplates($workspace, $user) < $limit;
    }

    public function countOwnedTemplates(
        WorkspaceEntity $workspace,
        UserEntity $user,
    ): int {
        $privateCount = $this->presetRepo
            ->filterByWorkspace($workspace)
            ->filterByUser($user)
            ->filterByScope(Scope::USER)
            ->count();

        $workspaceCount = $this->presetRepo
            ->filterByWorkspace($workspace)
            ->filterByUser($user)
            ->filterByScope(Scope::WORKSPACE)
            ->count();

        return $privateCount + $workspaceCount;
    }

    private function getWriterConfig(WorkspaceEntity $workspace): array|object|null
    {
        return $workspace->getSubscription()?->getPlan()->getConfig()->writer ?? null;
    }

    private function getWriterConfigValue(
        WorkspaceEntity $workspace,
        string $property,
        mixed $default = null,
    ): mixed {
        $writer = $this->getWriterConfig($workspace);

        if (!$writer) {
            return $default;
        }

        foreach ([$property, $this->camelToSnake($property)] as $key) {
            if (is_array($writer) && array_key_exists($key, $writer)) {
                return $writer[$key];
            }

            if (is_object($writer) && property_exists($writer, $key)) {
                return $writer->{$key};
            }
        }

        return $default;
    }

    private function normalizeNullableInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (int) $value;
    }

    private function camelToSnake(string $value): string
    {
        return strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $value));
    }
}
