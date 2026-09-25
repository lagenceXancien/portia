<?php

declare(strict_types=1);

namespace User\Application\Services;

use Shared\Infrastructure\CommandBus\Dispatcher;
use Throwable;
use User\Application\Commands\CreateUserCommand;
use User\Domain\Exceptions\UserNotFoundException;
use User\Domain\Repositories\UserRepositoryInterface;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\Role;
use User\Domain\ValueObjects\Status;

/**
 * Creates the initial administrator account from environment variables.
 *
 * The provisioning is create-only: an existing account is never modified,
 * so restarting a container cannot reset a password or elevate a role.
 */
final class DefaultAdminProvisioner
{
    public const MIN_PASSWORD_LENGTH = 8;
    public const PRODUCTION_MIN_PASSWORD_LENGTH = 12;

    public function __construct(
        private UserRepositoryInterface $users,
        private Dispatcher $dispatcher,
    ) {
    }

    /**
     * @throws DefaultAdminConfigurationException
     */
    public function provision(
        string $environment,
        ?string $email,
        ?string $password,
        ?string $firstName,
        ?string $lastName,
    ): DefaultAdminProvisioningOutcome {
        $email = trim((string) $email);

        if ($email === '') {
            return DefaultAdminProvisioningOutcome::SKIPPED;
        }

        $this->assertValidConfiguration(
            $environment,
            $email,
            (string) $password,
            trim((string) $firstName),
            trim((string) $lastName),
        );

        try {
            $emailValue = new Email($email);
        } catch (Throwable) {
            throw new DefaultAdminConfigurationException(
                'ADMIN_EMAIL is not a valid email address.'
            );
        }

        try {
            $this->users->ofEmail($emailValue);

            return DefaultAdminProvisioningOutcome::ALREADY_EXISTS;
        } catch (UserNotFoundException) {
            // The account does not exist yet: create it below.
        }

        $command = new CreateUserCommand(
            $email,
            trim((string) $firstName),
            trim((string) $lastName),
        );
        $command->setPassword((string) $password);
        $command->setRole(Role::ADMIN->value);
        $command->setStatus(Status::ACTIVE->value);
        $command->setIsEmailVerified(true);

        $this->dispatcher->dispatch($command);

        return DefaultAdminProvisioningOutcome::CREATED;
    }

    /**
     * @throws DefaultAdminConfigurationException
     */
    private function assertValidConfiguration(
        string $environment,
        string $email,
        string $password,
        string $firstName,
        string $lastName,
    ): void {
        if ($firstName === '' || $lastName === '') {
            throw new DefaultAdminConfigurationException(
                'ADMIN_FIRST_NAME and ADMIN_LAST_NAME are required when ADMIN_EMAIL is set.'
            );
        }

        if ($password === '') {
            throw new DefaultAdminConfigurationException(
                'ADMIN_PASSWORD is required when ADMIN_EMAIL is set.'
            );
        }

        $isProduction = $environment === 'prod';
        $minLength = $isProduction
            ? self::PRODUCTION_MIN_PASSWORD_LENGTH
            : self::MIN_PASSWORD_LENGTH;

        if (mb_strlen($password) < $minLength) {
            throw new DefaultAdminConfigurationException(sprintf(
                'ADMIN_PASSWORD must contain at least %d characters.',
                $minLength
            ));
        }

        if (!$isProduction) {
            return;
        }

        if (mb_strtolower($password) === mb_strtolower($email)) {
            throw new DefaultAdminConfigurationException(
                'ADMIN_PASSWORD is too weak for a production environment.'
            );
        }
    }
}
