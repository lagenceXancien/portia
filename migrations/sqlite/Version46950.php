<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Portia on the person's computer (24/11): a pairing waits for its code to be confirmed, a computer holds its
 * token, and an action is what the Chat asks the computer to do and what came back.
 */
final class Version46950 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Companion pairings, computers and actions.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('companion_pairing')) {
            $this->addSql(
                'CREATE TABLE companion_pairing ('
                . 'id BLOB NOT NULL PRIMARY KEY, '
                . 'code VARCHAR(9) NOT NULL, '
                . 'secret_hash VARCHAR(64) NOT NULL, '
                . 'name VARCHAR(80) NOT NULL, '
                . 'platform VARCHAR(16) NOT NULL, '
                . 'version VARCHAR(32) NOT NULL, '
                . 'status VARCHAR(16) NOT NULL, '
                . 'user_id BLOB DEFAULT NULL, '
                . 'created_at DATETIME NOT NULL, '
                . 'expires_at DATETIME NOT NULL, '
                . 'CONSTRAINT FK_COMPANION_PAIRING_USER FOREIGN KEY(user_id) REFERENCES user(id) ON DELETE CASCADE'
                . ')'
            );
            $this->addSql('CREATE UNIQUE INDEX UNIQ_COMPANION_PAIRING_CODE ON companion_pairing(code)');
        }
        if (!$schema->hasTable('companion_device')) {
            $this->addSql(
                'CREATE TABLE companion_device ('
                . 'id BLOB NOT NULL PRIMARY KEY, '
                . 'user_id BLOB NOT NULL, '
                . 'name VARCHAR(80) NOT NULL, '
                . 'platform VARCHAR(16) NOT NULL, '
                . 'version VARCHAR(32) NOT NULL, '
                . 'token_hash VARCHAR(64) NOT NULL, '
                . 'folders CLOB DEFAULT NULL, '
                . 'created_at DATETIME NOT NULL, '
                . 'last_seen_at DATETIME DEFAULT NULL, '
                . 'CONSTRAINT FK_COMPANION_DEVICE_USER FOREIGN KEY(user_id) REFERENCES user(id) ON DELETE CASCADE'
                . ')'
            );
            $this->addSql('CREATE UNIQUE INDEX UNIQ_COMPANION_DEVICE_TOKEN ON companion_device(token_hash)');
            $this->addSql('CREATE INDEX IDX_COMPANION_DEVICE_USER ON companion_device(user_id)');
        }
        if (!$schema->hasTable('companion_action')) {
            $this->addSql(
                'CREATE TABLE companion_action ('
                . 'id BLOB NOT NULL PRIMARY KEY, '
                . 'device_id BLOB NOT NULL, '
                . 'workspace_id BLOB NOT NULL, '
                . 'user_id BLOB NOT NULL, '
                . 'conversation_title VARCHAR(255) NOT NULL, '
                . 'kind VARCHAR(24) NOT NULL, '
                . 'params CLOB NOT NULL, '
                . 'status VARCHAR(16) NOT NULL, '
                . 'result CLOB DEFAULT NULL, '
                . 'created_at DATETIME NOT NULL, '
                . 'finished_at DATETIME DEFAULT NULL, '
                . 'CONSTRAINT FK_COMPANION_ACTION_DEVICE FOREIGN KEY(device_id) REFERENCES companion_device(id) ON DELETE CASCADE, '
                . 'CONSTRAINT FK_COMPANION_ACTION_WORKSPACE FOREIGN KEY(workspace_id) REFERENCES workspace(id) ON DELETE CASCADE, '
                . 'CONSTRAINT FK_COMPANION_ACTION_USER FOREIGN KEY(user_id) REFERENCES user(id) ON DELETE CASCADE'
                . ')'
            );
            $this->addSql('CREATE INDEX IDX_COMPANION_ACTION_QUEUE ON companion_action(device_id,status,created_at)');
        }
    }

    public function down(Schema $schema): void
    {
    }
}
