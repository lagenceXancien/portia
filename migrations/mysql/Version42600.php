<?php

declare(strict_types=1);

namespace Migrations\MySql;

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
                id BINARY(16) NOT NULL COMMENT \'(DC2Type:uuid_binary)\',
                workspace_id BINARY(16) NOT NULL COMMENT \'(DC2Type:uuid_binary)\',
                folder_id BINARY(16) NOT NULL COMMENT \'(DC2Type:uuid_binary)\',
                source_type VARCHAR(64) NOT NULL,
                source_id VARCHAR(64) DEFAULT NULL,
                source_key VARCHAR(255) NOT NULL,
                title VARCHAR(255) NOT NULL,
                content LONGTEXT NOT NULL,
                metadata JSON DEFAULT NULL,
                content_hash VARCHAR(64) NOT NULL,
                importance DOUBLE PRECISION NOT NULL,
                source_updated_at DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\',
                indexed_at DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\',
                INDEX IDX_WORK_FOLDER_CONTEXT_BLOCK_WORKSPACE (workspace_id),
                INDEX IDX_WORK_FOLDER_CONTEXT_BLOCK_FOLDER (folder_id),
                INDEX IDX_WORK_FOLDER_CONTEXT_BLOCK_SOURCE_TYPE (source_type),
                INDEX IDX_WORK_FOLDER_CONTEXT_BLOCK_HASH (content_hash),
                UNIQUE INDEX UNIQ_WORK_FOLDER_CONTEXT_BLOCK_SOURCE_KEY (source_key),
                PRIMARY KEY(id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB'
        );

        $this->addSql('ALTER TABLE work_folder_context_block ADD CONSTRAINT FK_WORK_FOLDER_CONTEXT_BLOCK_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE work_folder_context_block ADD CONSTRAINT FK_WORK_FOLDER_CONTEXT_BLOCK_FOLDER FOREIGN KEY (folder_id) REFERENCES work_folder (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        if (!$schema->hasTable('work_folder_context_block')) {
            return;
        }

        $this->addSql('ALTER TABLE work_folder_context_block DROP FOREIGN KEY FK_WORK_FOLDER_CONTEXT_BLOCK_WORKSPACE');
        $this->addSql('ALTER TABLE work_folder_context_block DROP FOREIGN KEY FK_WORK_FOLDER_CONTEXT_BLOCK_FOLDER');
        $this->addSql('DROP TABLE work_folder_context_block');
    }
}
