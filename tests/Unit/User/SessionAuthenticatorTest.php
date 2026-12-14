<?php

declare(strict_types=1);

namespace Tests\Unit\User;

use Application;
use DateTimeImmutable;
use Easy\Container\Container;
use Firebase\JWT\JWT;
use Microsoft\Application\Security\MicrosoftWorkspaceSessionContext;
use Microsoft\Application\Security\MicrosoftWorkspaceSessionGuard;
use Microsoft\Domain\Repositories\MicrosoftTenantConnectionRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftWorkspaceIdentityRepositoryInterface;
use Shared\Domain\ValueObjects\Id;
use Workspace\Domain\Exceptions\WorkspaceNotFoundException;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;
use PHPUnit\Framework\TestCase;
use Presentation\Cookies\UserCookie;
use Presentation\Jwt\UserJwt;
use ReflectionProperty;
use RuntimeException;
use Realtime\Application\ConnectionAttempt;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Application\Commands\ReadUserCommand;
use User\Domain\Entities\UserEntity;
use User\Domain\Exceptions\UserNotFoundException;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use User\Domain\ValueObjects\Status;
use User\Infrastructure\Realtime\SessionAuthenticator;

/** A signed-in browser listens on the event server with its session cookie, on its own person's channel only. */
final class SessionAuthenticatorTest extends TestCase
{
    private const SITE = 'https://app.example.test';
    private const STREAM = self::SITE . '/connection/uni_sse';

    private ?string $previousKey = null;

    /** @var array<string, UserEntity> */
    private array $people = [];

    private int $reads = 0;

    private bool $databaseAway = false;

    protected function setUp(): void
    {
        $this->previousKey = $_ENV['JWT_TOKEN'] ?? null;
        $_ENV['JWT_TOKEN'] = str_repeat('s', 32);

        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->method('dispatch')->willReturnCallback(function (object $command): UserEntity {
            self::assertInstanceOf(ReadUserCommand::class, $command);
            $this->reads++;
            if ($this->databaseAway) {
                throw new RuntimeException('database away');
            }

            return $this->people[(string) $command->id->getValue()] ?? throw new UserNotFoundException($command->id);
        });
        $container = new Container();
        $container->set(Dispatcher::class, $dispatcher);
        new Application($container);
    }

    protected function tearDown(): void
    {
        if ($this->previousKey === null) {
            unset($_ENV['JWT_TOKEN']);
        } else {
            $_ENV['JWT_TOKEN'] = $this->previousKey;
        }
    }

    public function testASessionFromTheSiteHearsExactlyTheChannelOfItsPerson(): void
    {
        $yves = $this->person('yves@example.test');
        $this->person('anna@example.test');

        $grant = $this->authenticator()->authenticate($this->attempt($this->cookie($yves)));

        $this->assertNotNull($grant);
        $id = (string) $yves->getId()->getValue();
        $this->assertSame(['user:' . $id], array_map(fn ($channel) => $channel->name(), $grant->channels));
        $this->assertStringStartsWith($id . '_' . $yves->getSessionVersion() . '_', $grant->identifier);
    }

    public function testTheSessionCookieIsFoundAmongTheOthers(): void
    {
        $yves = $this->person('yves@example.test');
        $header = 'locale=fr-FR; ' . UserCookie::name() . '=' . $this->token($yves) . '; csrf=abc';

        $this->assertNotNull($this->authenticator()->authenticate($this->attempt($header, self::SITE)));
    }

    /** @dataProvider foreignOrigins */
    public function testAPageFromAnywhereElseIsANoWithoutAQuery(?string $origin): void
    {
        $yves = $this->person('yves@example.test');

        $this->assertNull($this->authenticator()->authenticate($this->attempt($this->cookie($yves), $origin)));
        $this->assertSame(0, $this->reads);
    }

    /** @return iterable<string, array{?string}> */
    public static function foreignOrigins(): iterable
    {
        yield 'no origin' => [null];
        yield 'another site' => ['https://evil.example'];
        yield 'a sub-domain' => ['https://evil.app.example.test'];
        yield 'plain http' => ['http://app.example.test'];
        yield 'another port' => ['https://app.example.test:8443'];
        yield 'a longer name' => ['https://app.example.test.evil.example'];
        yield 'a trailing slash' => ['https://app.example.test/'];
        yield 'a sandboxed page' => ['null'];
        yield 'empty' => [''];
    }

