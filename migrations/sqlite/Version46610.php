<?php
declare(strict_types=1);
namespace Migrations\Sqlite;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
final class Version46610 extends AbstractMigration
{
    public function getDescription(): string { return 'Index mission dependencies and initialize legacy attempts without changing settlements.'; }
    public function up(Schema $schema): void
    {
        \AgentWork\Infrastructure\Persistence\AgentWorkDependencySchema::addTo($schema);
        foreach (\AgentWork\Infrastructure\Persistence\AttemptBackfill::statements($this->connection) as [$sql, $parameters]) { $this->addSql($sql, $parameters); }
    }
    public function down(Schema $schema): void { $schema->dropTable('agent_work_dependency'); }
}

