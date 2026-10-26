<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Who else a watch's alerts go to, and who asked to stop (trou n°9, 23/10). */
final class Version46820 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Watch alert recipients.';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('watch') && !$schema->getTable('watch')->hasColumn('alert_recipients')) {
            $this->addSql('ALTER TABLE watch ADD alert_recipients CLOB DEFAULT NULL');
        }
    }

    public function down(Schema $schema): void
    {
    }
}
