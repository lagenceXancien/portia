<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version42600 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adds persistent work folder context blocks for indexed chat retrieval.';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('work_folder_context_block')) {
            return;
        }

        $this->addSql(
            'CREATE TABLE work_folder_context_block (
                id BLOB NOT NULL,
                workspace_id BLOB NOT NULL,
                folder_id BLOB NOT NULL,
                source_type VARCHAR(64) NOT NULL,
                source_id VARCHAR(64) DEFAULT NULL,
                source_key VARCHAR(255) NOT NULL,
                title VARCHAR(255) NOT NULL,
                content CLOB NOT NULL,
                metadata CLOB DEFAULT NULL,
                content_hash VARCHAR(64) NOT NULL,
                importance DOUBLE PRECISION NOT NULL,
                source_updated_at DATETIME DEFAULT NULL,
                indexed_at DATETIME NOT NULL,
                PRIMARY KEY(id),
                CONSTRAINT FK_WORK_FOLDER_CONTEXT_BLOCK_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
                CONSTRAINT FK_WORK_FOLDER_CONTEXT_BLOCK_FOLDER FOREIGN KEY (folder_id) REFERENCES work_folder (id) ON DELETE CASCADE
            )'
        );

        $this->addSql('CREATE INDEX IDX_WORK_FOLDER_CONTEXT_BLOCK_WORKSPACE ON work_folder_context_block (workspace_id)');
        $this->addSql('CREATE INDEX IDX_WORK_FOLDER_CONTEXT_BLOCK_FOLDER ON work_folder_context_block (folder_id)');
        $this->addSql('CREATE INDEX IDX_WORK_FOLDER_CONTEXT_BLOCK_SOURCE_TYPE ON work_folder_context_block (source_type)');
        $this->addSql('CREATE INDEX IDX_WORK_FOLDER_CONTEXT_BLOCK_HASH ON work_folder_context_block (content_hash)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_WORK_FOLDER_CONTEXT_BLOCK_SOURCE_KEY ON work_folder_context_block (source_key)');
    }

    public function down(Schema $schema): void
    {
        if (!$schema->hasTable('work_folder_context_block')) {
            return;
        }

        $this->addSql('DROP TABLE work_folder_context_block');
    }
}
