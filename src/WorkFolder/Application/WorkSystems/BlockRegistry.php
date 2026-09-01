<?php

declare(strict_types=1);

namespace WorkFolder\Application\WorkSystems;

final class BlockRegistry
{
    public const SYSTEM_ROOT = 'system_root';
    public const PHASE = 'phase';
    public const TASK = 'task';
    public const CHECKLIST = 'checklist';
    public const NOTE = 'note';
    public const DOCUMENT = 'document';
    public const DELIVERABLE = 'deliverable';
    public const CONTACT_ROLE = 'contact_role';
    public const DEADLINE = 'deadline';
    public const DECISION = 'decision';
    public const RISK = 'risk';
    public const RESOURCE = 'resource';

    /**
     * @return array<int,array<string,mixed>>
     */
    public function definitions(): array
    {
        return [
            [
                'type' => self::SYSTEM_ROOT,
                'label' => 'System root',
                'description' => 'Main work system container.',
                'target' => 'work_folder.system',
            ],
            [
                'type' => self::PHASE,
                'label' => 'Phase',
                'description' => 'Major step or workstream inside the system.',
                'target' => 'work_folder.project',
            ],
            [
                'type' => self::TASK,
                'label' => 'Task',
                'description' => 'Concrete action to execute.',
                'target' => 'work_folder_task',
            ],
            [
                'type' => self::CHECKLIST,
                'label' => 'Checklist',
                'description' => 'Verification list or operational checklist.',
                'target' => 'work_folder_task',
            ],
            [
                'type' => self::NOTE,
                'label' => 'Note',
                'description' => 'Reusable context or memory.',
                'target' => 'work_folder_item.note',
            ],
            [
                'type' => self::DOCUMENT,
                'label' => 'Document',
                'description' => 'Document to draft, produce, review, or collect.',
                'target' => 'work_folder_task',
            ],
            [
                'type' => self::DELIVERABLE,
                'label' => 'Deliverable',
                'description' => 'Expected output or result.',
                'target' => 'work_folder_task',
            ],
            [
                'type' => self::CONTACT_ROLE,
                'label' => 'Contact role',
                'description' => 'Person or stakeholder role involved in the system.',
                'target' => 'work_folder_contact',
            ],
            [
                'type' => self::DEADLINE,
                'label' => 'Deadline',
                'description' => 'Important date or milestone.',
                'target' => 'work_folder_task',
            ],
            [
                'type' => self::DECISION,
                'label' => 'Decision',
                'description' => 'Decision to make or remember.',
                'target' => 'work_folder_item.note',
            ],
            [
                'type' => self::RISK,
                'label' => 'Risk',
                'description' => 'Risk, blocker, or watch point.',
                'target' => 'work_folder_item.note',
            ],
            [
                'type' => self::RESOURCE,
                'label' => 'Resource',
                'description' => 'Reference, source, file, or useful link to attach later.',
                'target' => 'work_folder_item.note',
            ],
        ];
    }

    /**
     * @return array<int,string>
     */
    public function types(): array
    {
        return array_map(
            static fn(array $definition): string => $definition['type'],
            $this->definitions()
        );
    }

    public function has(string $type): bool
    {
        return in_array($type, $this->types(), true);
    }

    /**
     * @return array<int,string>
     */
    public function taskBackedTypes(): array
    {
        return [
            self::TASK,
            self::CHECKLIST,
            self::DOCUMENT,
            self::DELIVERABLE,
            self::DEADLINE,
        ];
    }

    /**
     * @return array<int,string>
     */
    public function itemBackedTypes(): array
    {
        return [
            self::NOTE,
            self::DECISION,
            self::RISK,
            self::RESOURCE,
        ];
    }
}
