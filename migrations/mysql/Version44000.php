<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\Migrations\AbstractMigration;

final class Version44000 extends AbstractMigration
{
    private const PROVIDERS = ['openai', 'anthropic'];

    public function getDescription(): string
    {
        return 'Adds versioned envelope encryption fields for workspace BYOK secrets.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('workspace')) {
            return;
        }

        $table = $schema->getTable('workspace');
        foreach (self::PROVIDERS as $provider) {
            $this->addColumnIfMissing(
                $table,
                $provider . '_api_key_ciphertext',
                'LONGTEXT DEFAULT NULL',
            );
            $this->addColumnIfMissing(
                $table,
                $provider . '_api_key_nonce',
                'VARCHAR(255) DEFAULT NULL',
            );
            $this->addColumnIfMissing(
                $table,
                $provider . '_api_key_wrapped_dek',
                'LONGTEXT DEFAULT NULL',
            );
            $this->addColumnIfMissing(
                $table,
                $provider . '_api_key_wrapped_dek_nonce',
                'VARCHAR(255) DEFAULT NULL',
            );
            $this->addColumnIfMissing(
                $table,
                $provider . '_api_key_version',
                'INT DEFAULT NULL',
            );
            $this->addColumnIfMissing(
                $table,
                $provider . '_api_key_fingerprint',
                'VARCHAR(64) DEFAULT NULL',
            );
        }

        foreach (
            [
                'UNIQ_8D94001915C81382',
                'UNIQ_8D940019F9E3111B',
            ] as $legacyUniqueIndex
        ) {
            if ($table->hasIndex($legacyUniqueIndex)) {
                $this->addSql(
                    'DROP INDEX ' . $legacyUniqueIndex . ' ON workspace'
                );
            }
        }
    }

    public function down(Schema $schema): void
    {
        if (!$schema->hasTable('workspace')) {
            return;
        }

        $table = $schema->getTable('workspace');
        foreach (self::PROVIDERS as $provider) {
            foreach (
                [
                    'ciphertext',
                    'nonce',
                    'wrapped_dek',
                    'wrapped_dek_nonce',
                    'version',
                    'fingerprint',
                ] as $suffix
            ) {
                $column = $provider . '_api_key_' . $suffix;
                if ($table->hasColumn($column)) {
                    $this->addSql('ALTER TABLE workspace DROP ' . $column);
                }
            }
        }
    }

    private function addColumnIfMissing(
        Table $table,
        string $column,
        string $definition,
    ): void {
        if (!$table->hasColumn($column)) {
            $this->addSql(
                'ALTER TABLE workspace ADD ' . $column . ' ' . $definition
            );
        }
    }
}
