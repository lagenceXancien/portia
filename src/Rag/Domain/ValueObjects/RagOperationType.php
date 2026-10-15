<?php

declare(strict_types=1);

namespace Rag\Domain\ValueObjects;

enum RagOperationType: string
{
    case UPSERT_FILE = 'upsert_file';
    case DELETE_FILE = 'delete_file';
    case RECONCILE = 'reconcile';
}
