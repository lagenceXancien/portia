<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Portia on the person's computer (24/11): a pairing waits for its code to be confirmed, a computer holds its
 * token, and an action is what the Chat asks the computer to do and what came back.
 */
final class Version46950 extends AbstractMigration
{
    private const TAIL = ') DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE=InnoDB';

    public function getDescription(): string
    {
        return 'Companion pairings, computers and actions.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('companion_pairing')) {
            $this->addSql(
                'CREATE TABLE companion_pairing ('
                . 'id BINARY(16) NOT NULL, '
                . 'code VARCHAR(9) NOT NULL, '
                . 'secret_hash VARCHAR(64) NOT NULL, '
                . 'name VARCHAR(80) NOT NULL, '
                . 'platform VARCHAR(16) NOT NULL, '
                . 'version VARCHAR(32) NOT NULL, '
                . 'status VARCHAR(16) NOT NULL, '
                . 'user_id BINARY(16) DEFAULT NULL, '
                . 'created_at DATETIME NOT NULL, '
                . 'expires_at DATETIME NOT NULL, '
                . 'PRIMARY KEY(id), '
                . 'UNIQUE INDEX UNIQ_COMPANION_PAIRING_CODE(code), '
                . 'CONSTRAINT FK_COMPANION_PAIRING_USER FOREIGN KEY(user_id) REFERENCES user(id) ON DELETE CASCADE'
                . self::TAIL
            );
        }
        if (!$schema->hasTable('companion_device')) {
            $this->addSql(
                'CREATE TABLE companion_device ('
                . 'id BINARY(16) NOT NULL, '
                . 'user_id BINARY(16) NOT NULL, '
                . 'name VARCHAR(80) NOT NULL, '
                . 'platform VARCHAR(16) NOT NULL, '
                . 'version VARCHAR(32) NOT NULL, '
                . 'token_hash VARCHAR(64) NOT NULL, '
                . 'folders LONGTEXT DEFAULT NULL, '
                . 'created_at DATETIME NOT NULL, '
                . 'last_seen_at DATETIME DEFAULT NULL, '
                . 'PRIMARY KEY(id), '
                . 'UNIQUE INDEX UNIQ_COMPANION_DEVICE_TOKEN(token_hash), '
                . 'INDEX IDX_COMPANION_DEVICE_USER(user_id), '
                . 'CONSTRAINT FK_COMPANION_DEVICE_USER FOREIGN KEY(user_id) REFERENCES user(id) ON DELETE CASCADE'
                . self::TAIL
            );
        }
        if (!$schema->hasTable('companion_action')) {
            $this->addSql(
                'CREATE TABLE companion_action ('
                . 'id BINARY(16) NOT NULL, '
                . 'device_id BINARY(16) NOT NULL, '
                . 'workspace_id BINARY(16) NOT NULL, '
                . 'user_id BINARY(16) NOT NULL, '
                . 'conversation_title VARCHAR(255) NOT NULL, '
                . 'kind VARCHAR(24) NOT NULL, '
                . 'params LONGTEXT NOT NULL, '
                . 'status VARCHAR(16) NOT NULL, '
                . 'result LONGTEXT DEFAULT NULL, '
                . 'created_at DATETIME NOT NULL, '
                . 'finished_at DATETIME DEFAULT NULL, '
                . 'PRIMARY KEY(id), '
                // The computer asks for its oldest waiting action.
                . 'INDEX IDX_COMPANION_ACTION_QUEUE(device_id,status,created_at), '
                . 'CONSTRAINT FK_COMPANION_ACTION_DEVICE FOREIGN KEY(device_id) REFERENCES companion_device(id) ON DELETE CASCADE, '
                . 'CONSTRAINT FK_COMPANION_ACTION_WORKSPACE FOREIGN KEY(workspace_id) REFERENCES workspace(id) ON DELETE CASCADE, '
                . 'CONSTRAINT FK_COMPANION_ACTION_USER FOREIGN KEY(user_id) REFERENCES user(id) ON DELETE CASCADE'
                . self::TAIL
            );
        }
    }

    public function down(Schema $schema): void
    {
    }
}
