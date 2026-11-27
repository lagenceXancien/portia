<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Migrations\MySql\Version47100 as Catalogue;

// Migrations are loaded by folder, not autoloaded: the roles live in the MySQL one.
require_once __DIR__ . '/../mysql/Version47100.php';

/**
 * Same roles as the MySQL migration (22/10). Schema and rows are guarded
 * separately: a fresh installation builds the tables from the entities and
 * runs this migration for the rows only (Installation/SchemeApi).
 */
final class Version47100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Admin roles: admin_role table, user.admin_role_id, the system role and four templates.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('admin_role')) {
            $this->addSql(
                'CREATE TABLE admin_role ('
                . 'id BLOB NOT NULL PRIMARY KEY, '
                . 'name VARCHAR(64) NOT NULL, '
                . 'description VARCHAR(255) DEFAULT NULL, '
                . 'permissions CLOB NOT NULL, '
                . 'is_system BOOLEAN DEFAULT 0 NOT NULL, '
                . 'created_at DATETIME NOT NULL, '
                . 'updated_at DATETIME DEFAULT NULL'
                . ')'
            );
            $this->addSql('CREATE UNIQUE INDEX uniq_admin_role_name ON admin_role (name)');
        }
        if ($schema->hasTable('user') && !$schema->getTable('user')->hasColumn('admin_role_id')) {
            $this->addSql(
                'ALTER TABLE user ADD COLUMN admin_role_id BLOB DEFAULT NULL '
                . 'REFERENCES admin_role (id) ON DELETE RESTRICT'
            );
            $this->addSql('CREATE INDEX IDX_8D93D649123FA025 ON user (admin_role_id)');
        }

        $this->addSql(
            'INSERT OR IGNORE INTO admin_role (id, name, description, permissions, is_system, created_at) VALUES ('
            . self::id('Super administrateur') . ", 'Super administrateur', "
            . $this->connection->quote(Catalogue::SYSTEM_DESCRIPTION) . ", '[]', 1, CURRENT_TIMESTAMP)"
        );
        foreach (Catalogue::TEMPLATES as $name => $template) {
            $this->addSql(
                'INSERT OR IGNORE INTO admin_role (id, name, description, permissions, is_system, created_at) VALUES ('
                . self::id($name) . ', ' . $this->connection->quote($name) . ', '
                . $this->connection->quote($template['description']) . ', '
                . $this->connection->quote(json_encode(Catalogue::permissions($name))) . ', 0, CURRENT_TIMESTAMP)'
            );
        }

        $this->addSql(
            'UPDATE user SET admin_role_id = ' . self::id('Super administrateur')
            . ' WHERE role = 1 AND admin_role_id IS NULL'
        );
    }

    public function down(Schema $schema): void
    {
        if (!$schema->hasTable('admin_role')) {
            return;
        }
        // SQLite cannot drop a column that carries a foreign key: the column
        // is emptied and stays, the table goes.
        $this->addSql('UPDATE user SET admin_role_id = NULL');
        $this->addSql('DROP INDEX IF EXISTS IDX_8D93D649123FA025');
        $this->addSql('DROP TABLE admin_role');
    }

    private static function id(string $name): string
    {
        return "X'" . str_replace('-', '', Catalogue::IDS[$name]) . "'";
    }
}