    public function testThePortOfTheSiteIsPartOfItsOrigin(): void
    {
        $yves = $this->person('yves@example.test');
        $local = new SessionAuthenticator($this->dispatcher(), true, 'http://localhost:8000/connection/uni_sse');

        $this->assertNotNull($local->authenticate($this->attempt($this->cookie($yves), 'http://localhost:8000')));
        $this->assertNull($local->authenticate($this->attempt($this->cookie($yves), 'http://localhost')));
        $this->assertNull($local->authenticate($this->attempt($this->cookie($yves), 'http://127.0.0.1:8000')));
    }

    /** @dataProvider malformedCookies */
    public function testAnythingButASessionIsANoWithoutAQuery(string $header): void
    {
        $this->person('yves@example.test');
        $header = str_replace('{user}', UserCookie::name(), $header);

        $this->assertNull($this->authenticator()->authenticate($this->attempt($header, self::SITE)));
        $this->assertSame(0, $this->reads);
    }

    /** @return iterable<string, array{string}> */
    public static function malformedCookies(): iterable
    {
        yield 'no cookie' => [''];
        yield 'other cookies only' => ['locale=fr-FR; csrf=abc'];
        yield 'not a jwt' => ['{user}=hello'];
        yield 'two parts' => ['{user}=aaaa.bbbb'];
        yield 'odd characters' => ['{user}=aa+a.bb/b.cc=c'];
        yield 'far too long' => ['{user}=' . str_repeat('a', 3000) . '.' . str_repeat('b', 1100) . '.c'];
    }

    public function testACookieSignedWithAnotherKeyIsANoWithoutAQuery(): void
    {
        $yves = $this->person('yves@example.test');
        $forged = JWT::encode([
            'sub' => (string) $yves->getId()->getValue(),
            'iat' => time(),
            'jti' => 'x',
            'sv' => $yves->getSessionVersion(),
            'exp' => time() + 600,
        ], str_repeat('x', 32), 'HS256');

        $this->assertNull($this->authenticator()->authenticate($this->attempt(UserCookie::name() . '=' . $forged)));
        $this->assertSame(0, $this->reads);
    }

    /**
     * The JWT library reads the header before the signature: a crafted one makes it throw a TypeError. That
     * is a "no" like any forged cookie, not a failure that the event server would read as « later » (4001)
     * and that would cost a worker.
     *
     * @dataProvider craftedHeaders
     */
    public function testACraftedHeaderIsANoNotACrash(string $header): void
    {
        $this->person('yves@example.test');
        $token = rtrim(strtr(base64_encode($header), '+/', '-_'), '=') . '.e30.c2ln';

        $this->assertNull($this->authenticator()->authenticate($this->attempt(UserCookie::name() . '=' . $token)));
        $this->assertSame(0, $this->reads);
    }

    /** @return iterable<string, array{string}> */
    public static function craftedHeaders(): iterable
    {
        yield 'an algorithm that is a list' => ['{"alg":["x"]}'];
        yield 'a key id that is a list' => ['{"alg":"HS256","kid":[]}'];
    }

    public function testAnExpiredSessionIsANo(): void
    {
        $yves = $this->person('yves@example.test');
        $expired = (new UserJwt($yves, new DateTimeImmutable('-1 minute'), issuedAt: time() - 3600))->getJwtString();

        $this->assertNull($this->authenticator()->authenticate($this->attempt(UserCookie::name() . '=' . $expired)));
    }

    public function testASessionEndedByALogoutIsANo(): void
    {
        $yves = $this->person('yves@example.test');
        $cookie = $this->cookie($yves);
        $yves->revokeSessions();

        $this->assertNull($this->authenticator()->authenticate($this->attempt($cookie)));
    }

    public function testTheSessionOfAPersonWhoIsGoneIsANo(): void
    {
        $yves = $this->person('yves@example.test');
        $cookie = $this->cookie($yves);
        unset($this->people[(string) $yves->getId()->getValue()]);

        $this->assertNull($this->authenticator()->authenticate($this->attempt($cookie)));
    }

