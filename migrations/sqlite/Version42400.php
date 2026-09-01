<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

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
                id BLOB NOT NULL,
                workspace_id BLOB NOT NULL,
                user_id BLOB NOT NULL,
                source_type VARCHAR(32) NOT NULL,
                source_id VARCHAR(255) DEFAULT NULL,
                source_hash VARCHAR(64) NOT NULL,
                fal_voice_id VARCHAR(255) NOT NULL,
                sample_url CLOB NOT NULL,
                label VARCHAR(255) NOT NULL,
                status VARCHAR(32) NOT NULL,
                failure_message CLOB DEFAULT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME DEFAULT NULL,
                PRIMARY KEY(id),
                FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
                FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE
            )'
        );
        $this->addSql('CREATE INDEX IDX_FAL_KLING_VOICE_WORKSPACE ON fal_kling_voice (workspace_id)');
        $this->addSql('CREATE INDEX IDX_FAL_KLING_VOICE_USER ON fal_kling_voice (user_id)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_FAL_KLING_VOICE_SOURCE ON fal_kling_voice (workspace_id, source_type, source_hash)');
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('fal_kling_voice')) {
            $this->addSql('DROP TABLE fal_kling_voice');
        }
    }
}
