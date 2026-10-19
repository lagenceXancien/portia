<?php
declare(strict_types=1);
namespace Migrations\Sqlite;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
final class Version46400 extends AbstractMigration
{
    public function getDescription(): string { return 'Persist bounded watch stage attempts for shared hosting cron.'; }
    public function up(Schema $schema): void { $this->addSql('ALTER TABLE watch_run ADD queued_stage_attempts CLOB DEFAULT NULL'); }
    public function down(Schema $schema): void { $this->addSql('ALTER TABLE watch_run DROP COLUMN queued_stage_attempts'); }
}
