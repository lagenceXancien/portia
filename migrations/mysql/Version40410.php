<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version40410 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Register legacy MySQL migration tombstone';
    }

    public function up(Schema $schema): void
    {
        // Keep this version available for databases that already executed it.
        // The original migration source was missing from the repository.
        $this->addSql('SELECT 1');
    }

    public function down(Schema $schema): void
    {
        // Intentionally no-op: this tombstone does not own schema changes.
    }
}
