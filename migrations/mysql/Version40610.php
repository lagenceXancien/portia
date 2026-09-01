<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version40610 extends AbstractMigration
{
    private const TABLES = [
        'preset_workflow_step_run',
        'preset_workflow_run',
        'preset_workflow_automation',
        'preset_workflow_step',
        'preset_workflow',
        'preset_automation_run',
        'preset_automation',
        'preset_run',
        'generation_preset',
    ];

    public function getDescription(): string
    {
        return 'Remove legacy PromptKit tables that no longer have ORM mappings';
    }

    public function up(Schema $schema): void
    {
        foreach (self::TABLES as $table) {
            if (!$schema->hasTable($table)) {
                continue;
            }

            $this->addSql(sprintf('DROP TABLE %s', $table));
        }
    }

    public function down(Schema $schema): void
    {
        // The removed PromptKit features are intentionally not recreated.
    }
}
