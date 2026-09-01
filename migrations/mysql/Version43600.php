<?php

declare(strict_types=1);

namespace Migrations\MySql;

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
                . 'key_hash CHAR(64) NOT NULL, '
                . 'attempts INT UNSIGNED NOT NULL, '
                . 'window_expires_at BIGINT NOT NULL, '
                . 'INDEX IDX_SECURITY_RATE_LIMIT_EXPIRY (window_expires_at), '
                . 'PRIMARY KEY(key_hash)) '
                . 'DEFAULT CHARACTER SET utf8mb4 '
                . 'COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB'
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
