<?php

declare(strict_types=1);

namespace Tests\Unit\User;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Presentation\Commands\PrivacyErasureCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use User\Application\Privacy\PrivacyErasureOrchestratorInterface;
use User\Application\Privacy\PrivacyErasurePreview;
use User\Application\Privacy\PrivacyErasureReceipt;
use User\Application\Privacy\PrivacyErasureStatus;
use User\Domain\Entities\UserEntity;
use User\Domain\Repositories\UserRepositoryInterface;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use User\Infrastructure\Privacy\PrivacyGovernance;

/**
 * US-108: an irreversible erasure only runs when it was explicitly enabled,
 * under an approved policy and with the attestation of the external
 * controls; a dry run never writes.
 */
final class PrivacyErasureSafeguardsTest extends TestCase
{
    private const SUBJECT = 'subject-digest-of-the-test';
    private const USER_ID = '0196f6a2-7d3c-7c1e-9b55-3f6d0c6f2a11';
    private const RECEIPT_ID = '0196f6a2-8e4d-7a2f-8c66-4a7e1d7a3b22';

    private Connection $connection;
    private string $attestation;

    /** @var list<array{string, mixed}> Calls received by the orchestrator. */
    private array $calls = [];

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        foreach (['privacy_erasure_request', 'privacy_erasure_outbox', 'privacy_erasure_asset'] as $table) {
            $this->connection->executeStatement('CREATE TABLE ' . $table . ' (id INTEGER PRIMARY KEY)');
        }
        $this->connection->executeStatement(
            'CREATE TABLE privacy_legal_hold ('
            . 'id INTEGER PRIMARY KEY, subject_digest VARCHAR(64) NOT NULL, '
            . 'is_active INTEGER NOT NULL, expires_at DATETIME DEFAULT NULL)'
        );

