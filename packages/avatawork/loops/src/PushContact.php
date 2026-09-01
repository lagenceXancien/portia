<?php

declare(strict_types=1);

namespace Avatawork\Loops;

use Easy\Container\Attributes\Inject;
use Throwable;
use User\Domain\Events\EmailVerifiedEvent;
use User\Domain\Events\UserCreatedEvent;
use User\Domain\Events\UserEmailUpdatedEvent;
use User\Domain\Events\UserUpdatedEvent;

class PushContact
{
    public function __construct(
        private Api $api,

        #[Inject('option.loops.auto_sync')]
        private bool $autoSync = false,
    ) {}

    public function __invoke(
        UserCreatedEvent|UserUpdatedEvent|EmailVerifiedEvent|UserEmailUpdatedEvent $event
    ) {
        if (!$this->autoSync) {
            return;
        }

        try {
            $this->api->pushContact($event->user);
        } catch (Throwable) {
            // Do nothing
        }
    }
}