    public function testTheSessionOfSomeoneNoLongerActiveIsANo(): void
    {
        $yves = $this->person('yves@example.test');
        $yves->setStatus(Status::INACTIVE);

        $this->assertNull($this->authenticator()->authenticate($this->attempt($this->cookie($yves))));
    }

    /**
     * A legacy Microsoft session whose workspace was deleted: the guard cannot find the workspace. That is a
     * "no", not a failure answered « later » (4001) that would cost a worker at every reconnection.
     */
    public function testALegacyMicrosoftSessionWhoseWorkspaceIsGoneIsANo(): void
    {
        $yves = $this->person('yves@example.test');
        $workspace = new Id();
        $workspaces = $this->createMock(WorkspaceRepositoryInterface::class);
        $workspaces->expects(self::once())->method('ofId')->willThrowException(new WorkspaceNotFoundException($workspace));
        $container = Application::make(Application::class);
        $container->set('option.microsoft.sso.workspace_session_legacy', true);
        $container->set(MicrosoftWorkspaceSessionGuard::class, new MicrosoftWorkspaceSessionGuard(
            $this->createStub(MicrosoftWorkspaceIdentityRepositoryInterface::class),
            $this->createStub(MicrosoftTenantConnectionRepositoryInterface::class),
            $this->createStub(WorkspaceMembershipRepositoryInterface::class),
            $workspaces,
        ));
        $session = new UserJwt(
            $yves,
            600,
            authnSource: UserJwt::AUTHN_MICROSOFT,
            microsoftContext: new MicrosoftWorkspaceSessionContext(new Id(), $workspace, new Id(), 1, 1, 1, 1),
        );

        $grant = $this->authenticator()->authenticate($this->attempt(UserCookie::name() . '=' . $session->getJwtString()));

        $this->assertNull($grant);
    }

    public function testTheSessionOfSomeoneErasedIsANo(): void
    {
        $yves = $this->person('yves@example.test');
        (new ReflectionProperty(UserEntity::class, 'erasedAt'))->setValue($yves, new DateTimeImmutable());

        $this->assertNull($this->authenticator()->authenticate($this->attempt($this->cookie($yves))));
    }

    public function testWithTheEventServerOffEverySessionIsANoWithoutAQuery(): void
    {
        $yves = $this->person('yves@example.test');
        $off = new SessionAuthenticator($this->dispatcher(), false, self::STREAM);
        $grant = $this->authenticator()->authenticate($this->attempt($this->cookie($yves)));
        $this->reads = 0;

        $this->assertNull($off->authenticate($this->attempt($this->cookie($yves))));
        $this->assertFalse($off->mayContinue((string) $grant?->identifier));
        $this->assertSame(0, $this->reads);
    }

    public function testWithoutAStreamAddressNobodyIsLetIn(): void
    {
        $yves = $this->person('yves@example.test');
        $nowhere = new SessionAuthenticator($this->dispatcher(), true, '');

        $this->assertNull($nowhere->authenticate($this->attempt($this->cookie($yves), self::SITE)));
        $this->assertNull($nowhere->authenticate($this->attempt($this->cookie($yves), '')));
    }

    public function testAnOpenSessionMayStayConnected(): void
    {
        $yves = $this->person('yves@example.test');
        $grant = $this->authenticator()->authenticate($this->attempt($this->cookie($yves)));

        $this->assertTrue($this->authenticator()->mayContinue((string) $grant?->identifier));
    }

    public function testASessionEndedByALogoutMayNotStay(): void
    {
        $yves = $this->person('yves@example.test');
        $grant = $this->authenticator()->authenticate($this->attempt($this->cookie($yves)));
        $yves->revokeSessions();

        $this->assertFalse($this->authenticator()->mayContinue((string) $grant?->identifier));
    }

    public function testSomeoneNoLongerActiveMayNotStay(): void
    {
        $yves = $this->person('yves@example.test');
        $grant = $this->authenticator()->authenticate($this->attempt($this->cookie($yves)));
        $yves->setStatus(Status::INACTIVE);

        $this->assertFalse($this->authenticator()->mayContinue((string) $grant?->identifier));
    }

