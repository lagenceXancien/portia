<?php

declare(strict_types=1);

namespace AgentWork\Infrastructure\Persistence;

use Doctrine\DBAL\Schema\Schema;

/** Shared definition for MySQL, SQLite and isolated integration tests. */
final class AgentWorkSchema
{
    public static function addTo(Schema $schema): void
    {
        if ($schema->hasTable('library_item') && !$schema->getTable('library_item')->hasColumn('document_file_id')) {
            $library = $schema->getTable('library_item');
            $library->addColumn('document_file_id', 'uuid_binary', ['notnull' => false]);
            $library->addIndex(['document_file_id'], 'idx_library_document_file');
            $library->addForeignKeyConstraint('file', ['document_file_id'], ['id'], ['onDelete' => 'SET NULL'], 'fk_library_document_file');
        }
        $record = $schema->createTable('agent_work_record');
        foreach (['id', 'workspace_id', 'owner_id'] as $name) {
            $record->addColumn($name, 'string', ['length' => 36]);
        }
        $record->addColumn('kind', 'string', ['length' => 24]);
        $record->addColumn('parent_id', 'string', ['length' => 36, 'notnull' => false]);
        $record->addColumn('dedup_key', 'string', ['length' => 64]);
        $record->addColumn('status', 'string', ['length' => 32]);
        $record->addColumn('revision', 'integer');
        $record->addColumn('payload', 'text', ['length' => 16777215]);
        foreach (['created_at', 'updated_at', 'next_at', 'lease_until'] as $name) {
            $record->addColumn($name, 'bigint', ['default' => 0]);
        }
        $record->addColumn('lease_token', 'string', ['length' => 64, 'notnull' => false]);
        $record->setPrimaryKey(['id']);
        $record->addUniqueIndex(['workspace_id', 'kind', 'dedup_key'], 'uniq_agent_work_request');
        $record->addIndex(['kind', 'status', 'next_at', 'lease_until'], 'idx_agent_work_dispatch');
        $record->addIndex(['workspace_id', 'kind', 'owner_id'], 'idx_agent_work_tenant');
        $record->addIndex(['parent_id', 'kind'], 'idx_agent_work_parent');

        $event = $schema->createTable('agent_work_event');
        $event->addColumn('mission_id', 'string', ['length' => 36]);
        $event->addColumn('sequence', 'integer');
        $event->addColumn('type', 'string', ['length' => 80]);
        $event->addColumn('payload', 'text', ['length' => 16777215]);
        $event->addColumn('created_at', 'bigint');
        $event->setPrimaryKey(['mission_id', 'sequence']);
        $event->addForeignKeyConstraint('agent_work_record', ['mission_id'], ['id'], ['onDelete' => 'CASCADE']);
        AgentWorkDependencySchema::addTo($schema);
    }
}
