<?php

declare(strict_types=1);

namespace Publication\Infrastructure;

use Application;
use Cron\Domain\Events\CronEvent;
use Easy\EventDispatcher\Mapper\ArrayMapper;
use Override;
use Publication\Domain\Repositories\PublicationPostRepositoryInterface;
use Publication\Domain\Repositories\PublicationSendRecipientRepositoryInterface;
use Publication\Domain\Repositories\PublicationSendRepositoryInterface;
use Publication\Domain\Repositories\PublicationSiteRepositoryInterface;
use Publication\Domain\Repositories\PublicationSubscriberRepositoryInterface;
use Publication\Infrastructure\DoctrineOrm\PublicationPostRepository;
use Publication\Infrastructure\DoctrineOrm\PublicationSendRecipientRepository;
use Publication\Infrastructure\DoctrineOrm\PublicationSendRepository;
use Publication\Infrastructure\DoctrineOrm\PublicationSiteRepository;
use Publication\Infrastructure\DoctrineOrm\PublicationSubscriberRepository;
use Publication\Infrastructure\Listeners\ProcessPublicationSends;
use Publication\Infrastructure\Listeners\PublishScheduledPosts;
use Shared\Infrastructure\BootstrapperInterface;

class PublicationModuleBootstrapper implements BootstrapperInterface
{
    public function __construct(
        private Application $app,
        private ArrayMapper $mapper,
    ) {
    }

    #[Override]
    public function bootstrap(): void
    {
        $this->app->set(PublicationSiteRepositoryInterface::class, PublicationSiteRepository::class);
        $this->app->set(PublicationPostRepositoryInterface::class, PublicationPostRepository::class);
        $this->app->set(PublicationSubscriberRepositoryInterface::class, PublicationSubscriberRepository::class);
        $this->app->set(PublicationSendRepositoryInterface::class, PublicationSendRepository::class);
        $this->app->set(PublicationSendRecipientRepositoryInterface::class, PublicationSendRecipientRepository::class);

        $this->mapper->addEventListener(CronEvent::class, PublishScheduledPosts::class);
        $this->mapper->addEventListener(CronEvent::class, ProcessPublicationSends::class);
    }
}
