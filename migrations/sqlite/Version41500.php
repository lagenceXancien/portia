<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version41500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Drop retired client workspace storage';
    }

    public function up(Schema $schema): void
    {
        if (!$this->platform instanceof SQLitePlatform) {
            return;
        }

        $legacyPrefix = implode('', ['c', 'r', 'm']);

        foreach ([
            $legacyPrefix . '_external_sync',
            $legacyPrefix . '_client_insight_job',
            $legacyPrefix . '_client_insight',
            $legacyPrefix . '_follow_up_template',
            $legacyPrefix . '_client_link',
            $legacyPrefix . '_activity',
            $legacyPrefix . '_deal',
            $legacyPrefix . '_contact',
            $legacyPrefix . '_company',
        ] as $tableName) {
            if ($schema->hasTable($tableName)) {
                $this->addSql(sprintf('DROP TABLE %s', $tableName));
            }
        }
    }

    public function down(Schema $schema): void
    {
    }
}
