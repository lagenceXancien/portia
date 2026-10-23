<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use User\Domain\Entities\AdminRoleEntity;

/**
 * Custom back-office roles, lot 1 (spec of 22/10): the admin_role table, the
 * user.admin_role_id column, the system role « Super administrateur » and
 * four editable templates. Every current administrator becomes Super
 * administrateur, so nothing changes for them.
 *
 * Schema and rows are guarded separately: a fresh SQLite installation builds
 * the tables from the entities and runs this migration for the rows only.
 */
final class Version46810 extends AbstractMigration
{
    /** Fixed ids, the same on every platform, so the docs and the support can name them. */
    public const IDS = [
        'Super administrateur' => AdminRoleEntity::SYSTEM_ID,
        'Support' => '01999999-0000-7000-8000-00000000a002',
        'Facturation' => '01999999-0000-7000-8000-00000000a003',
        'Catalogue IA' => '01999999-0000-7000-8000-00000000a004',
        'Lecture seule' => '01999999-0000-7000-8000-00000000a005',
    ];

    public const SYSTEM_DESCRIPTION = 'Tous les droits, ceux ajoutés plus tard compris.';

    private const MODULES = [
        'dashboard', 'analytics', 'feedback', 'catalog', 'assistants', 'agents', 'connectors', 'voices',
        'models', 'plans', 'orders', 'coupons', 'affiliates', 'users', 'workspaces', 'extensions',
        'settings', 'system',
    ];

    /**
     * The catalogue of the spec: G = view + manage, V = view, - = nothing,
     * in the order of MODULES. Sensitive actions stay unchecked everywhere.
     * Names and descriptions are data in French, like the rest of the admin.
     */
    public const TEMPLATES = [
        'Support' => [
            'description' => 'Répond aux utilisateurs : comptes, espaces et retours ; lit le reste.',
            'grid' => 'VVGVVVVVVVV--GG-VV',
        ],
        'Facturation' => [
            'description' => 'Plans, commandes, abonnements, coupons et affiliés ; lit les comptes.',
            'grid' => 'VV-------GGGGVV---',
        ],
        'Catalogue IA' => [
            'description' => 'Modèles de contenu, assistants, agents, connecteurs, voix et modèles IA.',
            'grid' => 'VVGGGGGGGV------V-',
        ],
        'Lecture seule' => [
            'description' => 'Voit toutes les pages, ne modifie rien.',
            'grid' => 'VVVVVVVVVVVVVVVVVV',
        ],
    ];

    public function getDescription(): string
    {
        return 'Admin roles: admin_role table, user.admin_role_id, the system role and four templates.';
    }

    /** @return list<string> The permission keys of a template. */
    public static function permissions(string $template): array
    {
        $keys = [];
        foreach (str_split(self::TEMPLATES[$template]['grid']) as $index => $right) {
            if ($right === '-') {
                continue;
            }
            $module = self::MODULES[$index];
            $keys[] = 'admin.' . $module . '.view';
            if ($right === 'G') {
                $keys[] = 'admin.' . $module . '.manage';
            }
        }

        return $keys;
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('admin_role')) {
            $this->addSql(
                'CREATE TABLE admin_role ('
                . 'id BINARY(16) NOT NULL, '
                . 'name VARCHAR(64) NOT NULL, '
                . 'description VARCHAR(255) DEFAULT NULL, '
                . 'permissions JSON NOT NULL, '
                . 'is_system TINYINT(1) DEFAULT 0 NOT NULL, '
                . 'created_at DATETIME NOT NULL, '
                . 'updated_at DATETIME DEFAULT NULL, '
                . 'UNIQUE INDEX uniq_admin_role_name (name), '
                . 'PRIMARY KEY(id)'
                . ') DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB'
            );
        }
        if ($schema->hasTable('user') && !$schema->getTable('user')->hasColumn('admin_role_id')) {
            // Names and types as Doctrine generates them (no type comment on this
            // DBAL), so the schema drift stays nil.
            $this->addSql('ALTER TABLE `user` ADD admin_role_id BINARY(16) DEFAULT NULL');
            $this->addSql(
                'ALTER TABLE `user` ADD CONSTRAINT FK_8D93D649123FA025 FOREIGN KEY (admin_role_id) '
                . 'REFERENCES admin_role (id) ON DELETE RESTRICT'
            );
            $this->addSql('CREATE INDEX IDX_8D93D649123FA025 ON `user` (admin_role_id)');
        }

        $this->addSql(
            'INSERT IGNORE INTO admin_role (id, name, description, permissions, is_system, created_at) VALUES ('
            . self::id('Super administrateur') . ", 'Super administrateur', "
            . $this->connection->quote(self::SYSTEM_DESCRIPTION) . ", '[]', 1, NOW())"
        );
        foreach (self::TEMPLATES as $name => $template) {
            $this->addSql(
                'INSERT IGNORE INTO admin_role (id, name, description, permissions, is_system, created_at) VALUES ('
                . self::id($name) . ', ' . $this->connection->quote($name) . ', '
                . $this->connection->quote($template['description']) . ', '
                . $this->connection->quote(json_encode(self::permissions($name))) . ', 0, NOW())'
            );
        }

        // Nothing changes for the admins of today: they keep every right.
        $this->addSql(
            'UPDATE `user` SET admin_role_id = ' . self::id('Super administrateur')
            . ' WHERE role = 1 AND admin_role_id IS NULL'
        );
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('user') && $schema->getTable('user')->hasColumn('admin_role_id')) {
            $this->addSql('ALTER TABLE `user` DROP FOREIGN KEY FK_8D93D649123FA025');
            $this->addSql('DROP INDEX IDX_8D93D649123FA025 ON `user`');
            $this->addSql('ALTER TABLE `user` DROP admin_role_id');
        }
        if ($schema->hasTable('admin_role')) {
            $this->addSql('DROP TABLE admin_role');
        }
    }

    private static function id(string $name): string
    {
        return "UNHEX('" . str_replace('-', '', self::IDS[$name]) . "')";
    }
}
