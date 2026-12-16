<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 5 of « Projets » (18/11): a team's members see and change every project of the team. The share window added
 * them as viewers by default; they become editors. Managers stay managers, the whole workspace keeps its level.
 */
final class Version46860 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Lets the members of a team change its projects.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('resource_access_grant') || !$schema->hasTable('work_folder')) {
            return;
        }

        $this->addSql(
            "UPDATE resource_access_grant SET role = 'editor'"
            . " WHERE resource_type = 'work_folder' AND principal_type = 'user' AND role IN ('viewer', 'commenter')"
            . " AND resource_id IN (SELECT id FROM work_folder WHERE type = 'team')"
        );
    }

    public function down(Schema $schema): void
    {
        // Intentionally left blank: the members raised cannot be told from those added as editors.
    }
}
