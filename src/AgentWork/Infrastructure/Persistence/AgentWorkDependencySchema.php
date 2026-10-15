<?php
declare(strict_types=1);
namespace AgentWork\Infrastructure\Persistence;
use Doctrine\DBAL\Schema\Schema;
final class AgentWorkDependencySchema
{
    public static function addTo(Schema $schema): void
    {
        if ($schema->hasTable('agent_work_dependency')) { return; }
        $t = $schema->createTable('agent_work_dependency');
        $t->addColumn('mission_id', 'string', ['length' => 36]);
        $t->addColumn('workspace_id', 'string', ['length' => 36]);
        $t->addColumn('target_type', 'string', ['length' => 32]);
        $t->addColumn('target_id', 'string', ['length' => 255]);
        $t->setPrimaryKey(['mission_id', 'target_type', 'target_id']);
        $t->addIndex(['target_type', 'target_id', 'workspace_id'], 'idx_agent_dependency_target');
        $t->addForeignKeyConstraint('agent_work_record', ['mission_id'], ['id'], ['onDelete' => 'CASCADE']);
    }
}
