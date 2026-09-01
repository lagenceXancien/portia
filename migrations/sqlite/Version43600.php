<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version43600 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adds atomic, privacy-preserving application rate limits.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('security_rate_limit')) {
            $this->addSql(
                'CREATE TABLE security_rate_limit ('
                . 'key_hash VARCHAR(64) NOT NULL, '
                . 'attempts INTEGER NOT NULL, '
                . 'window_expires_at BIGINT NOT NULL, '
                . 'PRIMARY KEY(key_hash))'
            );
            $this->addSql(
                'CREATE INDEX IDX_SECURITY_RATE_LIMIT_EXPIRY '
                . 'ON security_rate_limit (window_expires_at)'
            );
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('security_rate_limit')) {
            $this->addSql('DROP TABLE security_rate_limit');
        }
    }
}
