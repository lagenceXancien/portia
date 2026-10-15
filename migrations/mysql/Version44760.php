<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version44760 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keeps watch signal provenance and freshness, run summaries and per user read state.';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('watch_signal')) {
            $signal = $schema->getTable('watch_signal');

            // Source domains are durable metadata: they must outlive the raw
            // evidence purged at 90 days, so they live on the signal rather
            // than behind a join on watch_document.
            if (!$signal->hasColumn('source_domains')) {
                $this->addSql(
                    "ALTER TABLE watch_signal ADD source_domains JSON DEFAULT NULL COMMENT '(DC2Type:json)'"
                );
            }

            if (!$signal->hasColumn('published_at')) {
                $this->addSql(
                    "ALTER TABLE watch_signal ADD published_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)'"
                );
            }
        }

        if ($schema->hasTable('watch_run') && !$schema->getTable('watch_run')->hasColumn('summary')) {
            $this->addSql('ALTER TABLE watch_run ADD summary LONGTEXT DEFAULT NULL');
        }

        if (!$schema->hasTable('watch_read_state')) {
            $this->addSql(
                'CREATE TABLE watch_read_state ('
                . "id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid_binary)', "
                . "user_id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid_binary)', "
                . "watch_id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid_binary)', "
                . "last_read_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)', "
                . 'UNIQUE INDEX UNIQ_WATCH_READ_STATE (user_id, watch_id), '
                . 'INDEX IDX_WATCH_READ_STATE_WATCH (watch_id), '
                . 'PRIMARY KEY(id)'
                . ') DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB'
            );
            $this->addSql(
                'ALTER TABLE watch_read_state ADD CONSTRAINT FK_WATCH_READ_STATE_USER '
                . 'FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE'
            );
            $this->addSql(
                'ALTER TABLE watch_read_state ADD CONSTRAINT FK_WATCH_READ_STATE_WATCH '
                . 'FOREIGN KEY (watch_id) REFERENCES watch (id) ON DELETE CASCADE'
            );
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('watch_read_state')) {
            $this->addSql('DROP TABLE watch_read_state');
        }

        if ($schema->hasTable('watch_run') && $schema->getTable('watch_run')->hasColumn('summary')) {
            $this->addSql('ALTER TABLE watch_run DROP summary');
        }

        if (!$schema->hasTable('watch_signal')) {
            return;
        }

        $signal = $schema->getTable('watch_signal');

        if ($signal->hasColumn('published_at')) {
            $this->addSql('ALTER TABLE watch_signal DROP published_at');
        }

        if ($signal->hasColumn('source_domains')) {
            $this->addSql('ALTER TABLE watch_signal DROP source_domains');
        }
    }
}
