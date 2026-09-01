<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use RuntimeException;

final class Version44400 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Serializes privacy legal holds with one durable row per subject.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('privacy_legal_hold')) {
            return;
        }

        $table = $schema->getTable('privacy_legal_hold');
        if ($table->hasIndex('UNIQ_PRIVACY_LEGAL_HOLD_SUBJECT')) {
            return;
        }

        $duplicates = (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM ('
            . ' SELECT subject_digest FROM privacy_legal_hold'
            . ' GROUP BY subject_digest HAVING COUNT(*) > 1'
            . ') duplicate_holds'
        );
        if ($duplicates > 0) {
            throw new RuntimeException(
                'Duplicate privacy legal holds require manual reconciliation.'
            );
        }

        $this->addSql(
            'CREATE UNIQUE INDEX UNIQ_PRIVACY_LEGAL_HOLD_SUBJECT '
            . 'ON privacy_legal_hold (subject_digest)'
        );
    }

    public function down(Schema $schema): void
    {
        if (
            $schema->hasTable('privacy_legal_hold')
            && $schema->getTable('privacy_legal_hold')
                ->hasIndex('UNIQ_PRIVACY_LEGAL_HOLD_SUBJECT')
        ) {
            $this->addSql(
                'DROP INDEX UNIQ_PRIVACY_LEGAL_HOLD_SUBJECT '
                . 'ON privacy_legal_hold'
            );
        }
    }
}
