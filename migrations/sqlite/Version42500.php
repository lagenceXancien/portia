<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version42500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adds client presentation documents, shares, recipients and comments.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('client_presentation')) {
            $this->addSql(
                'CREATE TABLE client_presentation (
                    id BLOB NOT NULL,
                    workspace_id BLOB NOT NULL,
                    user_id BLOB NOT NULL,
                    folder_id BLOB NOT NULL,
                    title VARCHAR(255) NOT NULL,
                    content JSON NOT NULL,
                    metadata JSON DEFAULT NULL,
                    status VARCHAR(32) NOT NULL,
                    review_status VARCHAR(32) NOT NULL,
                    public_token VARCHAR(96) DEFAULT NULL,
                    published_at DATETIME DEFAULT NULL,
                    expires_at DATETIME DEFAULT NULL,
                    created_at DATETIME NOT NULL,
                    updated_at DATETIME DEFAULT NULL,
                    PRIMARY KEY(id),
                    FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
                    FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE,
                    FOREIGN KEY (folder_id) REFERENCES work_folder (id) ON DELETE CASCADE
                )'
            );
            $this->addSql('CREATE INDEX IDX_CLIENT_PRESENTATION_FOLDER_UPDATED ON client_presentation (workspace_id, folder_id, updated_at)');
            $this->addSql('CREATE INDEX IDX_CLIENT_PRESENTATION_WORKSPACE_STATUS ON client_presentation (workspace_id, status)');
            $this->addSql('CREATE UNIQUE INDEX UNIQ_CLIENT_PRESENTATION_PUBLIC_TOKEN ON client_presentation (public_token)');
        }

        if (!$schema->hasTable('client_presentation_recipient')) {
            $this->addSql(
                'CREATE TABLE client_presentation_recipient (
                    id BLOB NOT NULL,
                    presentation_id BLOB NOT NULL,
                    contact_id BLOB DEFAULT NULL,
                    name VARCHAR(255) NOT NULL,
                    email VARCHAR(255) NOT NULL,
                    token VARCHAR(96) NOT NULL,
                    sent_at DATETIME DEFAULT NULL,
                    opened_at DATETIME DEFAULT NULL,
                    created_at DATETIME NOT NULL,
                    updated_at DATETIME DEFAULT NULL,
                    PRIMARY KEY(id),
                    FOREIGN KEY (presentation_id) REFERENCES client_presentation (id) ON DELETE CASCADE,
                    FOREIGN KEY (contact_id) REFERENCES work_folder_contact (id) ON DELETE SET NULL
                )'
            );
            $this->addSql('CREATE UNIQUE INDEX UNIQ_CLIENT_PRESENTATION_RECIPIENT_TOKEN ON client_presentation_recipient (token)');
        }

        if (!$schema->hasTable('client_presentation_comment')) {
            $this->addSql(
                'CREATE TABLE client_presentation_comment (
                    id BLOB NOT NULL,
                    presentation_id BLOB NOT NULL,
                    recipient_id BLOB DEFAULT NULL,
                    block_id VARCHAR(128) DEFAULT NULL,
                    asset_type VARCHAR(64) DEFAULT NULL,
                    asset_id VARCHAR(128) DEFAULT NULL,
                    author_name VARCHAR(255) NOT NULL,
                    author_email VARCHAR(255) NOT NULL,
                    message CLOB NOT NULL,
                    status VARCHAR(32) NOT NULL,
                    created_at DATETIME NOT NULL,
                    updated_at DATETIME DEFAULT NULL,
                    resolved_at DATETIME DEFAULT NULL,
                    PRIMARY KEY(id),
                    FOREIGN KEY (presentation_id) REFERENCES client_presentation (id) ON DELETE CASCADE,
                    FOREIGN KEY (recipient_id) REFERENCES client_presentation_recipient (id) ON DELETE SET NULL
                )'
            );
            $this->addSql('CREATE INDEX IDX_CLIENT_PRESENTATION_COMMENT_STATUS ON client_presentation_comment (presentation_id, status, created_at)');
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('client_presentation_comment')) {
            $this->addSql('DROP TABLE client_presentation_comment');
        }

        if ($schema->hasTable('client_presentation_recipient')) {
            $this->addSql('DROP TABLE client_presentation_recipient');
        }

        if ($schema->hasTable('client_presentation')) {
            $this->addSql('DROP TABLE client_presentation');
        }
    }
}
