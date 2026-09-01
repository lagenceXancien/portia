<?php

declare(strict_types=1);

namespace Migrations\MySql;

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
                    id BINARY(16) NOT NULL,
                    document_id BINARY(16) NOT NULL,
                    workspace_id BINARY(16) NOT NULL,
                    user_id BINARY(16) NOT NULL,
                    tab_id VARCHAR(80) NOT NULL,
                    mode VARCHAR(24) DEFAULT 'viewing' NOT NULL,
                    focused_block_id VARCHAR(120) DEFAULT NULL,
                    selection_excerpt VARCHAR(240) DEFAULT NULL,
                    created_at DATETIME NOT NULL,
                    last_seen_at DATETIME NOT NULL,
                    UNIQUE INDEX UNIQ_EDITOR_SESSION_DOCUMENT_USER_TAB (document_id, user_id, tab_id),
                    INDEX IDX_EDITOR_SESSION_DOCUMENT_SEEN (document_id, last_seen_at),
                    INDEX IDX_EDITOR_SESSION_WORKSPACE (workspace_id),
                    INDEX IDX_EDITOR_SESSION_USER (user_id),
                    PRIMARY KEY(id)
                ) DEFAULT CHARACTER SET utf8mb4
            SQL);

            $this->addSql('ALTER TABLE editor_document_session ADD CONSTRAINT FK_EDITOR_SESSION_DOCUMENT FOREIGN KEY (document_id) REFERENCES library_item (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE editor_document_session ADD CONSTRAINT FK_EDITOR_SESSION_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE editor_document_session ADD CONSTRAINT FK_EDITOR_SESSION_USER FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE');
        }

        if (!$schema->hasTable('editor_document_revision')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE editor_document_revision (
                    id BINARY(16) NOT NULL,
                    document_id BINARY(16) NOT NULL,
                    workspace_id BINARY(16) NOT NULL,
                    user_id BINARY(16) NOT NULL,
                    title VARCHAR(255) DEFAULT NULL,
                    content LONGTEXT NOT NULL,
                    editor_value JSON NOT NULL,
                    version INT NOT NULL,
                    reason VARCHAR(40) NOT NULL,
                    created_at DATETIME NOT NULL,
                    updated_at DATETIME DEFAULT NULL,
                    INDEX IDX_EDITOR_REVISION_DOCUMENT_CREATED (document_id, created_at),
                    INDEX IDX_EDITOR_REVISION_WORKSPACE (workspace_id),
                    INDEX IDX_EDITOR_REVISION_USER (user_id),
                    PRIMARY KEY(id)
                ) DEFAULT CHARACTER SET utf8mb4
            SQL);

            $this->addSql('ALTER TABLE editor_document_revision ADD CONSTRAINT FK_EDITOR_REVISION_DOCUMENT FOREIGN KEY (document_id) REFERENCES library_item (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE editor_document_revision ADD CONSTRAINT FK_EDITOR_REVISION_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE editor_document_revision ADD CONSTRAINT FK_EDITOR_REVISION_USER FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE');
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('editor_document_revision')) {
            $this->addSql('ALTER TABLE editor_document_revision DROP FOREIGN KEY FK_EDITOR_REVISION_DOCUMENT');
            $this->addSql('ALTER TABLE editor_document_revision DROP FOREIGN KEY FK_EDITOR_REVISION_WORKSPACE');
            $this->addSql('ALTER TABLE editor_document_revision DROP FOREIGN KEY FK_EDITOR_REVISION_USER');
            $this->addSql('DROP TABLE editor_document_revision');
        }

        if ($schema->hasTable('editor_document_session')) {
            $this->addSql('ALTER TABLE editor_document_session DROP FOREIGN KEY FK_EDITOR_SESSION_DOCUMENT');
            $this->addSql('ALTER TABLE editor_document_session DROP FOREIGN KEY FK_EDITOR_SESSION_WORKSPACE');
            $this->addSql('ALTER TABLE editor_document_session DROP FOREIGN KEY FK_EDITOR_SESSION_USER');
            $this->addSql('DROP TABLE editor_document_session');
        }
    }
}
