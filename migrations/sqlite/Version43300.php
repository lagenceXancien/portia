<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version43300 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adds the additive Avatawork 4.1 message, import, expiry, and usage-session fields.';
    }

    public function up(Schema $schema): void
    {
        $this->addColumnIfMissing(
            $schema,
            'import_job',
            'meta',
            'ALTER TABLE import_job ADD COLUMN meta CLOB DEFAULT NULL'
        );
        $this->addColumnIfMissing(
            $schema,
            'library_item',
            'expires_at',
            'ALTER TABLE library_item ADD COLUMN expires_at DATETIME DEFAULT NULL'
        );
        $this->addColumnIfMissing(
            $schema,
            'message',
            'parts',
            'ALTER TABLE message ADD COLUMN parts CLOB DEFAULT NULL'
        );
        $this->addColumnIfMissing(
            $schema,
            'workspace',
            'usage_session_resets_at',
            'ALTER TABLE workspace ADD COLUMN usage_session_resets_at DATETIME DEFAULT NULL'
        );
        $this->addColumnIfMissing(
            $schema,
            'workspace',
            'usage_session_credit_count',
            'ALTER TABLE workspace ADD COLUMN usage_session_credit_count NUMERIC(23, 11) DEFAULT NULL'
        );
        $this->addColumnIfMissing(
            $schema,
            'chatbot_message',
            'parts',
            'ALTER TABLE chatbot_message ADD COLUMN parts CLOB DEFAULT NULL'
        );
    }

    public function down(Schema $schema): void
    {
        $this->dropColumnIfPresent($schema, 'chatbot_message', 'parts');
        $this->dropColumnIfPresent($schema, 'workspace', 'usage_session_credit_count');
        $this->dropColumnIfPresent($schema, 'workspace', 'usage_session_resets_at');
        $this->dropColumnIfPresent($schema, 'message', 'parts');
        $this->dropColumnIfPresent($schema, 'library_item', 'expires_at');
        $this->dropColumnIfPresent($schema, 'import_job', 'meta');
    }

    private function addColumnIfMissing(
        Schema $schema,
        string $table,
        string $column,
        string $sql
    ): void {
        if ($schema->hasTable($table) && !$schema->getTable($table)->hasColumn($column)) {
            $this->addSql($sql);
        }
    }

    private function dropColumnIfPresent(Schema $schema, string $table, string $column): void
    {
        if ($schema->hasTable($table) && $schema->getTable($table)->hasColumn($column)) {
            $this->addSql(sprintf('ALTER TABLE %s DROP COLUMN %s', $table, $column));
        }
    }
}
