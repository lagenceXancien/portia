<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version44780 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Turns a watch signal into a readable briefing: its nature, the date it happened '
            . 'and the article written about it, plus what the reader expects from the watch.';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('watch') && !$schema->getTable('watch')->hasColumn('objective')) {
            $this->addSql('ALTER TABLE watch ADD objective LONGTEXT DEFAULT NULL');
        }
        if (!$schema->hasTable('watch_signal')) {
            return;
        }
        $signals = $schema->getTable('watch_signal');
        if (!$signals->hasColumn('signal_type')) {
            $this->addSql('ALTER TABLE watch_signal ADD signal_type VARCHAR(32) DEFAULT NULL');
        }
        if (!$signals->hasColumn('event_date')) {
            $this->addSql('ALTER TABLE watch_signal ADD event_date DATETIME DEFAULT NULL');
        }
        if (!$signals->hasColumn('article')) {
            $this->addSql(
                "ALTER TABLE watch_signal ADD article JSON DEFAULT NULL COMMENT '(DC2Type:json)'"
            );
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('watch') && $schema->getTable('watch')->hasColumn('objective')) {
            $this->addSql('ALTER TABLE watch DROP objective');
        }
        if (!$schema->hasTable('watch_signal')) {
            return;
        }
        $signals = $schema->getTable('watch_signal');
        if ($signals->hasColumn('signal_type')) {
            $this->addSql('ALTER TABLE watch_signal DROP signal_type');
        }
        if ($signals->hasColumn('event_date')) {
            $this->addSql('ALTER TABLE watch_signal DROP event_date');
        }
        if ($signals->hasColumn('article')) {
            $this->addSql('ALTER TABLE watch_signal DROP article');
        }
    }
}
