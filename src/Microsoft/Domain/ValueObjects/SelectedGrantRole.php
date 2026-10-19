<?php

declare(strict_types=1);

namespace Microsoft\Domain\ValueObjects;

enum SelectedGrantRole: string
{
    case READ = 'read';
    case WRITE = 'write';
}
