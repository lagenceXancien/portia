<?php

declare(strict_types=1);

namespace Tests\Unit\User;

use Application;
use Easy\Container\Container;
use PHPUnit\Framework\TestCase;
use Realtime\Application\ConnectionAuthenticatorInterface;
use Shared\Infrastructure\Collections\ServiceCollection;
use User\Infrastructure\Realtime\SessionAuthenticator;
use User\Infrastructure\SSO\IdentityProviderFactory;
use User\Infrastructure\UserModuleBootstrapper;

/** The event server knows a signed-in browser by the kind « session », registered by the User module. */
final class UserRealtimeRegistrationTest extends TestCase
{
    public function testTheUserModuleLetsSignedInBrowsersInUnderSession(): void
    {
        $container = new Container();
        $services = new ServiceCollection($container);

        (new UserModuleBootstrapper(
            $this->createStub(Application::class),
            new IdentityProviderFactory($container),
            $services,
        ))->bootstrap();

        $registered = (fn (): array => $this->services)->call($services);
        self::assertSame(
            ['session' => SessionAuthenticator::class],
            $registered[ConnectionAuthenticatorInterface::class] ?? null,
        );
    }
}
