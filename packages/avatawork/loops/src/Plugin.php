<?php

declare(strict_types=1);

namespace Avatawork\Loops;

use Cron\Domain\Events\CronEvent;
use Easy\EventDispatcher\Mapper\ArrayMapper;
use Easy\Router\Mapper\AttributeMapper;
use Plugin\Domain\Context;
use Plugin\Domain\PluginInterface;
use Twig\Loader\FilesystemLoader;
use User\Domain\Events\EmailVerifiedEvent;
use User\Domain\Events\UserCreatedEvent;
use User\Domain\Events\UserEmailUpdatedEvent;
use User\Domain\Events\UserUpdatedEvent;

class Plugin implements PluginInterface
{
    public function __construct(
        private FilesystemLoader $loader,
        private AttributeMapper $mapper,
        private ArrayMapper $eventMapper,
    ) {}

    public function boot(Context $context): void
    {
        // Add template path
        $this->loader->addPath(__DIR__, 'loops');

        // Add path to the router mapper
        $this->mapper->addPath(__DIR__);

        // Register event listeners
        $this->eventMapper->addEventListener(
            CronEvent::class,
            SyncContacts::class
        );

        $pushEvents = [
            UserCreatedEvent::class,
            UserUpdatedEvent::class,
            EmailVerifiedEvent::class,
            UserEmailUpdatedEvent::class,
        ];

        foreach ($pushEvents as $event) {
            $this->eventMapper->addEventListener(
                $event,
                PushContact::class
            );
        }
    }
}
