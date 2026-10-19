<?php

declare(strict_types=1);

namespace Access\Domain\ValueObjects;

use DomainException;

enum AccessRole: string
{
    case VIEWER = 'viewer';
    case COMMENTER = 'commenter';
    case EDITOR = 'editor';
    case MANAGER = 'manager';
    case OWNER = 'owner';
    case ADMIN = 'admin';

    public function level(): int
    {
        return match ($this) {
            self::VIEWER => 10,
            self::COMMENTER => 20,
            self::EDITOR => 30,
            self::MANAGER => 40,
            self::OWNER => 50,
            self::ADMIN => 60,
        };
    }

    public function includes(self $required): bool
    {
        return $this->level() >= $required->level();
    }

    public static function highest(?self $first, ?self $second): ?self
    {
        if ($first === null) {
            return $second;
        }

        if ($second === null) {
            return $first;
        }

        return $first->level() >= $second->level() ? $first : $second;
    }

    public function asWorkspaceGrant(): self
    {
        if ($this->level() > self::EDITOR->level()) {
            throw new DomainException('Workspace access cannot be greater than editor.');
        }

        return $this;
    }

    public function asStoredGrant(): self
    {
        if ($this === self::OWNER || $this === self::ADMIN) {
            throw new DomainException('Owner and admin roles are derived and cannot be stored as grants.');
        }

        return $this;
    }

    public function asLinkedRole(): self
    {
        return $this->level() > self::EDITOR->level() ? self::EDITOR : $this;
    }
}
