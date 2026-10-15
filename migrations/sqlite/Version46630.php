<?php
declare(strict_types=1);
namespace Migrations\Sqlite;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
final class Version46630 extends AbstractMigration
{
    public function getDescription(): string { return 'Keep mission continuation correlations intact; SQLite does not enforce VARCHAR lengths.'; }
    public function up(Schema $schema): void { /* Existing SQLite TEXT affinity already preserves the complete key. */ }
    public function down(Schema $schema): void { /* Retain historical correlation values. */ }
}
