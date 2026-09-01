<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version43100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Converts legacy system work folders to client folders.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('work_folder')) {
            return;
        }

        $this->addSql("UPDATE work_folder SET type = 'client' WHERE type = 'system'");
    }

    public function down(Schema $schema): void
    {
        // Intentionally left blank: converted folders are now client folders and
        // cannot be safely distinguished from native clients after migration.
    }
}
