<?php

declare(strict_types=1);

namespace Ai\Domain\Exceptions;

final class KnowledgeModelNotApprovedException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('This conversation contains internal knowledge. Choose a model your organization allows.');
    }
}
