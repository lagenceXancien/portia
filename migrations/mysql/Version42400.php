<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version42400 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adds a fal.ai Kling voice cache for product voice control.';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('fal_kling_voice')) {
            return;
        }

        $this->addSql(
            'CREATE TABLE fal_kling_voice (
                id BINARY(16) NOT NULL COMMENT \'(DC2Type:uuid_binary)\',
                workspace_id BINARY(16) NOT NULL COMMENT \'(DC2Type:uuid_binary)\',
                user_id BINARY(16) NOT NULL COMMENT \'(DC2Type:uuid_binary)\',
                source_type VARCHAR(32) NOT NULL,
                source_id VARCHAR(255) DEFAULT NULL,
                source_hash VARCHAR(64) NOT NULL,
                fal_voice_id VARCHAR(255) NOT NULL,
                sample_url LONGTEXT NOT NULL,
                label VARCHAR(255) NOT NULL,
                status VARCHAR(32) NOT NULL,
                failure_message LONGTEXT DEFAULT NULL,
                created_at DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\',
                updated_at DATETIME DEFAULT NULL,
                INDEX IDX_FAL_KLING_VOICE_WORKSPACE (workspace_id),
                INDEX IDX_FAL_KLING_VOICE_USER (user_id),
                UNIQUE INDEX UNIQ_FAL_KLING_VOICE_SOURCE (workspace_id, source_type, source_hash),
                PRIMARY KEY(id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB'
        );
        $this->addSql('ALTER TABLE fal_kling_voice ADD CONSTRAINT FK_FAL_KLING_VOICE_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE fal_kling_voice ADD CONSTRAINT FK_FAL_KLING_VOICE_USER FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        if (!$schema->hasTable('fal_kling_voice')) {
            return;
        }

        $this->addSql('ALTER TABLE fal_kling_voice DROP FOREIGN KEY FK_FAL_KLING_VOICE_WORKSPACE');
        $this->addSql('ALTER TABLE fal_kling_voice DROP FOREIGN KEY FK_FAL_KLING_VOICE_USER');
        $this->addSql('DROP TABLE fal_kling_voice');
    }
}
