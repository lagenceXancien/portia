<?php

declare(strict_types=1);

namespace Tests\Unit\Companion;

use Companion\Infrastructure\CompanionStore;
use Companion\Infrastructure\DeviceAuthenticator;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DatabaseException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Ramsey\Uuid\Uuid;
use Realtime\Application\ConnectionAttempt;
use Tests\Support\CompanionDatabase;
use Tests\Support\FakePresence;
use Tests\Support\RecordingSignal;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;

/** A linked computer listens on the event server with its token, and hears its own channel only. */
final class DeviceAuthenticatorTest extends TestCase
{
    use CompanionDatabase;

    private Connection $db;
    private CompanionStore $store;
    private DeviceAuthenticator $authenticator;

    protected function setUp(): void
    {
        $this->db = $this->companionDatabase();
        $this->store = new CompanionStore($this->db, new RecordingSignal(), new FakePresence(), new NullLogger());
        $this->authenticator = new DeviceAuthenticator($this->store, true);
    }

    public function testAValidTokenHearsExactlyTheChannelOfItsComputer(): void
    {
        $yves = $this->person('yves@example.test');
        [$token, $device] = $this->link($yves);
        $this->link($yves);

        $grant = $this->authenticator->authenticate($this->attempt('Bearer ' . $token));

        $this->assertNotNull($grant);
        $this->assertSame($device, $grant->identifier);
        $this->assertSame(['device:' . $device], array_map(fn ($channel) => $channel->name(), $grant->channels));
    }

    public function testListeningDoesNotMarkTheComputerAsSeen(): void
    {
        [$token] = $this->link($this->person('yves@example.test'));
        $this->db->executeStatement("UPDATE companion_device SET last_seen_at = '2020-01-01 00:00:00'");

        $this->authenticator->authenticate($this->attempt('Bearer ' . $token));

        $this->assertSame('2020-01-01 00:00:00', $this->db->fetchOne('SELECT last_seen_at FROM companion_device'));
    }

    /** @dataProvider strangers */
    public function testAnythingButAValidTokenIsANo(string $authorization): void
    {
        $this->link($this->person('yves@example.test'));

        $this->assertNull($this->authenticator->authenticate($this->attempt($authorization)));
    }

    /** @return iterable<string, array{string}> */
    public static function strangers(): iterable
    {
        yield 'nothing' => [''];
        yield 'not a bearer' => ['Basic eXZlczpzZWNyZXQ='];
        yield 'unknown token' => ['Bearer pc_' . str_repeat('0', 64)];
        yield 'too short' => ['Bearer pc_' . str_repeat('a', 63)];
        yield 'not a computer token' => ['Bearer ' . str_repeat('a', 67)];
        yield 'upper case' => ['Bearer pc_' . str_repeat('A', 64)];
    }

    public function testATokenUnlinkedFromPortiaIsANo(): void
    {
        $yves = $this->person('yves@example.test');
        [$token, $device] = $this->link($yves);
        $this->store->forget(Uuid::fromString($device)->getBytes());

        $this->assertNull($this->authenticator->authenticate($this->attempt('Bearer ' . $token)));
        $this->assertFalse($this->authenticator->mayContinue($device));
    }

    public function testTheComputerOfSomeoneNoLongerActiveIsANo(): void
    {
        [$token, $device] = $this->link($this->person('yves@example.test'));
        $this->db->executeStatement('UPDATE user SET status = 0');

        $this->assertNull($this->authenticator->authenticate($this->attempt('Bearer ' . $token)));
        $this->assertFalse($this->authenticator->mayContinue($device));
    }

    public function testEachPersonsComputerHearsOnlyItsOwnChannel(): void
    {
        [$yvesToken, $yvesDevice] = $this->link($this->person('yves@example.test'));
        [$annaToken, $annaDevice] = $this->link($this->person('anna@example.test'));

        $this->assertSame($yvesDevice, $this->authenticator->authenticate($this->attempt('Bearer ' . $yvesToken))?->identifier);
        $this->assertSame($annaDevice, $this->authenticator->authenticate($this->attempt('Bearer ' . $annaToken))?->identifier);
        $this->assertNotSame($yvesDevice, $annaDevice);
    }

    public function testALinkedComputerMayStayConnected(): void
    {
        [, $device] = $this->link($this->person('yves@example.test'));

        $this->assertTrue($this->authenticator->mayContinue($device));
        $this->assertFalse($this->authenticator->mayContinue(Uuid::uuid4()->toString()), 'unknown computer');
        $this->assertFalse($this->authenticator->mayContinue('pc-42'), 'not a computer id');
    }

    /** @dataProvider malformed */
    public function testSomethingThatIsNotAComputerTokenIsTurnedAwayWithoutAQuery(string $authorization): void
    {
        // Every query would fail now: a "no" here was given without asking the database.
        $this->db->executeStatement('DROP TABLE companion_device');

        $this->assertNull($this->authenticator->authenticate($this->attempt($authorization)));
    }

    /** @return iterable<string, array{string}> */
    public static function malformed(): iterable
    {
        yield 'nothing' => [''];
        yield 'too short' => ['Bearer pc_' . str_repeat('a', 63)];
        yield 'too long' => ['Bearer pc_' . str_repeat('a', 65)];
        yield 'not a computer token' => ['Bearer ' . str_repeat('a', 67)];
        yield 'upper case' => ['Bearer pc_' . str_repeat('A', 64)];
    }

    public function testWithTheEventServerOffEveryComputerIsANoWithoutAQuery(): void
    {
        [$token, $device] = $this->link($this->person('yves@example.test'));
        $off = new DeviceAuthenticator($this->store, false);
        // Every query would fail now: the "no" is given without asking the database.
        $this->db->executeStatement('DROP TABLE companion_device');

        $this->assertNull($off->authenticate($this->attempt('Bearer ' . $token)));
        $this->assertFalse($off->mayContinue($device));
    }

    public function testADatabaseThatCannotAnswerIsAFailureNotANo(): void
    {
        [$token] = $this->link($this->person('yves@example.test'));
        $this->db->executeStatement('DROP TABLE companion_device');

        $this->expectException(DatabaseException::class);
        $this->authenticator->authenticate($this->attempt('Bearer ' . $token));
    }

    public function testADatabaseThatCannotAnswerAboutAConnectionIsAFailureNotANo(): void
    {
        [, $device] = $this->link($this->person('yves@example.test'));
        $this->db->executeStatement('DROP TABLE companion_device');

        $this->expectException(DatabaseException::class);
        $this->authenticator->mayContinue($device);
    }

    private function attempt(string $authorization): ConnectionAttempt
    {
        return new ConnectionAttempt($authorization === '' ? [] : ['Authorization' => [$authorization]]);
    }

    private function person(string $email): UserEntity
    {
        $person = new UserEntity(new Email($email), new FirstName('Yves'), new LastName('Sieni'));
        $this->insertPerson($this->db, $person);

        return $person;
    }

    /** @return array{string, string} the token and the computer's id */
    private function link(UserEntity $person): array
    {
        $pairing = $this->store->createPairing('PC', 'windows', '0.6.0');
        $this->store->decidePairing($pairing['code'], $person, true);
        $claim = $this->store->claimPairing($pairing['id'], $pairing['secret']);

        return [$claim['token'], $claim['device']['id']];
    }
}
