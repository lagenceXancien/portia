<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version40800 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add editor collaboration sessions and revisions';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('editor_document_session')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE editor_document_session (
                    id BLOB NOT NULL PRIMARY KEY,
                    document_id BLOB NOT NULL,
                    workspace_id BLOB NOT NULL,
                    user_id BLOB NOT NULL,
                    tab_id VARCHAR(80) NOT NULL,
                    mode VARCHAR(24) DEFAULT 'viewing' NOT NULL,
                    focused_block_id VARCHAR(120) DEFAULT NULL,
                    selection_excerpt VARCHAR(240) DEFAULT NULL,
                    created_at DATETIME NOT NULL,
                    last_seen_at DATETIME NOT NULL,
                    FOREIGN KEY (document_id) REFERENCES library_item (id) ON DELETE CASCADE,
                    FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
                    FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE
                )
            SQL);

            $this->addSql('CREATE UNIQUE INDEX UNIQ_EDITOR_SESSION_DOCUMENT_USER_TAB ON editor_document_session (document_id, user_id, tab_id)');
            $this->addSql('CREATE INDEX IDX_EDITOR_SESSION_DOCUMENT_SEEN ON editor_document_session (document_id, last_seen_at)');
            $this->addSql('CREATE INDEX IDX_EDITOR_SESSION_WORKSPACE ON editor_document_session (workspace_id)');
            $this->addSql('CREATE INDEX IDX_EDITOR_SESSION_USER ON editor_document_session (user_id)');
        }

        if (!$schema->hasTable('editor_document_revision')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE editor_document_revision (
                    id BLOB NOT NULL PRIMARY KEY,
                    document_id BLOB NOT NULL,
                    workspace_id BLOB NOT NULL,
                    user_id BLOB NOT NULL,
                    title VARCHAR(255) DEFAULT NULL,
                    content CLOB NOT NULL,
                    editor_value CLOB NOT NULL,
                    version INTEGER NOT NULL,
                    reason VARCHAR(40) NOT NULL,
                    created_at DATETIME NOT NULL,
                    updated_at DATETIME DEFAULT NULL,
                    FOREIGN KEY (document_id) REFERENCES library_item (id) ON DELETE CASCADE,
                    FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
                    FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE
                )
            SQL);

            $this->addSql('CREATE INDEX IDX_EDITOR_REVISION_DOCUMENT_CREATED ON editor_document_revision (document_id, created_at)');
            $this->addSql('CREATE INDEX IDX_EDITOR_REVISION_WORKSPACE ON editor_document_revision (workspace_id)');
            $this->addSql('CREATE INDEX IDX_EDITOR_REVISION_USER ON editor_document_revision (user_id)');
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('editor_document_revision')) {
            $this->addSql('DROP TABLE editor_document_revision');
        }

        if ($schema->hasTable('editor_document_session')) {
            $this->addSql('DROP TABLE editor_document_session');
        }
    }
}
