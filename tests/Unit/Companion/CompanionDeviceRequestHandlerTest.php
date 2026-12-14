<?php

declare(strict_types=1);

namespace Tests\Unit\Companion;

use Companion\Infrastructure\CompanionStore;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\Uri;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Api\Companion\CompanionDeviceRequestHandler;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\NullLogger;
use Tests\Support\CompanionDatabase;
use Tests\Support\FakePresence;
use Tests\Support\RecordingSignal;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\ValueObjects\Name;

/** What a linked computer is answered: where to listen, and its actions read at once when it was rung. */
final class CompanionDeviceRequestHandlerTest extends TestCase
{
    use CompanionDatabase;

    private const STREAM = 'https://app.example.test/connection/uni_sse';

    private Connection $db;
    private CompanionStore $store;
    private UserEntity $yves;
    private string $token;
    private array $device;

    protected function setUp(): void
    {
        $this->db = $this->companionDatabase();
        $this->store = new CompanionStore($this->db, new RecordingSignal(), new FakePresence(), new NullLogger());
        $this->yves = new UserEntity(new Email('yves@example.test'), new FirstName('Yves'), new LastName('Sieni'));
        $this->insertPerson($this->db, $this->yves);

        $pairing = $this->store->createPairing('PC', 'windows', '0.6.0');
        $this->store->decidePairing($pairing['code'], $this->yves, true);
        $this->token = $this->store->claimPairing($pairing['id'], $pairing['secret'])['token'];
        $this->device = $this->store->deviceByToken($this->token);
    }

    public function testWithTheEventServerOnHelloSaysWhereToListen(): void
    {
        $hello = $this->json($this->call(new CompanionDeviceRequestHandler($this->store, true, self::STREAM), 'POST', '/api/companion/hello'));

        $this->assertSame(['url' => self::STREAM], $hello['stream']);
        $this->assertSame(['device', 'account', 'stream'], array_keys($hello));
    }

    public function testWithTheEventServerOffHelloSaysNothingAndTheComputerKeepsAsking(): void
    {
        $off = $this->json($this->call(new CompanionDeviceRequestHandler($this->store, false, self::STREAM), 'POST', '/api/companion/hello'));
        $noAddress = $this->json($this->call(new CompanionDeviceRequestHandler($this->store, true, ''), 'POST', '/api/companion/hello'));

        $this->assertSame(['device', 'account'], array_keys($off));
        $this->assertSame(['device', 'account'], array_keys($noAddress));
    }

    public function testRungTheComputerIsAnsweredAtOnceWithOrWithoutAnAction(): void
    {
        $handler = new CompanionDeviceRequestHandler($this->store, true, self::STREAM);

        $started = microtime(true);
        $nothing = $this->call($handler, 'GET', '/api/companion/actions/next', ['wait' => '0']);
        $this->assertSame(204, $nothing->getStatusCode());
        $this->assertLessThan(0.5, microtime(true) - $started, 'no 25-second wait');

        $workspace = new WorkspaceEntity($this->yves, new Name('Agence'));
        $id = $this->store->enqueue($this->device, $workspace, $this->yves, 'Chat', 'list_folder', ['path' => 'C:\\']);
        $this->assertSame($id, $this->json($this->call($handler, 'GET', '/api/companion/actions/next', ['wait' => '0']))['id']);
    }

    /**
     * @dataProvider waits
     * @param array<string, mixed> $query
     */
    public function testOnlyExactlyWaitZeroIsAnsweredAtOnce(array $query, int $seconds): void
    {
        $this->assertSame($seconds, CompanionDeviceRequestHandler::waitSeconds($query));
    }

    /** @return iterable<string, array{array<string, mixed>, int}> */
    public static function waits(): iterable
    {
        yield 'wait=0' => [['wait' => '0'], 0];
        yield 'no wait: the long poll of the older apps' => [[], 25];
        yield 'wait=00' => [['wait' => '00'], 25];
        yield 'wait=false' => [['wait' => 'false'], 25];
        yield 'wait=1' => [['wait' => '1'], 25];
        yield 'wait=' => [['wait' => ''], 25];
        yield 'wait[]=0' => [['wait' => ['0']], 25];
        yield 'another parameter' => [['w' => '0'], 25];
    }

    public function testWithoutWaitTheOlderAppIsStillHeldUntilWorkArrives(): void
    {
        // The long poll answers as soon as an action is there: one waiting already, it does not sleep at all.
        $workspace = new WorkspaceEntity($this->yves, new Name('Agence'));
        $id = $this->store->enqueue($this->device, $workspace, $this->yves, 'Chat', 'read_file', ['path' => 'C:\\a.txt']);

        $response = $this->call(new CompanionDeviceRequestHandler($this->store, true, self::STREAM), 'GET', '/api/companion/actions/next');

        $this->assertSame($id, $this->json($response)['id']);
    }

    /** At most once (PR 8): a result for an action given up meanwhile is answered 409, which the app takes as Gone. */
    public function testALateResultIsAnsweredConflictAndRingsNobody(): void
    {
        $signal = new RecordingSignal();
        $store = new CompanionStore($this->db, $signal, new FakePresence(), new NullLogger());
        $workspace = new WorkspaceEntity($this->yves, new Name('Agence'));
        $this->db->insert('workspace', ['id' => $workspace->getId()->getValue()->getBytes()], ['id' => ParameterType::BINARY]);
        $id = $store->enqueue($this->device, $workspace, $this->yves, 'Chat', 'run_command', ['command' => 'dir', 'cwd' => 'C:\\'], 'c', 'm-1', 'call-1');
        $store->claimNext($this->device);
        $this->db->executeStatement("UPDATE companion_action SET created_at = '2020-01-01 00:00:00', claimed_at = '2020-01-01 00:00:00'");
        $store->expireStale();
        $signal->calls = [];
        $handler = new CompanionDeviceRequestHandler($store, true, self::STREAM);
        $post = fn (): ResponseInterface => $handler->handle((new ServerRequest())
            ->withMethod('POST')
            ->withUri(new Uri('https://app.example.test/api/companion/actions/' . $id . '/result'))
            ->withAttribute('id', $id)
            ->withHeader('Authorization', 'Bearer ' . $this->token)
            ->withBody((new StreamFactory())->createStream('{"status":"done","output":{"exit_code":0}}')));

        $this->assertSame(409, $post()->getStatusCode());
        $this->assertSame([], $signal->calls);
    }

    public function testAnUnlinkedComputerIsTurnedAway(): void
    {
        $this->token = 'pc_' . str_repeat('0', 64);

        $response = $this->call(new CompanionDeviceRequestHandler($this->store, true, self::STREAM), 'GET', '/api/companion/actions/next', ['wait' => '0']);

        $this->assertSame(401, $response->getStatusCode());
    }

    /** @param array<string, string> $query */
    private function call(CompanionDeviceRequestHandler $handler, string $method, string $path, array $query = []): ResponseInterface
    {
        $request = (new ServerRequest())
            ->withMethod($method)
            ->withUri(new Uri('https://app.example.test' . $path . ($query === [] ? '' : '?' . http_build_query($query))))
            ->withQueryParams($query)
            ->withHeader('Authorization', 'Bearer ' . $this->token)
            ->withBody((new StreamFactory())->createStream($method === 'POST' ? '{"name":"PC","version":"0.6.0"}' : ''));

        return $handler->handle($request);
    }

    private function json(ResponseInterface $response): array
    {
        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }
}