    public function testSomeoneErasedOrGoneMayNotStay(): void
    {
        $yves = $this->person('yves@example.test');
        $grant = $this->authenticator()->authenticate($this->attempt($this->cookie($yves)));
        (new ReflectionProperty(UserEntity::class, 'erasedAt'))->setValue($yves, new DateTimeImmutable());
        $this->assertFalse($this->authenticator()->mayContinue((string) $grant?->identifier));

        unset($this->people[(string) $yves->getId()->getValue()]);
        $this->assertFalse($this->authenticator()->mayContinue((string) $grant?->identifier));
    }

    public function testAConnectionMayNotOutliveTheCookieItWasOpenedWith(): void
    {
        $yves = $this->person('yves@example.test');
        $id = (string) $yves->getId()->getValue();
        $sv = $yves->getSessionVersion();

        $this->assertFalse($this->authenticator()->mayContinue($id . '_' . $sv . '_' . (time() - 1)));
        $this->assertTrue($this->authenticator()->mayContinue($id . '_' . $sv . '_' . (time() + 600)));
    }

    /** @dataProvider strangeNames */
    public function testANameThisAuthenticatorNeverGivesMayNotStayWithoutAQuery(string $identifier): void
    {
        $this->person('yves@example.test');

        $this->assertFalse($this->authenticator()->mayContinue($identifier));
        $this->assertSame(0, $this->reads);
    }

    /** @return iterable<string, array{string}> */
    public static function strangeNames(): iterable
    {
        $uuid = '0190a3f2-7c1e-7d4b-9a0e-1234567890ab';
        yield 'a uuid alone' => [$uuid];
        yield 'no end' => [$uuid . '_1'];
        yield 'upper case' => [strtoupper($uuid) . '_1_' . (time() + 600)];
        yield 'a computer id' => ['pc-42'];
        yield 'empty' => [''];
    }

    public function testADatabaseThatCannotAnswerIsAFailureNotANo(): void
    {
        $yves = $this->person('yves@example.test');
        $grant = $this->authenticator()->authenticate($this->attempt($this->cookie($yves)));
        $this->databaseAway = true;

        try {
            $this->authenticator()->mayContinue((string) $grant?->identifier);
            $this->fail('A database away is not a "no".');
        } catch (RuntimeException $failure) {
            $this->assertSame('database away', $failure->getMessage());
        }

        $this->expectException(RuntimeException::class);
        $this->authenticator()->authenticate($this->attempt($this->cookie($yves)));
    }

    public function testTheOriginOfTheSiteIsWrittenAsABrowserSendsIt(): void
    {
        $this->assertSame('https://app.example.test', SessionAuthenticator::originOf('https://App.Example.TEST/x'));
        $this->assertSame('https://app.example.test', SessionAuthenticator::originOf('https://app.example.test:443/x'));
        $this->assertSame('http://localhost:8000', SessionAuthenticator::originOf('http://localhost:8000/x'));
        $this->assertSame('http://[::1]:8000', SessionAuthenticator::originOf('http://[::1]:8000/x'));
        $this->assertNull(SessionAuthenticator::originOf(''));
        $this->assertNull(SessionAuthenticator::originOf('/connection/uni_sse'));
        $this->assertNull(SessionAuthenticator::originOf('ftp://app.example.test/x'));
    }

    private function authenticator(): SessionAuthenticator
    {
        return new SessionAuthenticator($this->dispatcher(), true, self::STREAM);
    }

    private function dispatcher(): Dispatcher
    {
        return Application::make(Dispatcher::class);
    }

    private function person(string $email): UserEntity
    {
        $person = new UserEntity(new Email($email), new FirstName('Yves'), new LastName('Sieni'));
        $this->people[(string) $person->getId()->getValue()] = $person;

        return $person;
    }

    private function token(UserEntity $person): string
    {
        return (new UserJwt($person, 600))->getJwtString();
    }

    private function cookie(UserEntity $person): string
    {
        return UserCookie::name() . '=' . $this->token($person);
    }

    private function attempt(string $cookie, ?string $origin = self::SITE): ConnectionAttempt
    {
        $headers = [];
        if ($cookie !== '') {
            $headers['Cookie'] = [$cookie];
        }
        if ($origin !== null) {
            $headers['Origin'] = [$origin];
        }

        return new ConnectionAttempt($headers);
    }
}
