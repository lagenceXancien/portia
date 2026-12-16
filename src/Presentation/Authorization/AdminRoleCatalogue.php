<?php

declare(strict_types=1);

namespace Presentation\Authorization;

use User\Domain\ValueObjects\AdminPermission;

/**
 * The rights as the roles screen shows them (custom admin roles, lot 3): a
 * table per section of the admin menu, one row per module with its « view »
 * and « manage » keys, then the sensitive actions with a sentence each.
 * English wording; the templates translate it with the « admin-permission »
 * context and __().
 */
final class AdminRoleCatalogue
{
    /**
     * @return array{
     *     sections: list<array{label: string, modules: list<array{label: string, view: string, manage: string}>}>,
     *     sensitive: list<array{key: string, label: string, help: string}>
     * }
     */
    public function describe(): array
    {
        $sections = [];
        foreach (AdminPermission::SECTIONS as $label => $modules) {
            $rows = [];
            foreach ($modules as $module) {
                $rows[] = [
                    'label' => AdminPermission::LABELS[$module],
                    'view' => 'admin.' . $module . '.view',
                    'manage' => 'admin.' . $module . '.manage',
                ];
            }
            $sections[] = ['label' => $label, 'modules' => $rows];
        }

        $sensitive = [];
        foreach (AdminPermission::SENSITIVE as $key) {
            $sensitive[] = [
                'key' => $key,
                'label' => AdminPermission::LABELS[$key],
                'help' => AdminPermission::HELP[$key],
            ];
        }

        return ['sections' => $sections, 'sensitive' => $sensitive];
    }
}
