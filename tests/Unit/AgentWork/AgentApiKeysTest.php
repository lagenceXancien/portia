<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use AgentWork\Application\AgentApiKeys;
use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\{AgentWorkSchema, MissionStore};
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Shared\Infrastructure\Crypto\EncrypterInterface;
use Shared\Infrastructure\Http\GuardedClientInterface;
use Shared\Infrastructure\Http\StreamedResponse;

/** Verrou 3 (07/12): an Agent calls any API through Portia, which adds the key; the Agent never sees it. */
final class AgentApiKeysTest extends TestCase
{
    private const WS = '01a00000-0000-7000-8000-000000000001';

    public function testAKeyIsSealedNeverShownAndChecked(): void
    {
        [$keys, $store] = $this->keys();
        $added = $keys->add(self::WS, 'owner', ['name' => 'HubSpot', 'base_url' => 'https://api.hubapi.com/', 'prefix' => 'Bearer '], 'pat-secret-1234');

        self::assertSame(['name' => 'HubSpot', 'base_url' => 'https://api.hubapi.com', 'header' => 'Authorization', 'read_only' => false, 'hint' => '…1234'], array_diff_key($added, ['id' => 1]));
        $row = $store->list(AgentApiKeys::KIND, self::WS)[0];
        self::assertStringNotContainsString('pat-secret', json_encode($row, JSON_THROW_ON_ERROR), 'only sealed');
        self::assertStringNotContainsString('pat-secret', json_encode($keys->list(self::WS), JSON_THROW_ON_ERROR));
        self::assertSame([AgentApiKeys::READ, AgentApiKeys::WRITE], $keys->tools(self::WS));
        self::assertTrue($keys->definition(self::WS, AgentApiKeys::WRITE)['asks'], 'a change waits for an approval');
        self::assertTrue($keys->definition(self::WS, AgentApiKeys::READ)['read_only']);

        foreach ([
            [['name' => 'HubSpot', 'base_url' => 'https://x.io'], 's'],
            [['name' => 'Plain', 'base_url' => 'http://x.io'], 's'],
            [['name' => 'Query', 'base_url' => 'https://x.io/?a=1'], 's'],
            [['name' => 'Header', 'base_url' => 'https://x.io', 'header' => 'X Bad'], 's'],
            [['name' => 'Empty', 'base_url' => 'https://x.io'], ' '],
            [['name' => 'Inject', 'base_url' => 'https://x.io'], "a\r\nHost: evil"],
        ] as [$input, $secret]) {
            try {
                $keys->add(self::WS, 'owner', $input, $secret);
                self::fail($input['name']);
            } catch (\InvalidArgumentException) {
            }
        }
        $keys->remove(self::WS, $added['id']);
        self::assertSame([], $keys->tools(self::WS));
    }

    public function testAReadOnlyKeyGivesNoWritingTool(): void
    {
        [$keys] = $this->keys();
        $keys->add(self::WS, 'owner', ['name' => 'Stats', 'base_url' => 'https://stats.example.com', 'read_only' => true], 'k');

        self::assertSame([AgentApiKeys::READ], $keys->tools(self::WS));
        $this->expectException(MissionException::class);
        $keys->definition(self::WS, AgentApiKeys::WRITE);
    }

    public function testPortiaCallsUnderTheSavedAddressAddsTheKeyAndHidesIt(): void
    {
        $sent = null;
        [$keys] = $this->keys(function (RequestInterface $request) use (&$sent): ResponseInterface {
            $sent = $request;

            return new Response(201, [], '{"id":7,"echo":"Bearer pat-secret-1234"}');
        });
        $keys->add(self::WS, 'owner', ['name' => 'HubSpot', 'base_url' => 'https://api.hubapi.com/crm', 'prefix' => 'Bearer '], 'pat-secret-1234');

        $out = json_decode($keys->call(self::WS, AgentApiKeys::WRITE, [
            'api' => 'hubspot', 'path' => 'v3/objects/contacts', 'method' => 'POST', 'body' => ['email' => 'a@b.co'], 'what' => 'Créer le contact',
        ])['output'], true);

        self::assertSame('https://api.hubapi.com/crm/v3/objects/contacts', (string) $sent->getUri());
        self::assertSame('POST', $sent->getMethod());
        self::assertSame('Bearer pat-secret-1234', $sent->getHeaderLine('Authorization'));
        self::assertSame('{"email":"a@b.co"}', (string) $sent->getBody());
        self::assertSame(201, $out['status']);
        self::assertStringNotContainsString('pat-secret', $out['body'], 'a key the API echoes is hidden');

        foreach (['../admin', '/a/../../b', 'https://evil.com', '/x@evil.com', "/a\nb"] as $path) {
            try {
                AgentApiKeys::url('https://api.hubapi.com/crm', $path);
                self::fail($path);
            } catch (MissionException $refused) {
                self::assertSame('api_path_invalid', $refused->reason);
            }
        }
        self::assertSame('https://api.hubapi.com/crm/evil.com/x', AgentApiKeys::url('https://api.hubapi.com/crm', '//evil.com/x'), 'always under the saved address');
        self::assertSame('https://api.hubapi.com/crm/v3/x?limit=10&after=..b', AgentApiKeys::url('https://api.hubapi.com/crm', '/v3/x?limit=10&after=..b'));
    }

    /** @return array{0:AgentApiKeys,1:MissionStore} */
    private function keys(?callable $answer = null): array
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema();
        AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $store = new MissionStore($db);
        $encrypter = new class implements EncrypterInterface {
            public function isAvailable(): bool { return true; }
            public function encrypt(string $plaintext, string $context = ''): string { return base64_encode($context . '|' . strrev($plaintext)); }
            public function decrypt(string $ciphertext, string $context = ''): string
            {
                [$sealedFor, $sealed] = explode('|', base64_decode($ciphertext), 2);
                if ($sealedFor !== $context) { throw new \RuntimeException('moved'); }

                return strrev($sealed);
            }
        };
        $http = new class ($answer) implements GuardedClientInterface {
            /** @var callable|null */
            private $answer;
            public function __construct(?callable $answer) { $this->answer = $answer; }
            public function withHttpsOnly(): static { return $this; }
            public function withMaxBytes(int $bytes): static { return $this; }
            public function withMaxDuration(float $seconds): static { return $this; }
            public function withIdleTimeout(float $seconds): static { return $this; }
            public function sendRequest(RequestInterface $request): ResponseInterface { return ($this->answer)($request); }
            public function sendStreaming(RequestInterface $request): StreamedResponse { throw new \LogicException(); }
        };
        $factory = new HttpFactory();

        return [new AgentApiKeys($store, $encrypter, $http, $factory, $factory), $store];
    }
}
