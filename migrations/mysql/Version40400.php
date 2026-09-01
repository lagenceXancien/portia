<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version40400 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Remove PromptKit automation and workflow tables';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('preset')) {
            $this->addSql(<<<'SQL'
                UPDATE preset
                SET settings = JSON_REMOVE(settings, '$.email_subject_template')
                WHERE settings IS NOT NULL
                    AND JSON_CONTAINS_PATH(settings, 'one', '$.email_subject_template')
            SQL);
        }

        foreach (
            [
                'preset_workflow_step_run',
                'preset_workflow_run',
                'preset_workflow_automation',
                'preset_workflow_step',
                'preset_workflow',
                'preset_automation_run',
                'preset_automation',
            ] as $table
        ) {
            if (!$schema->hasTable($table)) {
                continue;
            }

            $this->addSql(sprintf('DROP TABLE %s', $table));
        }
    }

    public function down(Schema $schema): void
    {
        // The removed feature is intentionally not recreated.
    }
}
