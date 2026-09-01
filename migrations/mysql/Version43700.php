<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version43700 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adds one-time OAuth transactions and provider-subject identities.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('oauth_transaction')) {
            $this->addSql(<<<'SQL'
CREATE TABLE oauth_transaction (
    state_hash VARCHAR(64) NOT NULL,
    provider VARCHAR(32) NOT NULL,
    code_verifier VARCHAR(128) NOT NULL,
    nonce VARCHAR(128) DEFAULT NULL,
    browser_binding_hash VARCHAR(64) NOT NULL,
    intent VARCHAR(8) NOT NULL,
    link_user_id BINARY(16) DEFAULT NULL,
    created_at DATETIME NOT NULL,
    expires_at DATETIME NOT NULL,
    PRIMARY KEY (state_hash),
    INDEX oauth_transaction_expires_idx (expires_at),
    INDEX IDX_OAUTH_TRANSACTION_LINK_USER (link_user_id),
    CONSTRAINT FK_OAUTH_TRANSACTION_LINK_USER FOREIGN KEY (link_user_id) REFERENCES `user` (id) ON DELETE CASCADE
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
SQL);
        }

        if (!$schema->hasTable('federated_identity')) {
            $this->addSql(<<<'SQL'
CREATE TABLE federated_identity (
    provider VARCHAR(32) NOT NULL,
    subject VARCHAR(255) COLLATE utf8mb4_bin NOT NULL,
    user_id BINARY(16) NOT NULL,
    email_at_link VARCHAR(320) NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (provider, subject),
    UNIQUE INDEX federated_identity_user_provider_uniq (user_id, provider),
    INDEX IDX_FEDERATED_IDENTITY_USER (user_id),
    CONSTRAINT FK_FEDERATED_IDENTITY_USER FOREIGN KEY (user_id) REFERENCES `user` (id) ON DELETE CASCADE
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
SQL);
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('oauth_transaction')) {
            $this->addSql('DROP TABLE oauth_transaction');
        }
        if ($schema->hasTable('federated_identity')) {
            $this->addSql('DROP TABLE federated_identity');
        }
    }
}
