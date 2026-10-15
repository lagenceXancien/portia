<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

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
            $this->addSql('ALTER TABLE watch ADD COLUMN objective CLOB DEFAULT NULL');
        }
        if (!$schema->hasTable('watch_signal')) {
            return;
        }
        $signals = $schema->getTable('watch_signal');
        if (!$signals->hasColumn('signal_type')) {
            $this->addSql('ALTER TABLE watch_signal ADD COLUMN signal_type VARCHAR(32) DEFAULT NULL');
        }
        if (!$signals->hasColumn('event_date')) {
            $this->addSql('ALTER TABLE watch_signal ADD COLUMN event_date DATETIME DEFAULT NULL');
        }
        if (!$signals->hasColumn('article')) {
            $this->addSql('ALTER TABLE watch_signal ADD COLUMN article CLOB DEFAULT NULL');
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('watch') && $schema->getTable('watch')->hasColumn('objective')) {
            $this->addSql('ALTER TABLE watch DROP COLUMN objective');
        }
        if (!$schema->hasTable('watch_signal')) {
            return;
        }
        $signals = $schema->getTable('watch_signal');
        if ($signals->hasColumn('signal_type')) {
            $this->addSql('ALTER TABLE watch_signal DROP COLUMN signal_type');
        }
        if ($signals->hasColumn('event_date')) {
            $this->addSql('ALTER TABLE watch_signal DROP COLUMN event_date');
        }
        if ($signals->hasColumn('article')) {
            $this->addSql('ALTER TABLE watch_signal DROP COLUMN article');
        }
    }
}
