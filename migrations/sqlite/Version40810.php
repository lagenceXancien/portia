<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version40810 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Align editor document nullable STI columns with Doctrine mapping';
    }

    public function up(Schema $schema): void
    {
        // SQLite cannot drop a NOT NULL constraint with ALTER COLUMN.
        // Existing rows keep working because editor code normalizes null versions to 0.
    }

    public function down(Schema $schema): void
    {
        // No-op; see up().
    }
}
