<?php

declare(strict_types=1);

namespace Tests\Unit\User;

use PHPUnit\Framework\TestCase;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Application\Commands\CreateUserCommand;
use User\Application\Services\DefaultAdminConfigurationException;
use User\Application\Services\DefaultAdminProvisioner;
use User\Application\Services\DefaultAdminProvisioningOutcome;
use User\Domain\Entities\UserEntity;
use User\Domain\Exceptions\InvalidPasswordException;
use User\Domain\Exceptions\UserNotFoundException;
use User\Domain\Repositories\UserRepositoryInterface;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use User\Domain\ValueObjects\Password;
use User\Domain\ValueObjects\Role;
use User\Domain\ValueObjects\Status;

final class DefaultAdminProvisionerTest extends TestCase
{
    private const EMAIL = 'admin@example.test';
    private const STRONG_PASSWORD = 'Correct-Horse-Battery-42';

    public function testEmptyEmailSkipsProvisioning(): void
    {
        $users = $this->createMock(UserRepositoryInterface::class);
        $users->expects(self::never())->method('ofEmail');
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');

        $outcome = (new DefaultAdminProvisioner($users, $dispatcher))
            ->provision('prod', '  ', null, null, null);

        self::assertSame(DefaultAdminProvisioningOutcome::SKIPPED, $outcome);
    }

    public function testMissingAccountIsCreatedAsVerifiedActiveAdmin(): void
    {
        $users = $this->createMock(UserRepositoryInterface::class);
        $users->method('ofEmail')->willThrowException(
            new UserNotFoundException(new Email(self::EMAIL))
        );

        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::once())
            ->method('dispatch')
            ->with(self::callback(
                static function (object $cmd): bool {
                    return $cmd instanceof CreateUserCommand
                        && $cmd->email->value === self::EMAIL
                        && $cmd->firstName->value === 'Initial'
                        && $cmd->lastName->value === 'Admin'
                        && $cmd->password?->value === self::STRONG_PASSWORD
                        && $cmd->role === Role::ADMIN
                        && $cmd->status === Status::ACTIVE
                        && $cmd->isEmailVerified?->value === true;
                }
            ));

        $outcome = (new DefaultAdminProvisioner($users, $dispatcher))
            ->provision('prod', self::EMAIL, self::STRONG_PASSWORD, 'Initial', 'Admin');

        self::assertSame(DefaultAdminProvisioningOutcome::CREATED, $outcome);
    }

    public function testRestartNeverRewritesAnExistingAccount(): void
    {
        $existing = new UserEntity(
            new Email(self::EMAIL),
            new FirstName('Initial'),
            new LastName('Admin')
        );
        $existing->setRole(Role::USER);
        $existing->setPassword(new Password('Changed-by-the-admin-2026'));

        $users = $this->createMock(UserRepositoryInterface::class);
        $users->method('ofEmail')->willReturn($existing);
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');

        $outcome = (new DefaultAdminProvisioner($users, $dispatcher))
            ->provision('prod', self::EMAIL, self::STRONG_PASSWORD, 'Initial', 'Admin');

        self::assertSame(DefaultAdminProvisioningOutcome::ALREADY_EXISTS, $outcome);
        self::assertTrue(
            $existing->verifyPassword(new Password('Changed-by-the-admin-2026'))
        );
        self::assertSame(Role::USER, $existing->getRole());

        $this->expectException(InvalidPasswordException::class);
        $existing->verifyPassword(new Password(self::STRONG_PASSWORD));
    }

    /**
     * @dataProvider unsafeProductionConfigurations
     */
    public function testUnsafeProductionConfigurationIsRefused(
        ?string $password,
        ?string $firstName,
        ?string $lastName,
    ): void {
        $users = $this->createMock(UserRepositoryInterface::class);
        $users->expects(self::never())->method('ofEmail');
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');

        $this->expectException(DefaultAdminConfigurationException::class);

        (new DefaultAdminProvisioner($users, $dispatcher))
            ->provision('prod', self::EMAIL, $password, $firstName, $lastName);
    }

    /**
     * @return iterable<string, array{?string, ?string, ?string}>
     */
    public static function unsafeProductionConfigurations(): iterable
    {
        yield 'missing password' => [null, 'Initial', 'Admin'];
        yield 'empty password' => ['', 'Initial', 'Admin'];
        yield 'default "password"' => ['password', 'Initial', 'Admin'];
        yield 'too short for production' => ['Abcdef-1234', 'Initial', 'Admin'];
        yield 'password equals email' => [strtoupper(self::EMAIL), 'Initial', 'Admin'];
        yield 'missing first name' => [self::STRONG_PASSWORD, '', 'Admin'];
        yield 'missing last name' => [self::STRONG_PASSWORD, 'Initial', null];
    }

    public function testInvalidEmailIsRefused(): void
    {
        $users = $this->createMock(UserRepositoryInterface::class);
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');

        $this->expectException(DefaultAdminConfigurationException::class);

        (new DefaultAdminProvisioner($users, $dispatcher))
            ->provision('prod', 'not-an-email', self::STRONG_PASSWORD, 'Initial', 'Admin');
    }

    public function testNonProductionAcceptsTheApplicationMinimumLength(): void
    {
        $users = $this->createMock(UserRepositoryInterface::class);
        $users->method('ofEmail')->willThrowException(
            new UserNotFoundException(new Email(self::EMAIL))
        );
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::once())->method('dispatch');

        $outcome = (new DefaultAdminProvisioner($users, $dispatcher))
            ->provision('dev', self::EMAIL, 'Abcd-123', 'Initial', 'Admin');

        self::assertSame(DefaultAdminProvisioningOutcome::CREATED, $outcome);
    }

    public function testNonProductionStillRejectsTooShortPasswords(): void
    {
        $users = $this->createMock(UserRepositoryInterface::class);
        $dispatcher = $this->createMock(Dispatcher::class);

        $this->expectException(DefaultAdminConfigurationException::class);

        (new DefaultAdminProvisioner($users, $dispatcher))
            ->provision('dev', self::EMAIL, 'short', 'Initial', 'Admin');
    }

    public function testErrorMessagesNeverContainThePassword(): void
    {
        $users = $this->createMock(UserRepositoryInterface::class);
        $dispatcher = $this->createMock(Dispatcher::class);
        $secret = 'Tiny-9';

        try {
            (new DefaultAdminProvisioner($users, $dispatcher))
                ->provision('prod', self::EMAIL, $secret, 'Initial', 'Admin');
            self::fail('A short production password must be refused.');
        } catch (DefaultAdminConfigurationException $e) {
            self::assertStringNotContainsString($secret, $e->getMessage());
        }
    }
}
