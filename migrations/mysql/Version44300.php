<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version44300 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Makes each provider payment proof usable by one order only.';
    }

    public function up(Schema $schema): void
    {
        $table = $schema->getTable('order');
        if ($table->hasIndex('UNIQ_ORDER_PAYMENT_PROOF')) {
            return;
        }

        $duplicates = (int) $this->connection->fetchOne(<<<'SQL'
SELECT COUNT(*) FROM (
    SELECT payment_gateway, external_id
    FROM `order`
    WHERE payment_gateway IS NOT NULL
      AND external_id IS NOT NULL
      AND external_id <> ''
    GROUP BY payment_gateway, external_id
    HAVING COUNT(*) > 1
) AS duplicate_payment_proofs
SQL);
        $this->abortIf(
            $duplicates > 0,
            'Duplicate order payment proofs require reconciliation before migration.',
        );

        $this->addSql(
            'CREATE UNIQUE INDEX UNIQ_ORDER_PAYMENT_PROOF '
            . 'ON `order` (payment_gateway, external_id)'
        );
    }

    public function down(Schema $schema): void
    {
        if ($schema->getTable('order')->hasIndex('UNIQ_ORDER_PAYMENT_PROOF')) {
            $this->addSql(
                'DROP INDEX UNIQ_ORDER_PAYMENT_PROOF ON `order`'
            );
        }
    }
}
