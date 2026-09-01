<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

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
    state_hash VARCHAR(64) NOT NULL PRIMARY KEY,
    provider VARCHAR(32) NOT NULL,
    code_verifier VARCHAR(128) NOT NULL,
    nonce VARCHAR(128) DEFAULT NULL,
    browser_binding_hash VARCHAR(64) NOT NULL,
    intent VARCHAR(8) NOT NULL,
    link_user_id BLOB DEFAULT NULL,
    created_at DATETIME NOT NULL,
    expires_at DATETIME NOT NULL,
    CONSTRAINT FK_OAUTH_TRANSACTION_LINK_USER FOREIGN KEY (link_user_id) REFERENCES user (id) ON DELETE CASCADE
)
SQL);
            $this->addSql(
                'CREATE INDEX oauth_transaction_expires_idx ON oauth_transaction (expires_at)'
            );
            $this->addSql(
                'CREATE INDEX IDX_OAUTH_TRANSACTION_LINK_USER ON oauth_transaction (link_user_id)'
            );
        }

        if (!$schema->hasTable('federated_identity')) {
            $this->addSql(<<<'SQL'
CREATE TABLE federated_identity (
    provider VARCHAR(32) NOT NULL,
    subject VARCHAR(255) NOT NULL,
    user_id BLOB NOT NULL,
    email_at_link VARCHAR(320) NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (provider, subject),
    CONSTRAINT FK_FEDERATED_IDENTITY_USER FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE
)
SQL);
            $this->addSql(
                'CREATE UNIQUE INDEX federated_identity_user_provider_uniq ON federated_identity (user_id, provider)'
            );
            $this->addSql(
                'CREATE INDEX IDX_FEDERATED_IDENTITY_USER ON federated_identity (user_id)'
            );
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
