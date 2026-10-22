<?php

declare(strict_types=1);

namespace Microsoft\Application\TreeImport;

/** What the import did, or would do, for one folder of the tree. */
final class TreeImportLine
{
    public const FOLDER_EXISTS = 'exists';
    public const FOLDER_TO_CREATE = 'to create';
    public const FOLDER_CREATED = 'created';
    public const FOLDER_ERROR = 'error';

    public const BINDING_ALREADY = 'already bound';
    public const BINDING_TO_BIND = 'to bind';
    public const BINDING_BOUND = 'bound';
    public const BINDING_BLOCKED = 'blocked';
    public const BINDING_ERROR = 'error';
    public const BINDING_NONE = '-';

    public function __construct(
        public readonly string $label,
        public readonly string $sharePointPath,
        public readonly string $folder,
        public readonly string $binding,
        public readonly string $detail = '',
    ) {
    }

    public function isProblem(): bool
    {
        return in_array($this->folder, [self::FOLDER_ERROR], true)
            || in_array($this->binding, [self::BINDING_BLOCKED, self::BINDING_ERROR], true);
    }
}
