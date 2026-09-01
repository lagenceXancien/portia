<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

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
                id BLOB NOT NULL PRIMARY KEY,
                workspace_id BLOB NOT NULL,
                user_id BLOB NOT NULL,
                title VARCHAR(255) NOT NULL,
                type VARCHAR(32) NOT NULL,
                snapshot CLOB NOT NULL,
                metadata CLOB DEFAULT NULL,
                version INTEGER DEFAULT 1 NOT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME DEFAULT NULL,
                FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
                FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE
            )
        SQL);

        $this->addSql('CREATE INDEX IDX_CANVAS_DOCUMENT_WORKSPACE_UPDATED ON canvas_documents (workspace_id, updated_at)');
        $this->addSql('CREATE INDEX IDX_CANVAS_DOCUMENT_WORKSPACE_TYPE ON canvas_documents (workspace_id, type)');
        $this->addSql('CREATE INDEX IDX_CANVAS_DOCUMENT_USER ON canvas_documents (user_id)');
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('canvas_documents')) {
            $this->addSql('DROP TABLE canvas_documents');
        }
    }
}
