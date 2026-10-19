<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version45500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Makes SharePoint selected grants read-only for the V1 import path.';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('microsoft_selected_grant')) {
            $this->addSql("UPDATE microsoft_selected_grant SET required_role = 'read', observed_role = NULL, state = 'pending', last_checked_at = NULL WHERE mode = 'delegated' AND required_role = 'write'");
        }
    }

    public function down(Schema $schema): void
    {
        // Do not reintroduce a write entitlement when rolling back code.
    }
}
