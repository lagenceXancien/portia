<?php

declare(strict_types=1);

use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Application\Commands\CreateUserCommand;
use User\Domain\Exceptions\UserNotFoundException;
use User\Domain\Repositories\UserRepositoryInterface;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\Password;
use User\Domain\ValueObjects\Role;

require __DIR__ . '/../bootstrap/autoload.php';

/** @var \Easy\Container\Container $container */
$container = require __DIR__ . '/../bootstrap/app.php';

$emailStr = env('ADMIN_EMAIL', 'ben.konate@infosoluces.ci');
$passwordStr = env('ADMIN_PASSWORD', 'password');
$firstNameStr = env('ADMIN_FIRST_NAME', 'Ben');
$lastNameStr = env('ADMIN_LAST_NAME', 'konate');

/** @var UserRepositoryInterface $userRepo */
$userRepo = $container->get(UserRepositoryInterface::class);

try {
    $existingUser = $userRepo->ofEmail(new Email($emailStr));
    echo "User {$emailStr} already exists. Updating to ADMIN...\n";
    $existingUser->setRole(Role::ADMIN);
    $token = $existingUser->getEmailVerificationToken();
    $existingUser->verifyEmail($token);
    $existingUser->setPassword(new Password($passwordStr));

    /** @var \Doctrine\ORM\EntityManagerInterface $em */
    $em = $container->get(\Doctrine\ORM\EntityManagerInterface::class);
    $em->flush();

    echo "Successfully updated existing user to ADMIN.\n";
    exit(0);
} catch (UserNotFoundException $th) {
    // User does not exist, create a new one
} catch (\Throwable $e) {
    echo "Error updating admin user: " . $e->getMessage() . "\n";
    echo $e->getTraceAsString() . "\n";
    exit(1);
}

$cmd = new CreateUserCommand($emailStr, $firstNameStr, $lastNameStr);
$cmd->setPassword($passwordStr);
$cmd->setRole(1); // ADMIN
$cmd->setStatus(1); // ACTIVE
$cmd->setIsEmailVerified(true);

/** @var Dispatcher $dispatcher */
$dispatcher = $container->get(Dispatcher::class);
$user = $dispatcher->dispatch($cmd);

/** @var \Doctrine\ORM\EntityManagerInterface $em */
$em = $container->get(\Doctrine\ORM\EntityManagerInterface::class);
$em->flush();

echo "Successfully created admin user: {$emailStr}\n";
