<?php

declare(strict_types=1);

namespace User\Infrastructure;

use Application;
use Override;
use Shared\Infrastructure\BootstrapperInterface;
use User\Domain\Repositories\AdminRoleRepositoryInterface;
use User\Infrastructure\Repositories\DoctrineOrm\AdminRoleRepository;

/** Wires the back-office roles (custom admin roles, lot 1, 22/10). */
class AdminRoleBootstrapper implements BootstrapperInterface
{
    public function __construct(private Application $app)
    {
    }

    #[Override]
    public function bootstrap(): void
    {
        $this->app->set(AdminRoleRepositoryInterface::class, AdminRoleRepository::class);
    }
}
