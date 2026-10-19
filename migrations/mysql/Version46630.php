<?php
declare(strict_types=1);
namespace Migrations\MySql;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
final class Version46630 extends AbstractMigration
{
    public function getDescription(): string { return 'Preserve complete mission continuation correlation identifiers in Billing.'; }
    public function isTransactional(): bool { return false; }
    public function up(Schema $schema): void
    {
        // UUID mission + separator + resume prefix + the accepted 128-character key.
        // Keep the unique index and all historical correlation values unchanged.
        $this->addSql('ALTER TABLE credit_reservation MODIFY correlation_id VARCHAR(191) NOT NULL');
    }
    public function down(Schema $schema): void { /* Never truncate durable idempotency references on rollback. */ }
}
