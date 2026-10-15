<?php

declare(strict_types=1);

namespace Access\Domain\ValueObjects;

enum AccessCapability: string
{
    case DISCOVER = 'discover';
    case READ = 'read';
    case DOWNLOAD = 'download';
    case USE = 'use';
    case COMMENT = 'comment';
    case EDIT = 'edit';
    case CREATE_CHILD = 'create_child';
    case MOVE = 'move';
    case SHARE = 'share';
    case PUBLISH = 'publish';
    case TRASH = 'trash';
    case RESTORE = 'restore';
    case PURGE = 'purge';
    case TRANSFER = 'transfer';

    public function minimumRole(): AccessRole
    {
        return match ($this) {
            self::DISCOVER,
            self::READ,
            self::DOWNLOAD,
            self::USE => AccessRole::VIEWER,
            self::COMMENT => AccessRole::COMMENTER,
            self::EDIT,
            self::CREATE_CHILD => AccessRole::EDITOR,
            self::MOVE,
            self::SHARE,
            self::PUBLISH,
            self::TRASH => AccessRole::MANAGER,
            self::RESTORE,
            self::PURGE,
            self::TRANSFER => AccessRole::OWNER,
        };
    }
}
