<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version44770 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Stores the follow-up questions written alongside a watch run summary.';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('watch_run') && !$schema->getTable('watch_run')->hasColumn('follow_ups')) {
            $this->addSql(
                "ALTER TABLE watch_run ADD follow_ups JSON DEFAULT NULL COMMENT '(DC2Type:json)'"
            );
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('watch_run') && $schema->getTable('watch_run')->hasColumn('follow_ups')) {
            $this->addSql('ALTER TABLE watch_run DROP follow_ups');
        }
    }
}