        $file = tempnam(sys_get_temp_dir(), 'avatawork-attestation-');
        self::assertIsString($file);
        file_put_contents($file, 'attestation of the external erasure controls, test fixture');
        $this->attestation = $file;
    }

    protected function tearDown(): void
    {
        $this->connection->close();
        if (is_file($this->attestation)) {
            unlink($this->attestation);
        }
    }

    public function testErasureRunsOnlyWithEveryGuardSatisfied(): void
    {
        $governance = $this->governance(true, 'retention-v1', $this->digest(), $this->attestation);

        self::assertTrue($governance->executionIsConfigured());
        $decision = $governance->decision(self::SUBJECT);
        self::assertTrue($decision->allowed);
        self::assertFalse($decision->legalHold);
        self::assertSame('retention-v1', $decision->policyVersion);
    }

    /** @dataProvider missingGuards */
    public function testOneMissingGuardBlocksTheErasure(
        bool $enabled,
        string $policy,
        ?string $digest,
        bool $withFile,
    ): void {
        $governance = $this->governance(
            $enabled,
            $policy,
            $digest ?? $this->digest(),
            $withFile ? $this->attestation : $this->attestation . '.absent',
        );

        self::assertFalse($governance->executionIsConfigured());
        self::assertFalse($governance->decision(self::SUBJECT)->allowed);
    }

    /** @return iterable<string, array{bool, string, ?string, bool}> */
    public static function missingGuards(): iterable
    {
        yield 'not enabled' => [false, 'retention-v1', null, true];
        yield 'no policy version' => [true, '', null, true];
        yield 'policy version with forbidden characters' => [true, 'retention v1; DROP', null, true];
        yield 'policy version too long' => [true, str_repeat('v', 65), null, true];
        yield 'attestation digest missing' => [true, 'retention-v1', '', true];
        yield 'attestation digest of another document' => [true, 'retention-v1', str_repeat('a', 64), true];
        yield 'attestation digest malformed' => [true, 'retention-v1', 'not-a-sha256', true];
        yield 'attestation file missing' => [true, 'retention-v1', null, false];
    }

    public function testErasureIsDisabledUnlessTheEnvironmentEnablesIt(): void
    {
        // No override: the guards are read from the environment, where the
        // test suite sets none of the PRIVACY_* variables.
        $governance = new PrivacyGovernance($this->entityManager());

        self::assertFalse($governance->executionIsConfigured());
        self::assertFalse($governance->decision(self::SUBJECT)->allowed);
    }

    public function testAttestationChangedAfterApprovalBlocksTheErasure(): void
    {
        $governance = $this->governance(true, 'retention-v1', $this->digest(), $this->attestation);
        self::assertTrue($governance->executionIsConfigured());

        file_put_contents($this->attestation, 'edited after approval');

        self::assertFalse($governance->executionIsConfigured());
    }

    public function testLegalHoldBlocksTheErasureOfItsSubjectOnly(): void
    {
        $governance = $this->governance(true, 'retention-v1', $this->digest(), $this->attestation);
        $this->hold(self::SUBJECT, true, null);

        $held = $governance->decision(self::SUBJECT);
        self::assertFalse($held->allowed);
        self::assertTrue($held->legalHold);
        self::assertTrue($governance->decision('another-subject')->allowed);
    }

    public function testReleasedOrExpiredHoldNoLongerBlocks(): void
    {
        $governance = $this->governance(true, 'retention-v1', $this->digest(), $this->attestation);
        $this->hold(self::SUBJECT, false, null);
        $this->hold(self::SUBJECT, true, '2020-01-01 00:00:00');

        $decision = $governance->decision(self::SUBJECT);

        self::assertTrue($decision->allowed);
        self::assertFalse($decision->legalHold);
    }

    public function testMissingPrivacySchemaBlocksTheErasure(): void
    {
        $this->connection->executeStatement('DROP TABLE privacy_erasure_outbox');
        $governance = $this->governance(true, 'retention-v1', $this->digest(), $this->attestation);

        self::assertFalse($governance->executionIsConfigured());
        self::assertFalse($governance->decision(self::SUBJECT)->allowed);
    }

    public function testDryRunOnlyPreviewsAndNeverPrintsTheSubject(): void
    {
        $tester = $this->command();

        $status = $tester->execute(['--dry-run' => true, '--user-id' => self::USER_ID]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertSame(['preview'], array_column($this->calls, 0));
        $printed = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['library_items' => 3, 'files' => 2], $printed['categories']);
        self::assertFalse($printed['irreversible_execution_configured']);
        self::assertStringNotContainsString(self::USER_ID, $tester->getDisplay());
        self::assertStringNotContainsString('subject@example.test', $tester->getDisplay());
    }

    public function testDryRunWinsOverEveryOtherOption(): void
    {
        $this->command()->execute([
            '--dry-run' => true,
            '--request' => true,
            '--receipt' => self::RECEIPT_ID,
            '--user-id' => self::USER_ID,
        ]);

        self::assertSame(['preview'], array_column($this->calls, 0));
    }

    /** @dataProvider invalidSubjects */
    public function testCommandRefusesAnInvalidSubjectBeforeAnyCall(string $mode, string $userId): void
    {
        $tester = $this->command();

        $status = $tester->execute([$mode => true, '--user-id' => $userId]);

        self::assertSame(Command::INVALID, $status);
        self::assertSame([], $this->calls);
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidSubjects(): iterable
    {
        yield 'dry run without subject' => ['--dry-run', ''];
        yield 'dry run with an email' => ['--dry-run', 'subject@example.test'];
        yield 'request without subject' => ['--request', ''];
        yield 'request with a wildcard' => ['--request', '*'];
    }

    public function testRequestIsRecordedAsASystemAction(): void
    {
        $tester = $this->command();

        $status = $tester->execute(['--request' => true, '--user-id' => self::USER_ID]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertSame([['request', 'system']], $this->calls);
        self::assertStringNotContainsString(self::USER_ID, $tester->getDisplay());
    }

    public function testReceiptIsProcessedStepByStepAndStopsWhenBlocked(): void
    {
        $tester = $this->command([PrivacyErasureStatus::PROCESSING, PrivacyErasureStatus::BLOCKED]);

        $tester->execute(['--receipt' => self::RECEIPT_ID, '--steps' => '10']);

        self::assertSame([['process', self::RECEIPT_ID], ['process', self::RECEIPT_ID]], $this->calls);
        self::assertStringContainsString('blocked_governance', $tester->getDisplay());
    }

    /** @dataProvider boundedSteps */
    public function testNumberOfStepsIsBounded(string $asked, int $expected): void
    {
        $this->command(array_fill(0, 30, PrivacyErasureStatus::PROCESSING))
            ->execute(['--receipt' => self::RECEIPT_ID, '--steps' => $asked]);

        self::assertCount($expected, $this->calls);
    }

    /** @return iterable<string, array{string, int}> */
    public static function boundedSteps(): iterable
    {
        yield 'default' => ['1', 1];
        yield 'zero' => ['0', 1];
        yield 'negative' => ['-5', 1];
        yield 'above the limit' => ['500', 20];
        yield 'not a number' => ['many', 1];
    }

    public function testInvalidReceiptIsRefused(): void
    {
        $tester = $this->command();

        self::assertSame(Command::INVALID, $tester->execute(['--receipt' => '../../etc/passwd']));
        self::assertSame([], $this->calls);
    }

    /** @dataProvider boundedLimits */
    public function testQueueIsProcessedWithinABoundedLimit(string $asked, int $expected): void
    {
        $this->command()->execute(['--limit' => $asked]);

        self::assertSame([['processPending', $expected]], $this->calls);
    }

    /** @return iterable<string, array{string, int}> */
    public static function boundedLimits(): iterable
    {
        yield 'default' => ['10', 10];
        yield 'zero' => ['0', 1];
        yield 'above the limit' => ['100000', 100];
    }

    /** @param list<PrivacyErasureStatus> $statuses Status answered by each processing step. */
    private function command(array $statuses = [PrivacyErasureStatus::COMPLETED]): CommandTester
    {
        $user = new UserEntity(new Email('subject@example.test'), new FirstName('Data'), new LastName('Subject'));
        $users = $this->createStub(UserRepositoryInterface::class);
        $users->method('ofId')->willReturn($user);

        $orchestrator = $this->createMock(PrivacyErasureOrchestratorInterface::class);
        $orchestrator->method('preview')->willReturnCallback(function (): PrivacyErasurePreview {
            $this->calls[] = ['preview'];

            return new PrivacyErasurePreview(['library_items' => 3, 'files' => 2], ['provider-x'], false, false);
        });
        $orchestrator->method('request')->willReturnCallback(
            function (UserEntity $subject, ?UserEntity $actor, string $actorType): PrivacyErasureReceipt {
                $this->calls[] = ['request', $actorType];

                return $this->receipt(PrivacyErasureStatus::QUEUED);
            },
        );
        $orchestrator->method('process')->willReturnCallback(
            function (string $receiptId) use (&$statuses): PrivacyErasureReceipt {
                $this->calls[] = ['process', $receiptId];

                return $this->receipt(array_shift($statuses) ?? PrivacyErasureStatus::COMPLETED);
            },
        );
        $orchestrator->method('processPending')->willReturnCallback(function (int $limit): array {
            $this->calls[] = ['processPending', $limit];

            return [$this->receipt(PrivacyErasureStatus::COMPLETED)];
        });

        return new CommandTester(new PrivacyErasureCommand($orchestrator, $users));
    }

    private function receipt(PrivacyErasureStatus $status): PrivacyErasureReceipt
    {
        return new PrivacyErasureReceipt(self::RECEIPT_ID, 'subject-reference', $status, ['files' => 2], null, null);
    }

    private function governance(bool $enabled, string $policy, string $digest, string $file): PrivacyGovernance
    {
        return new PrivacyGovernance($this->entityManager(), $enabled, $policy, $digest, $file);
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($this->connection);

        return $entityManager;
    }

    private function digest(): string
    {
        return (string) hash_file('sha256', $this->attestation);
    }

    private function hold(string $subject, bool $active, ?string $expiresAt): void
    {
        $this->connection->insert('privacy_legal_hold', [
            'subject_digest' => $subject,
            'is_active' => $active ? 1 : 0,
            'expires_at' => $expiresAt,
        ]);
    }
}
