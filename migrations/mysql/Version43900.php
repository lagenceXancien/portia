<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version43900 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adds hashed, expiring, action-bound client review capabilities.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('client_presentation_recipient')) {
            return;
        }

        $table = $schema->getTable('client_presentation_recipient');
        if (!$table->hasColumn('review_approved_token_digest')) {
            $this->addSql(
                'ALTER TABLE client_presentation_recipient '
                . 'ADD review_approved_token_digest VARCHAR(64) DEFAULT NULL'
            );
        }
        if (!$table->hasColumn('review_changes_token_digest')) {
            $this->addSql(
                'ALTER TABLE client_presentation_recipient '
                . 'ADD review_changes_token_digest VARCHAR(64) DEFAULT NULL'
            );
        }
        if (!$table->hasColumn('review_token_issued_at')) {
            $this->addSql(
                'ALTER TABLE client_presentation_recipient '
                . 'ADD review_token_issued_at DATETIME DEFAULT NULL '
                . "COMMENT '(DC2Type:datetime_immutable)'"
            );
        }
        if (!$table->hasColumn('review_token_expires_at')) {
            $this->addSql(
                'ALTER TABLE client_presentation_recipient '
                . 'ADD review_token_expires_at DATETIME DEFAULT NULL '
                . "COMMENT '(DC2Type:datetime_immutable)'"
            );
        }
        if (!$table->hasColumn('review_token_consumed_at')) {
            $this->addSql(
                'ALTER TABLE client_presentation_recipient '
                . 'ADD review_token_consumed_at DATETIME DEFAULT NULL '
                . "COMMENT '(DC2Type:datetime_immutable)'"
            );
        }
        if (!$table->hasColumn('review_version')) {
            $this->addSql(
                'ALTER TABLE client_presentation_recipient '
                . 'ADD review_version INT NOT NULL DEFAULT 1'
            );
        }

        if (!$table->hasIndex('UNIQ_CLIENT_PRESENTATION_REVIEW_APPROVED')) {
            $this->addSql(
                'CREATE UNIQUE INDEX UNIQ_CLIENT_PRESENTATION_REVIEW_APPROVED '
                . 'ON client_presentation_recipient (review_approved_token_digest)'
            );
        }
        if (!$table->hasIndex('UNIQ_CLIENT_PRESENTATION_REVIEW_CHANGES')) {
            $this->addSql(
                'CREATE UNIQUE INDEX UNIQ_CLIENT_PRESENTATION_REVIEW_CHANGES '
                . 'ON client_presentation_recipient (review_changes_token_digest)'
            );
        }

        $this->hashLegacyRecipientTokens();
        $this->scrubLegacyReviewAudit();
    }

    public function down(Schema $schema): void
    {
        if (!$schema->hasTable('client_presentation_recipient')) {
            return;
        }

        $table = $schema->getTable('client_presentation_recipient');
        if ($table->hasIndex('UNIQ_CLIENT_PRESENTATION_REVIEW_APPROVED')) {
            $this->addSql(
                'DROP INDEX UNIQ_CLIENT_PRESENTATION_REVIEW_APPROVED '
                . 'ON client_presentation_recipient'
            );
        }
        if ($table->hasIndex('UNIQ_CLIENT_PRESENTATION_REVIEW_CHANGES')) {
            $this->addSql(
                'DROP INDEX UNIQ_CLIENT_PRESENTATION_REVIEW_CHANGES '
                . 'ON client_presentation_recipient'
            );
        }

        $columns = [
            'review_approved_token_digest',
            'review_changes_token_digest',
            'review_token_issued_at',
            'review_token_expires_at',
            'review_token_consumed_at',
            'review_version',
        ];
        foreach ($columns as $column) {
            if ($table->hasColumn($column)) {
                $this->addSql('ALTER TABLE client_presentation_recipient DROP ' . $column);
            }
        }
    }

    private function hashLegacyRecipientTokens(): void
    {
        $tokens = $this->connection->fetchFirstColumn(
            'SELECT token FROM client_presentation_recipient'
        );

        foreach ($tokens as $token) {
            if (!is_string($token) || $token === '') {
                continue;
            }

            $this->addSql(
                'UPDATE client_presentation_recipient SET token = ? WHERE token = ?',
                [hash('sha256', $token), $token]
            );
        }
    }

    private function scrubLegacyReviewAudit(): void
    {
        if (!$this->connection->createSchemaManager()->tablesExist(['client_presentation'])) {
            return;
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT HEX(id) AS id_hex, metadata FROM client_presentation WHERE metadata IS NOT NULL'
        );

        foreach ($rows as $row) {
            $metadata = is_string($row['metadata'] ?? null)
                ? json_decode($row['metadata'], true)
                : $row['metadata'];
            if (!is_array($metadata) || !is_array($metadata['review'] ?? null)) {
                continue;
            }

            $metadata['review'] = $this->sanitizedReview($metadata['review']);
            $encoded = json_encode($metadata, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $this->addSql(
                'UPDATE client_presentation SET metadata = ? WHERE HEX(id) = ?',
                [$encoded, (string) $row['id_hex']]
            );
        }
    }

    private function sanitizedReview(array $review): array
    {
        $history = is_array($review['history'] ?? null) ? $review['history'] : [];
        $entry = $this->sanitizedEntry($review);
        $entry['history'] = array_values(array_map(
            fn (mixed $item): array => $this->sanitizedEntry(is_array($item) ? $item : []),
            $history
        ));

        return $entry;
    }

    private function sanitizedEntry(array $entry): array
    {
        $actorType = trim((string) ($entry['actor_type'] ?? ''));
        if ($actorType === '') {
            $actorType = trim((string) ($entry['recipient_token'] ?? '')) !== ''
                ? 'legacy_recipient'
                : 'legacy_user';
        }
        if (!in_array($actorType, ['user', 'recipient', 'legacy_user', 'legacy_recipient'], true)) {
            $actorType = 'legacy_unknown';
        }

        $actorRef = trim((string) ($entry['actor_ref'] ?? ''));

        return [
            'status' => trim((string) ($entry['status'] ?? '')),
            'actor_type' => $actorType,
            'actor_ref' => preg_match('/^[a-f0-9]{24}$/', $actorRef) ? $actorRef : 'legacy-redacted',
            'has_message' => (bool) ($entry['has_message'] ?? trim((string) ($entry['message'] ?? '')) !== ''),
            'changed_at' => trim((string) ($entry['changed_at'] ?? '')),
        ];
    }
}
