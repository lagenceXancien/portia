<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version43500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Hashes expiring recovery tokens and adds optimistic locking for users.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('user')) {
            return;
        }

        $table = $schema->getTable('user');
        if (!$table->hasColumn('recovery_token_expires_at')) {
            $this->addSql(
                'ALTER TABLE user ADD COLUMN recovery_token_expires_at DATETIME DEFAULT NULL'
            );
        }
        if (!$table->hasColumn('lock_version')) {
            $this->addSql(
                'ALTER TABLE user ADD COLUMN lock_version INTEGER NOT NULL DEFAULT 1'
            );
        }

        $this->addSql(
            'UPDATE user SET recovery_token = NULL, recovery_token_expires_at = NULL'
        );
    }

    public function down(Schema $schema): void
    {
        if (!$schema->hasTable('user')) {
            return;
        }

        $table = $schema->getTable('user');
        if ($table->hasColumn('recovery_token_expires_at')) {
            $this->addSql('ALTER TABLE user DROP COLUMN recovery_token_expires_at');
        }
        if ($table->hasColumn('lock_version')) {
            $this->addSql('ALTER TABLE user DROP COLUMN lock_version');
        }
    }
}
