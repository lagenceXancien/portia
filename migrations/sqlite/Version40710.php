<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version40710 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Register missing editor migration tombstone';
    }

    public function up(Schema $schema): void
    {
        // Historical tombstone: this version was recorded in existing
        // databases but the migration file was not present in the codebase.
        // Current editor schema is defined by Version40700, Version40800,
        // and Version40810.
    }

    public function down(Schema $schema): void
    {
        // No-op tombstone.
    }
}
