<?php

declare(strict_types=1);

namespace Microsoft\Application\TreeImport;

/** What the association did, or would do, for one folder of the tree. */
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
        public readonly string $type,
        public readonly string $folder,
        public readonly string $binding,
        public readonly string $detail = '',
    ) {
    }

    public function isProblem(): bool
    {
        return $this->folder === self::FOLDER_ERROR
            || in_array($this->binding, [self::BINDING_BLOCKED, self::BINDING_ERROR], true);
    }

    /** @return array<string, string> */
    public function toArray(): array
    {
        return [
            'label' => $this->label,
            'path' => $this->sharePointPath,
            'type' => $this->type,
            'folder' => $this->folder,
            'binding' => $this->binding,
            'detail' => $this->detail,
        ];
    }
}
