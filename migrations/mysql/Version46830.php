<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** « Report every change of the page » on a watch (trou n°14, 25/10). */
final class Version46830 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Watch every change.';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('watch') && !$schema->getTable('watch')->hasColumn('every_change')) {
            $this->addSql('ALTER TABLE watch ADD every_change TINYINT(1) DEFAULT 0 NOT NULL');
        }
    }

    public function down(Schema $schema): void
    {
    }
}
