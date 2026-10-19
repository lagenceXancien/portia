<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Shared\Infrastructure\Notifications\Notifications;

final class Version46697 extends AbstractMigration
{
    public function getDescription(): string { return 'Add the in-app notifications: mentions, client comments, Routines, watches.'; }
    public function up(Schema $schema): void { Notifications::addTo($schema); }
    public function down(Schema $schema): void { $schema->dropTable('notification'); }
}
