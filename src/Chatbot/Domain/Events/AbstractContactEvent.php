<?php

declare(strict_types=1);

namespace Chatbot\Domain\Events;

use Chatbot\Domain\Entities\ContactEntity;

abstract class AbstractContactEvent
{
    public function __construct(
        public readonly ContactEntity $contact
    ) {}
}
