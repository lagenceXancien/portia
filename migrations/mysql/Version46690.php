<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version46690 extends AbstractMigration
{
    public function getDescription(): string { return 'Add the brand kit of a client folder (t13).'; }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('work_folder') && !$schema->getTable('work_folder')->hasColumn('client_brand_kit')) {
            $this->addSql('ALTER TABLE work_folder ADD client_brand_kit LONGTEXT DEFAULT NULL');
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('work_folder') && $schema->getTable('work_folder')->hasColumn('client_brand_kit')) {
            $this->addSql('ALTER TABLE work_folder DROP COLUMN client_brand_kit');
        }
    }
}
