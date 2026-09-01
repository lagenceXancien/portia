<?php

declare(strict_types=1);

namespace Migrations\MySql;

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
                    id BINARY(16) NOT NULL COMMENT \'(DC2Type:uuid_binary)\',
                    workspace_id BINARY(16) NOT NULL COMMENT \'(DC2Type:uuid_binary)\',
                    user_id BINARY(16) NOT NULL COMMENT \'(DC2Type:uuid_binary)\',
                    folder_id BINARY(16) NOT NULL COMMENT \'(DC2Type:uuid_binary)\',
                    title VARCHAR(255) NOT NULL,
                    content JSON NOT NULL,
                    metadata JSON DEFAULT NULL,
                    status VARCHAR(32) NOT NULL,
                    review_status VARCHAR(32) NOT NULL,
                    public_token VARCHAR(96) DEFAULT NULL,
                    published_at DATETIME DEFAULT NULL,
                    expires_at DATETIME DEFAULT NULL,
                    created_at DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\',
                    updated_at DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\',
                    INDEX IDX_CLIENT_PRESENTATION_FOLDER_UPDATED (workspace_id, folder_id, updated_at),
                    INDEX IDX_CLIENT_PRESENTATION_WORKSPACE_STATUS (workspace_id, status),
                    UNIQUE INDEX UNIQ_CLIENT_PRESENTATION_PUBLIC_TOKEN (public_token),
                    PRIMARY KEY(id)
                ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB'
            );
            $this->addSql('ALTER TABLE client_presentation ADD CONSTRAINT FK_CLIENT_PRESENTATION_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE client_presentation ADD CONSTRAINT FK_CLIENT_PRESENTATION_USER FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE client_presentation ADD CONSTRAINT FK_CLIENT_PRESENTATION_FOLDER FOREIGN KEY (folder_id) REFERENCES work_folder (id) ON DELETE CASCADE');
        }

        if (!$schema->hasTable('client_presentation_recipient')) {
            $this->addSql(
                'CREATE TABLE client_presentation_recipient (
                    id BINARY(16) NOT NULL COMMENT \'(DC2Type:uuid_binary)\',
                    presentation_id BINARY(16) NOT NULL COMMENT \'(DC2Type:uuid_binary)\',
                    contact_id BINARY(16) DEFAULT NULL COMMENT \'(DC2Type:uuid_binary)\',
                    name VARCHAR(255) NOT NULL,
                    email VARCHAR(255) NOT NULL,
                    token VARCHAR(96) NOT NULL,
                    sent_at DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\',
                    opened_at DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\',
                    created_at DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\',
                    updated_at DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\',
                    UNIQUE INDEX UNIQ_CLIENT_PRESENTATION_RECIPIENT_TOKEN (token),
                    INDEX IDX_CLIENT_PRESENTATION_RECIPIENT_PRESENTATION (presentation_id),
                    INDEX IDX_CLIENT_PRESENTATION_RECIPIENT_CONTACT (contact_id),
                    PRIMARY KEY(id)
                ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB'
            );
            $this->addSql('ALTER TABLE client_presentation_recipient ADD CONSTRAINT FK_CLIENT_PRESENTATION_RECIPIENT_PRESENTATION FOREIGN KEY (presentation_id) REFERENCES client_presentation (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE client_presentation_recipient ADD CONSTRAINT FK_CLIENT_PRESENTATION_RECIPIENT_CONTACT FOREIGN KEY (contact_id) REFERENCES work_folder_contact (id) ON DELETE SET NULL');
        }

        if (!$schema->hasTable('client_presentation_comment')) {
            $this->addSql(
                'CREATE TABLE client_presentation_comment (
                    id BINARY(16) NOT NULL COMMENT \'(DC2Type:uuid_binary)\',
                    presentation_id BINARY(16) NOT NULL COMMENT \'(DC2Type:uuid_binary)\',
                    recipient_id BINARY(16) DEFAULT NULL COMMENT \'(DC2Type:uuid_binary)\',
                    block_id VARCHAR(128) DEFAULT NULL,
                    asset_type VARCHAR(64) DEFAULT NULL,
                    asset_id VARCHAR(128) DEFAULT NULL,
                    author_name VARCHAR(255) NOT NULL,
                    author_email VARCHAR(255) NOT NULL,
                    message LONGTEXT NOT NULL,
                    status VARCHAR(32) NOT NULL,
                    created_at DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\',
                    updated_at DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\',
                    resolved_at DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\',
                    INDEX IDX_CLIENT_PRESENTATION_COMMENT_STATUS (presentation_id, status, created_at),
                    INDEX IDX_CLIENT_PRESENTATION_COMMENT_RECIPIENT (recipient_id),
                    PRIMARY KEY(id)
                ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB'
            );
            $this->addSql('ALTER TABLE client_presentation_comment ADD CONSTRAINT FK_CLIENT_PRESENTATION_COMMENT_PRESENTATION FOREIGN KEY (presentation_id) REFERENCES client_presentation (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE client_presentation_comment ADD CONSTRAINT FK_CLIENT_PRESENTATION_COMMENT_RECIPIENT FOREIGN KEY (recipient_id) REFERENCES client_presentation_recipient (id) ON DELETE SET NULL');
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('client_presentation_comment')) {
            $this->addSql('ALTER TABLE client_presentation_comment DROP FOREIGN KEY FK_CLIENT_PRESENTATION_COMMENT_PRESENTATION');
            $this->addSql('ALTER TABLE client_presentation_comment DROP FOREIGN KEY FK_CLIENT_PRESENTATION_COMMENT_RECIPIENT');
            $this->addSql('DROP TABLE client_presentation_comment');
        }

        if ($schema->hasTable('client_presentation_recipient')) {
            $this->addSql('ALTER TABLE client_presentation_recipient DROP FOREIGN KEY FK_CLIENT_PRESENTATION_RECIPIENT_PRESENTATION');
            $this->addSql('ALTER TABLE client_presentation_recipient DROP FOREIGN KEY FK_CLIENT_PRESENTATION_RECIPIENT_CONTACT');
            $this->addSql('DROP TABLE client_presentation_recipient');
        }

        if ($schema->hasTable('client_presentation')) {
            $this->addSql('ALTER TABLE client_presentation DROP FOREIGN KEY FK_CLIENT_PRESENTATION_WORKSPACE');
            $this->addSql('ALTER TABLE client_presentation DROP FOREIGN KEY FK_CLIENT_PRESENTATION_USER');
            $this->addSql('ALTER TABLE client_presentation DROP FOREIGN KEY FK_CLIENT_PRESENTATION_FOLDER');
            $this->addSql('DROP TABLE client_presentation');
        }
    }
}
