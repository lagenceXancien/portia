<?php

declare(strict_types=1);

namespace ClientPresentation\Infrastructure;

use Application;
use ClientPresentation\Domain\Repositories\ClientPresentationCommentRepositoryInterface;
use ClientPresentation\Domain\Repositories\ClientPresentationRecipientRepositoryInterface;
use ClientPresentation\Domain\Repositories\ClientPresentationRepositoryInterface;
use ClientPresentation\Infrastructure\Repositories\DoctrineOrm\ClientPresentationCommentRepository;
use ClientPresentation\Infrastructure\Repositories\DoctrineOrm\ClientPresentationRecipientRepository;
use ClientPresentation\Infrastructure\Repositories\DoctrineOrm\ClientPresentationRepository;
use Override;
use Shared\Infrastructure\BootstrapperInterface;

class ClientPresentationModuleBootstrapper implements BootstrapperInterface
{
    public function __construct(
        private Application $app
    ) {
    }

    #[Override]
    public function bootstrap(): void
    {
        $this->app->set(
            ClientPresentationRepositoryInterface::class,
            ClientPresentationRepository::class
        );
        $this->app->set(
            ClientPresentationRecipientRepositoryInterface::class,
            ClientPresentationRecipientRepository::class
        );
        $this->app->set(
            ClientPresentationCommentRepositoryInterface::class,
            ClientPresentationCommentRepository::class
        );
    }
}
