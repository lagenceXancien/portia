<?php

declare(strict_types=1);

namespace Tests\Unit\Companion;

use Companion\Infrastructure\CompanionModuleBootstrapper;
use Companion\Infrastructure\CompanionReleases;
use Companion\Infrastructure\CompanionStore;
use Companion\Infrastructure\Listeners\ExpireComputerActions;
use Cron\Domain\Events\CronEvent;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Easy\EventDispatcher\Mapper\ArrayMapper;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\Uri;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Api\Companion\CompanionAccountRequestHandler;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\NullLogger;
use Ramsey\Uuid\Uuid;
use Shared\Infrastructure\Collections\ServiceCollectionInterface;
use Tests\Support\CompanionDatabase;
use Tests\Support\FakePresence;
use Tests\Support\RecordingSignal;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\ValueObjects\Name;

/** Where the action a parked Chat turn waits for stands: read only by its person, in its workspace; and its expiry. */
final class ParkedActionRouteTest extends TestCase
{
    use CompanionDatabase;

    private Connection $db;
    private CompanionStore $store;
    private RecordingSignal $signal;
    private UserEntity $yves;
    private WorkspaceEntity $workspace;
    private string $message;
    private string $action;

    protected function setUp(): void
    {
        $this->db = $this->companionDatabase();
        $this->yves = new UserEntity(new Email('yves@example.test'), new FirstName('Yves'), new LastName('Sieni'));
        $this->workspace = new WorkspaceEntity($this->yves, new Name('Agence'));
        $this->insertPerson($this->db, $this->yves);
        $this->db->insert('workspace', ['id' => $this->workspace->getId()->getValue()->getBytes()], ['id' => ParameterType::BINARY]);
        $this->signal = new RecordingSignal();
        $this->store = new CompanionStore($this->db, $this->signal, new FakePresence(), new NullLogger());

        $pairing = $this->store->createPairing('PC', 'windows', '0.6.0');
        $this->store->decidePairing($pairing['code'], $this->yves, true);
        $device = $this->store->deviceByToken($this->store->claimPairing($pairing['id'], $pairing['secret'])['token']);
        $this->message = Uuid::uuid4()->toString();
        $this->action = $this->store->enqueue($device, $this->workspace, $this->yves, 'Chat', 'write_file', ['path' => 'C:\\a.txt'], Uuid::uuid4()->toString(), $this->message, 'call-1');
    }

    public function testThePersonReadsWhereTheirParkedActionStands(): void
    {
        $response = $this->get($this->yves, $this->workspace, $this->message);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['id' => $this->action, 'kind' => 'write_file', 'status' => 'pending', 'decision' => null], json_decode((string) $response->getBody(), true));
        $this->assertSame('no-store', $response->getHeaderLine('Cache-Control'));
    }

    public function testSomeoneElseOrAnotherWorkspaceFindsNothing(): void
    {
        $someone = new UserEntity(new Email('other@example.test'), new FirstName('Other'), new LastName('Person'));

        $this->assertSame(404, $this->get($someone, $this->workspace, $this->message)->getStatusCode(), 'another person');
        $this->assertSame(404, $this->get($this->yves, new WorkspaceEntity($this->yves, new Name('Autre')), $this->message)->getStatusCode(), 'another workspace');
        $this->assertSame(404, $this->get($this->yves, null, $this->message)->getStatusCode(), 'no workspace');
        $this->assertSame(404, $this->get($this->yves, $this->workspace, Uuid::uuid4()->toString())->getStatusCode(), 'another message');
    }

    public function testEachCronRunGivesUpWhatNobodyFinished(): void
    {
        $this->db->executeStatement("UPDATE companion_action SET created_at = '2020-01-01 00:00:00'");
        $listener = new ExpireComputerActions($this->store, new NullLogger());
        $this->signal->calls = [];

        $listener(new CronEvent());
        $listener(new CronEvent());

        $this->assertSame('expired', $this->store->outcome($this->action)['status']);
        $this->assertSame(['user:' . $this->yves->getId()->getValue()->toString()], array_column($this->signal->calls, 1), 'the parked turn is rung once');
    }

    public function testTheModuleRunsTheExpiryAtEveryCronRun(): void
    {
        $this->db->executeStatement("UPDATE companion_action SET created_at = '2020-01-01 00:00:00'");
        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->willReturnCallback(fn (string $id): object => match ($id) {
            ExpireComputerActions::class => new ExpireComputerActions($this->store, new NullLogger()),
        });
        $events = new ArrayMapper($container);
        (new CompanionModuleBootstrapper($this->createMock(ServiceCollectionInterface::class), $events))->bootstrap();

        foreach ($events->getListenersForEvent(new CronEvent()) as $listener) {
            ($listener->getListener())(new CronEvent());
        }

        $this->assertSame('expired', $this->store->outcome($this->action)['status']);
    }

    private function get(UserEntity $user, ?WorkspaceEntity $workspace, string $message): ResponseInterface
    {
        $request = (new ServerRequest())
            ->withMethod('GET')
            ->withUri(new Uri('https://app.example.test/api/companion/messages/' . $message . '/action'))
            ->withAttribute(UserEntity::class, $user)
            ->withAttribute('id', $message);
        if ($workspace !== null) {
            $request = $request->withAttribute(WorkspaceEntity::class, $workspace);
        }

        return (new CompanionAccountRequestHandler($this->store, new CompanionReleases(sys_get_temp_dir() . '/no-companion-release')))->handle($request);
    }
}
