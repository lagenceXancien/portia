<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version43800 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adds a revocable user session generation.';
    }

    public function up(Schema $schema): void
    {
        $table = $schema->getTable('user');
        if (!$table->hasColumn('session_version')) {
            $this->addSql(
                'ALTER TABLE user ADD COLUMN session_version '
                . 'INTEGER NOT NULL DEFAULT 1'
            );
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->getTable('user')->hasColumn('session_version')) {
            $this->addSql('ALTER TABLE user DROP COLUMN session_version');
        }
    }
}
