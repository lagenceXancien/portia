<?php
declare(strict_types=1);
namespace Migrations\Sqlite;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
final class Version46620 extends AbstractMigration
{
    public function getDescription(): string { return 'Recover legacy operation identities without changing effects or settlements.'; }
    public function up(Schema $schema): void
    {
        foreach (\AgentWork\Infrastructure\Persistence\OperationBackfill::statements($this->connection) as [$sql, $parameters]) { $this->addSql($sql, $parameters); }
    }
    public function down(Schema $schema): void { /* Retain idempotency evidence on rollback. */ }
}
