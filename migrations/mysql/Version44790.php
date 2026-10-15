<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version44790 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Cites the exact pages behind a watch signal, not just their hosts.';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('watch_signal') && !$schema->getTable('watch_signal')->hasColumn('source_urls')) {
            $this->addSql(
                "ALTER TABLE watch_signal ADD source_urls JSON DEFAULT NULL COMMENT '(DC2Type:json)'"
            );
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('watch_signal') && $schema->getTable('watch_signal')->hasColumn('source_urls')) {
            $this->addSql('ALTER TABLE watch_signal DROP source_urls');
        }
    }
}
