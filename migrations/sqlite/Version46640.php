<?php
declare(strict_types=1);
namespace Migrations\Sqlite;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
final class Version46640 extends AbstractMigration
{
    public function getDescription(): string { return 'Agent mode on the existing assistant, pointing at a published execution version.'; }
    public function isTransactional(): bool { return false; }
    public function up(Schema $schema): void
    {
        if ($schema->hasTable('assistant') && !$schema->getTable('assistant')->hasColumn('agent')) {
            $this->addSql('ALTER TABLE assistant ADD COLUMN agent CLOB DEFAULT NULL');
        }
    }
    public function down(Schema $schema): void
    {
        // Never drop a configuration reference an already started mission audits against.
    }
}
