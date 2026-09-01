<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version40900 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add canvas documents';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('canvas_documents')) {
            return;
        }

        $this->addSql(<<<'SQL'
            CREATE TABLE canvas_documents (
                id BINARY(16) NOT NULL,
                workspace_id BINARY(16) NOT NULL,
                user_id BINARY(16) NOT NULL,
                title VARCHAR(255) NOT NULL,
                type VARCHAR(32) NOT NULL,
                snapshot JSON NOT NULL,
                metadata JSON DEFAULT NULL,
                version INT DEFAULT 1 NOT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME DEFAULT NULL,
                INDEX IDX_CANVAS_DOCUMENT_WORKSPACE_UPDATED (workspace_id, updated_at),
                INDEX IDX_CANVAS_DOCUMENT_WORKSPACE_TYPE (workspace_id, type),
                INDEX IDX_CANVAS_DOCUMENT_USER (user_id),
                PRIMARY KEY(id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
        SQL);

        $this->addSql('ALTER TABLE canvas_documents ADD CONSTRAINT FK_CANVAS_DOCUMENT_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE canvas_documents ADD CONSTRAINT FK_CANVAS_DOCUMENT_USER FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        if (!$schema->hasTable('canvas_documents')) {
            return;
        }

        $this->addSql('ALTER TABLE canvas_documents DROP FOREIGN KEY FK_CANVAS_DOCUMENT_WORKSPACE');
        $this->addSql('ALTER TABLE canvas_documents DROP FOREIGN KEY FK_CANVAS_DOCUMENT_USER');
        $this->addSql('DROP TABLE canvas_documents');
    }
}
