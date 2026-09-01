<?php

declare(strict_types=1);

namespace User\Infrastructure\Privacy;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Schema\Table;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use RuntimeException;

final class PrivacyDatabaseEraser
{
    private const RETAINED_WORKSPACE_TABLES = [
        'workspace',
        'subscription',
        'order',
        'stat',
    ];

    private Connection $connection;

    public function __construct(
        EntityManagerInterface $em,
        private PrivacyErasureAssetStore $assets,
    ) {
        $this->connection = $em->getConnection();
    }

    /** @return array<string,int> */
    public function deletePrivateData(
        string $requestId,
        string $userId
    ): array {
        if ($this->assets->pendingCount($requestId) !== 0) {
            throw new RuntimeException(
                'Database erasure cannot precede storage erasure.'
            );
        }

        $fileIds = $this->assets->completedFileTargetIds($requestId);

        return $this->connection->transactional(
            function (Connection $connection) use (
                $userId,
                $fileIds,
            ): array {
                $counts = [];
                $email = $connection->fetchOne(
                    'SELECT email FROM user WHERE id = ?',
                    [$userId],
                    [ParameterType::BINARY]
                );

                foreach ($this->workspacePurgeOrder() as $table) {
                    $count = $connection->executeStatement(
                        'DELETE FROM ' . $this->quote($table)
                        . ' WHERE workspace_id IN'
                        . ' (SELECT id FROM workspace WHERE owner_id = ?)',
                        [$userId],
                        [ParameterType::BINARY]
                    );
                    $counts['workspace_records_deleted'] =
                        ($counts['workspace_records_deleted'] ?? 0) + $count;
                }

                if (
                    $this->tableHasColumns(
                        'library_item',
                        ['user_id', 'visibility']
                    )
                ) {
                    $counts['private_library_items_deleted'] =
                        $connection->executeStatement(
                            'DELETE FROM library_item WHERE user_id = ?'
                            . ' AND visibility = 0',
                            [$userId],
                            [ParameterType::BINARY]
                        );
                }

                if (
                    $this->tableHasColumns(
                        'data_unit',
                        ['user_id', 'visibility']
                    )
                ) {
                    $counts['private_data_units_deleted'] =
                        $connection->executeStatement(
                            'DELETE FROM data_unit WHERE user_id = ?'
                            . ' AND COALESCE(visibility, 0) = 0',
                            [$userId],
                            [ParameterType::BINARY]
                        );
                }

                foreach (
                    [
                        'editor_document_session',
                        'conversation_generation_run',
                        'federated_identity',
                    ] as $table
                ) {
                    if (!$this->tableHasColumns($table, ['user_id'])) {
                        continue;
                    }
                    $counts['subject_records_deleted'] =
                        ($counts['subject_records_deleted'] ?? 0)
                        + $connection->executeStatement(
                            'DELETE FROM ' . $this->quote($table)
                            . ' WHERE user_id = ?',
                            [$userId],
                            [ParameterType::BINARY]
                        );
                }

                if (
                    is_string($email)
                    && $email !== ''
                    && $this->tableHasColumns(
                        'workspace_invitation',
                        ['email']
                    )
                ) {
                    $counts['invitations_deleted'] =
                        $connection->executeStatement(
                            'DELETE FROM workspace_invitation WHERE email = ?',
                            [$email]
                        );
                }

                if ($this->tableHasColumns('workspace_user', ['user_id'])) {
                    $counts['memberships_deleted'] =
                        $connection->executeStatement(
                            'DELETE FROM workspace_user WHERE user_id = ?',
                            [$userId],
                            [ParameterType::BINARY]
                        );
                }

                $filesDeleted = 0;
                foreach ($fileIds as $fileId) {
                    if (!Uuid::isValid($fileId)) {
                        throw new RuntimeException(
                            'Invalid database file erasure target.'
                        );
                    }
                    $filesDeleted += $connection->executeStatement(
                        'DELETE FROM file WHERE id = ?',
                        [Uuid::fromString($fileId)->getBytes()],
                        [ParameterType::BINARY]
                    );
                }
                $counts['file_records_deleted'] = $filesDeleted;

                return array_filter(
                    $counts,
                    static fn(int $count): bool => $count > 0
                );
            }
        );
    }

    /** @return array<string,int> */
    public function anonymizeSubject(
        string $requestId,
        string $userId
    ): array {
        $receiptToken = str_replace('-', '', $requestId);
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');

        return $this->connection->transactional(
            function (Connection $connection) use (
                $receiptToken,
                $userId,
                $now,
            ): array {
                $sharedRecords = $this->countSharedAuthorship($userId);
                $connection->executeStatement(
                    'UPDATE user SET referred_by = NULL WHERE referred_by = ?',
                    [$userId],
                    [ParameterType::BINARY]
                );

                if ($this->tableHasColumns('affiliate', ['user_id'])) {
                    $fields = [
                        'payout_method' => null,
                        'paypal_email' => null,
                        'bank_requisites' => null,
                        'code' => 'erased-' . substr($receiptToken, 0, 24),
                    ];
                    $connection->update(
                        'affiliate',
                        $fields,
                        ['user_id' => $userId],
                        ['user_id' => ParameterType::BINARY]
                    );
                }

                $workspaceFields = [
                    'name' => 'Erased workspace',
                    'address' => null,
                ];
                $workspace = $connection->createSchemaManager()
                    ->introspectTable('workspace');
                foreach ($workspace->getColumns() as $column) {
                    $name = $column->getName();
                    if (preg_match('/\A[a-z0-9]+_api_key(?:_|$)/', $name) === 1) {
                        $workspaceFields[$name] = null;
                    }
                }
                $connection->update(
                    'workspace',
                    $workspaceFields,
                    ['owner_id' => $userId],
                    ['owner_id' => ParameterType::BINARY]
                );

                $userFields = [
                    'email' => 'erased-' . $receiptToken
                        . '@invalid.avatawork.local',
                    'password_hash' => null,
                    'first_name' => 'Erased',
                    'last_name' => 'User',
                    'phone_number' => null,
                    'api_key_hash' => null,
                    'api_key_mask' => null,
                    'ip' => null,
                    'country_code' => null,
                    'city_name' => null,
                    'recovery_token' => null,
                    'recovery_token_expires_at' => null,
                    'is_email_verified' => false,
                    'email_verification_token' => null,
                    'preferences' => '{}',
                    'workspace_cap' => 0,
                    'referred_by' => null,
                    'status' => 0,
                    'session_version' => 1,
                    'erased_at' => $now,
                    'updated_at' => $now,
                ];
                $this->updateUser($connection, $userFields, $userId);

                return [
                    'subjects_anonymized' => 1,
                    'shared_records_retained' => $sharedRecords,
                ];
            }
        );
    }

    /** @return list<string> */
    private function workspacePurgeOrder(): array
    {
        $schema = $this->connection->createSchemaManager();
        $tables = [];
        foreach ($schema->listTableNames() as $tableName) {
            if (
                in_array($tableName, self::RETAINED_WORKSPACE_TABLES, true)
                || str_starts_with($tableName, 'privacy_')
            ) {
                continue;
            }
            $table = $schema->introspectTable($tableName);
            if ($table->hasColumn('workspace_id')) {
                $tables[$tableName] = $table;
            }
        }

        $ordered = [];
        $visiting = [];
        $visited = [];
        $visit = function (string $name) use (
            &$visit,
            &$ordered,
            &$visiting,
            &$visited,
            $tables,
        ): void {
            if (isset($visited[$name]) || isset($visiting[$name])) {
                return;
            }
            $visiting[$name] = true;
            /** @var Table $table */
            $table = $tables[$name];
            foreach ($table->getForeignKeys() as $foreignKey) {
                $parent = $foreignKey->getForeignTableName();
                if (isset($tables[$parent])) {
                    $visit($parent);
                }
            }
            unset($visiting[$name]);
            $visited[$name] = true;
            array_unshift($ordered, $name);
        };

        foreach (array_keys($tables) as $tableName) {
            $visit($tableName);
        }

        return array_values(array_unique($ordered));
    }

    private function countSharedAuthorship(string $userId): int
    {
        $count = 0;
        $schema = $this->connection->createSchemaManager();
        foreach ($schema->listTableNames() as $tableName) {
            if (str_starts_with($tableName, 'privacy_')) {
                continue;
            }
            $table = $schema->introspectTable($tableName);
            if (!$table->hasColumn('user_id')) {
                continue;
            }

            $where = 'user_id = ?';
            $params = [$userId];
            $types = [ParameterType::BINARY];
            if ($table->hasColumn('workspace_id')) {
                $where .= ' AND workspace_id NOT IN'
                    . ' (SELECT id FROM workspace WHERE owner_id = ?)';
                $params[] = $userId;
                $types[] = ParameterType::BINARY;
            }

            $count += (int) $this->connection->fetchOne(
                'SELECT COUNT(*) FROM ' . $this->quote($tableName)
                . ' WHERE ' . $where,
                $params,
                $types
            );
        }

        return $count;
    }

    /**
     * @param array<string,mixed> $fields
     */
    private function updateUser(
        Connection $connection,
        array $fields,
        string $userId
    ): void {
        $assignments = [];
        $values = [];
        $types = [];
        foreach ($fields as $column => $value) {
            if ($column === 'session_version') {
                $assignments[] = 'session_version = session_version + 1';
                continue;
            }
            $assignments[] = $this->quote($column) . ' = ?';
            $values[] = $value;
            $types[] = match (true) {
                is_bool($value) => ParameterType::BOOLEAN,
                is_int($value) => ParameterType::INTEGER,
                default => ParameterType::STRING,
            };
        }
        $values[] = $userId;
        $types[] = ParameterType::BINARY;

        $updated = $connection->executeStatement(
            'UPDATE user SET ' . implode(', ', $assignments) . ' WHERE id = ?',
            $values,
            $types
        );
        if ($updated !== 1) {
            throw new RuntimeException('Erasure subject could not be anonymized.');
        }
    }

    /** @param list<string> $columns */
    private function tableHasColumns(string $table, array $columns): bool
    {
        $schema = $this->connection->createSchemaManager();
        if (!$schema->tablesExist([$table])) {
            return false;
        }
        $definition = $schema->introspectTable($table);
        foreach ($columns as $column) {
            if (!$definition->hasColumn($column)) {
                return false;
            }
        }
        return true;
    }

    private function quote(string $identifier): string
    {
        return $this->connection->getDatabasePlatform()
            ->quoteIdentifier($identifier);
    }
}
