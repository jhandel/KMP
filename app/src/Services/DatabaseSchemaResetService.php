<?php
declare(strict_types=1);

namespace App\Services;

use App\Services\Cache\ReadModelCacheRestore;
use Cake\Database\Connection;
use Cake\Database\Driver;
use Cake\Database\Driver\Postgres;
use Cake\Datasource\ConnectionManager;
use InvalidArgumentException;
use PDO;
use RuntimeException;

/**
 * Recreates the database schema from a backup schema manifest.
 */
class DatabaseSchemaResetService
{
    /**
     * @param array<string, mixed> $manifest
     * @param callable(array<string, mixed>):void|null $progressReporter
     */
    public function reset(
        array $manifest,
        ?callable $progressReporter = null,
        ?Connection $connection = null,
    ): void {
        if (($manifest['version'] ?? null) !== 1 || !isset($manifest['tables']) || !is_array($manifest['tables'])) {
            throw new InvalidArgumentException('Backup schema manifest is missing or unsupported.');
        }

        $connection ??= ConnectionManager::get('default');
        $driver = $connection->getDriver();
        if (!$driver instanceof Postgres) {
            throw new RuntimeException('Backup schema reset requires PostgreSQL.');
        }

        $tables = $manifest['tables'];
        $plan = $this->buildResetPlan($driver, $tables);
        $this->report($progressReporter, 'resetting_schema', 'Dropping current database tables.');
        $cacheTriggers = ReadModelCacheRestore::capture($connection);
        $this->dropExistingTables($connection, $driver);

        $created = 0;
        $tableCount = count($plan['tables']);
        foreach ($plan['tables'] as $tablePlan) {
            $this->report($progressReporter, 'creating_schema', sprintf(
                'Creating table %s (%d/%d).',
                $tablePlan['name'],
                $created + 1,
                $tableCount,
            ), [
                'current_table' => $tablePlan['name'],
                'table_count' => $tableCount,
                'tables_processed' => $created,
            ]);
            $connection->execute($tablePlan['sql']);
            $created++;
        }

        foreach (array_merge($plan['comments'], $plan['checks'], $plan['indexes']) as $sql) {
            $connection->execute($sql);
        }
        foreach ($plan['foreignKeys'] as $sql) {
            $connection->execute($sql);
        }
        ReadModelCacheRestore::restore($connection, $cacheTriggers);
    }

    /**
     * @param array<string, mixed> $tables
     * @return array<string, array<int, mixed>>
     */
    private function buildResetPlan(Driver $driver, array $tables): array
    {
        if (!$driver instanceof Postgres) {
            throw new RuntimeException('Backup schema reset requires PostgreSQL.');
        }
        $names = $this->relationNames($tables);
        $tableSql = [];
        foreach ($tables as $tableName => $tableSpec) {
            if (!is_string($tableName) || !is_array($tableSpec)) {
                continue;
            }
            $tableSql[] = [
                'name' => $tableName,
                'sql' => $this->createTableSql($driver, $tableName, $tableSpec, $names),
            ];
        }

        return [
            'tables' => $tableSql,
            'comments' => $this->commentSql($driver, $tables),
            'checks' => $this->checkSql($driver, $tables),
            'indexes' => $this->indexSql($driver, $tables, $names),
            'foreignKeys' => $this->foreignKeySql($driver, $tables),
        ];
    }

    /**
     * Drop all existing base tables from the current schema/database.
     *
     * @param mixed $connection Database connection
     */
    private function dropExistingTables($connection, Postgres $driver): void
    {
        $rows = $connection->execute(
            'SELECT tablename FROM pg_tables WHERE schemaname = ANY(current_schemas(false))',
        )->fetchAll(PDO::FETCH_COLUMN) ?: [];
        foreach ($rows as $table) {
            $connection->execute('DROP TABLE IF EXISTS ' . $driver->quoteIdentifier((string)$table) . ' CASCADE');
        }
    }

    /**
     * Decide the name each primary key, unique constraint and index is recreated with.
     *
     * PostgreSQL index names share one namespace with tables and sequences, while legacy manifests may repeat a name
     * on several tables. A recorded name is kept when it is unique among those relations and fits PostgreSQL's
     * identifier limit; otherwise it is prefixed with its table name. Primary keys that cannot keep their name fall
     * back to PostgreSQL's default `<table>_pkey`.
     *
     * @param array<string, mixed> $tables
     * @return array<string, array<string, string|null>> Recreated name by table, then by manifest name.
     */
    private function relationNames(array $tables): array
    {
        $reserved = [];
        $requests = [];
        foreach ($tables as $tableName => $tableSpec) {
            if (!is_string($tableName) || !is_array($tableSpec)) {
                continue;
            }
            $reserved[$tableName] = true;
            foreach ((array)($tableSpec['columns'] ?? []) as $columnName => $definition) {
                if (is_string($columnName) && is_array($definition) && $this->isAutoIncrement($definition)) {
                    $reserved[$tableName . '_' . $columnName . '_seq'] = true;
                }
            }
            foreach ((array)($tableSpec['constraints'] ?? []) as $name => $constraint) {
                if (!is_string($name) || !is_array($constraint)) {
                    continue;
                }
                $type = $constraint['type'] ?? null;
                if ($type === 'primary') {
                    $recorded = $constraint['constraint'] ?? null;
                    $requests[] = [$tableName, $name, is_string($recorded) ? $recorded : null, true];
                } elseif ($type === 'unique') {
                    $requests[] = [$tableName, $name, $name, false];
                }
            }
            foreach ((array)($tableSpec['indexes'] ?? []) as $name => $index) {
                if (is_string($name) && is_array($index)) {
                    $requests[] = [$tableName, $name, $name, false];
                }
            }
        }

        $counts = [];
        foreach ($requests as [, , $recorded]) {
            if ($recorded !== null) {
                $counts[$recorded] = ($counts[$recorded] ?? 0) + 1;
            }
        }

        $names = [];
        foreach ($requests as [$tableName, $name, $recorded, $primary]) {
            $keep = $recorded !== null
                && $recorded !== ''
                && $counts[$recorded] === 1
                && !isset($reserved[$recorded])
                && strlen($recorded) <= 63;
            if ($keep) {
                $names[$tableName][$name] = $recorded;
            } else {
                $names[$tableName][$name] = $primary ? null : $this->indexIdentifier($tableName, $name);
            }
        }

        return $names;
    }

    /**
     * @param array<string, mixed> $definition
     */
    private function isAutoIncrement(array $definition): bool
    {
        return (bool)($definition['autoIncrement'] ?? $definition['auto_increment'] ?? false);
    }

    /**
     * @param array<string, mixed> $tableSpec
     * @param array<string, array<string, string|null>> $names
     */
    private function createTableSql(Postgres $driver, string $tableName, array $tableSpec, array $names = []): string
    {
        $columns = $tableSpec['columns'] ?? [];
        if (!is_array($columns) || $columns === []) {
            throw new InvalidArgumentException("Backup schema table {$tableName} has no columns.");
        }

        $definitions = [];
        foreach ($columns as $columnName => $definition) {
            if (!is_string($columnName) || !is_array($definition)) {
                continue;
            }
            $definitions[] = $this->columnSql(
                $driver,
                $columnName,
                $definition,
            );
        }

        foreach (($tableSpec['constraints'] ?? []) as $constraintName => $constraint) {
            if (!is_array($constraint) || ($constraint['type'] ?? null) !== 'primary') {
                continue;
            }
            $constraintColumns = $this->columnsSql($driver, (array)($constraint['columns'] ?? []));
            if ($constraintColumns === '') {
                continue;
            }
            $primaryName = $names[$tableName][(string)$constraintName] ?? null;
            $definitions[] = ($primaryName !== null ? 'CONSTRAINT ' . $driver->quoteIdentifier($primaryName) . ' ' : '')
                . 'PRIMARY KEY (' . $constraintColumns . ')';
        }

        return sprintf(
            'CREATE TABLE %s (%s)',
            $driver->quoteIdentifier($tableName),
            implode(', ', $definitions),
        );
    }

    /**
     * @param array<string, mixed> $definition
     */
    private function columnSql(
        Postgres $driver,
        string $columnName,
        array $definition,
    ): string {
        $type = (string)($definition['type'] ?? 'string');
        $autoIncrement = $this->isAutoIncrement($definition);
        $sql = $driver->quoteIdentifier($columnName)
            . ' '
            . $this->columnTypeSql($driver, $type, $definition, $autoIncrement);

        if (!($definition['null'] ?? true)) {
            $sql .= ' NOT NULL';
        }

        if (!$autoIncrement && array_key_exists('default', $definition) && $definition['default'] !== null) {
            $sql .= ' DEFAULT ' . $this->defaultSql($driver, $definition['default'], $type);
        }

        return $sql;
    }

    /**
     * @param array<string, mixed> $definition
     */
    private function columnTypeSql(
        Postgres $driver,
        string $type,
        array $definition,
        bool $autoIncrement,
    ): string {
        if ($autoIncrement) {
            if (in_array(strtoupper((string)($definition['generated'] ?? '')), ['BY DEFAULT', 'ALWAYS'], true)) {
                // Restore inserts explicit ids, which GENERATED ALWAYS would reject, so both are recreated BY DEFAULT.
                return ($type === 'biginteger' ? 'BIGINT' : 'INTEGER') . ' GENERATED BY DEFAULT AS IDENTITY';
            }

            return $type === 'biginteger' ? 'BIGSERIAL' : 'SERIAL';
        }

        $limit = isset($definition['length'])
            ? (int)$definition['length']
            : (isset($definition['limit']) ? (int)$definition['limit'] : null);

        return match ($type) {
            'biginteger' => 'BIGINT',
            'smallinteger' => 'SMALLINT',
            'tinyinteger' => 'SMALLINT',
            'integer' => 'INTEGER',
            'boolean' => 'BOOLEAN',
            'string' => 'VARCHAR(' . max(1, $limit ?? 255) . ')',
            'citext' => 'CITEXT',
            'uuid' => 'UUID',
            'text' => 'TEXT',
            'date' => 'DATE',
            'time' => 'TIME',
            'datetime', 'timestamp' => 'TIMESTAMP',
            'timestamptimezone' => 'TIMESTAMP WITH TIME ZONE',
            'datetimefractional', 'timestampfractional' => 'TIMESTAMP(6)',
            'timefractional' => 'TIME(6)',
            'float' => 'DOUBLE PRECISION',
            'decimal' => $this->decimalTypeSql($definition),
            'json' => 'JSONB',
            default => throw new RuntimeException("Unsupported backup schema column type: {$type}"),
        };
    }

    /**
     * Build a decimal type from a manifest column.
     *
     * Manifests use CakePHP's schema keys: `length` is the total digit count and `precision` is the digits after the
     * decimal point. Definitions with an explicit `scale` use migration keys instead (`precision` total, `scale`).
     *
     * @param array<string, mixed> $definition
     */
    private function decimalTypeSql(array $definition): string
    {
        if (isset($definition['scale'])) {
            $precision = (int)($definition['precision'] ?? $definition['length'] ?? $definition['limit'] ?? 10);
            $scale = (int)$definition['scale'];
        } else {
            $precision = (int)($definition['length'] ?? $definition['limit'] ?? 10);
            $scale = (int)($definition['precision'] ?? 0);
        }

        return sprintf('DECIMAL(%d,%d)', max(1, $precision), max(0, $scale));
    }

    /**
     * Format a column default expression for the target database.
     */
    private function defaultSql(Postgres $driver, mixed $default, string $type): string
    {
        if (is_bool($default)) {
            return $default ? 'TRUE' : 'FALSE';
        }
        if ($type === 'boolean') {
            return in_array($default, [1, '1', 'true', 'TRUE'], true) ? 'TRUE' : 'FALSE';
        }
        if (is_int($default) || is_float($default)) {
            return (string)$default;
        }
        if ($type === 'uuid' && $default === 'gen_random_uuid()') {
            return 'gen_random_uuid()';
        }
        if ($type === 'timestamptimezone' && $default === 'clock_timestamp()') {
            return 'clock_timestamp()';
        }
        if (is_string($default) && strtoupper($default) === 'CURRENT_TIMESTAMP') {
            return 'CURRENT_TIMESTAMP';
        }
        if (is_string($default)) {
            $default = $this->normalizeLegacyStringLiteralDefault($default);
        }
        if ($type === 'json') {
            $jsonDefault = (string)$default;
            json_decode($jsonDefault);
            if (json_last_error() !== JSON_ERROR_NONE) {
                throw new InvalidArgumentException(sprintf(
                    'Unsupported JSON default for PostgreSQL restore: %s',
                    json_last_error_msg(),
                ));
            }

            return "'" . str_replace("'", "''", $jsonDefault) . "'::jsonb";
        }

        return "'" . str_replace("'", "''", (string)$default) . "'";
    }

    /**
     * Strip legacy character-set introducers from existing backup manifests.
     */
    private function normalizeLegacyStringLiteralDefault(string $default): string
    {
        $value = trim($default);
        if (!preg_match('/^_[A-Za-z0-9]+/', $value, $matches)) {
            return $default;
        }

        $literal = substr($value, strlen($matches[0]));
        if (str_starts_with($literal, "\\'") && str_ends_with($literal, "\\'")) {
            return str_replace("\\'", "'", substr($literal, 2, -2));
        }
        if (str_starts_with($literal, "'") && str_ends_with($literal, "'")) {
            return str_replace("\\'", "'", substr($literal, 1, -1));
        }

        return $default;
    }

    /**
     * @param array<string, mixed> $tables
     * @param array<string, array<string, string|null>>|null $names Recreated names; computed from $tables when null.
     * @return array<int, string>
     */
    private function indexSql(Postgres $driver, array $tables, ?array $names = null): array
    {
        $names ??= $this->relationNames($tables);
        $sql = [];
        foreach ($tables as $tableName => $tableSpec) {
            if (!is_string($tableName) || !is_array($tableSpec)) {
                continue;
            }
            foreach (($tableSpec['constraints'] ?? []) as $constraintName => $constraint) {
                if (
                    !is_string($constraintName)
                    || !is_array($constraint)
                    || ($constraint['type'] ?? null) !== 'unique'
                ) {
                    continue;
                }
                $columnsSql = $this->columnsSql($driver, (array)($constraint['columns'] ?? []));
                if ($columnsSql === '') {
                    continue;
                }
                $sql[] = sprintf(
                    'CREATE UNIQUE INDEX %s ON %s (%s)%s',
                    $driver->quoteIdentifier(
                        $names[$tableName][$constraintName] ?? $this->indexIdentifier($tableName, $constraintName),
                    ),
                    $driver->quoteIdentifier($tableName),
                    $columnsSql,
                    $this->indexPredicateSql($driver, $constraint),
                );
            }
            foreach (($tableSpec['indexes'] ?? []) as $indexName => $index) {
                if (!is_string($indexName) || !is_array($index)) {
                    continue;
                }
                $columnsSql = $this->columnsSql($driver, (array)($index['columns'] ?? []));
                if ($columnsSql === '') {
                    continue;
                }
                $unique = ($index['type'] ?? '') === 'unique' ? 'UNIQUE ' : '';
                $sql[] = sprintf(
                    'CREATE %sINDEX %s ON %s (%s)%s',
                    $unique,
                    $driver->quoteIdentifier(
                        $names[$tableName][$indexName] ?? $this->indexIdentifier($tableName, $indexName),
                    ),
                    $driver->quoteIdentifier($tableName),
                    $columnsSql,
                    $this->indexPredicateSql($driver, $index),
                );
            }
        }

        return $sql;
    }

    /**
     * @param array<string, mixed> $tables
     * @return array<int, string>
     */
    private function commentSql(Postgres $driver, array $tables): array
    {
        $sql = [];
        foreach ($tables as $tableName => $tableSpec) {
            if (!is_string($tableName) || !is_array($tableSpec)) {
                continue;
            }
            foreach ((array)($tableSpec['columns'] ?? []) as $columnName => $definition) {
                $comment = is_array($definition) ? ($definition['comment'] ?? null) : null;
                if (!is_string($columnName) || !is_string($comment) || $comment === '') {
                    continue;
                }
                $sql[] = sprintf(
                    'COMMENT ON COLUMN %s.%s IS %s',
                    $driver->quoteIdentifier($tableName),
                    $driver->quoteIdentifier($columnName),
                    "'" . str_replace("'", "''", $comment) . "'",
                );
            }
        }

        return $sql;
    }

    /**
     * Recreate CHECK constraints before rows load, so restored data must still satisfy them.
     *
     * @param array<string, mixed> $tables
     * @return array<int, string>
     */
    private function checkSql(Postgres $driver, array $tables): array
    {
        $sql = [];
        foreach ($tables as $tableName => $tableSpec) {
            if (!is_string($tableName) || !is_array($tableSpec)) {
                continue;
            }
            foreach ((array)($tableSpec['constraints'] ?? []) as $constraintName => $constraint) {
                if (
                    !is_string($constraintName)
                    || !is_array($constraint)
                    || ($constraint['type'] ?? null) !== 'check'
                ) {
                    continue;
                }
                $expression = trim((string)($constraint['expression'] ?? ''));
                if ($expression === '') {
                    continue;
                }
                $sql[] = sprintf(
                    'ALTER TABLE %s ADD CONSTRAINT %s CHECK (%s)',
                    $driver->quoteIdentifier($tableName),
                    $driver->quoteIdentifier($constraintName),
                    $expression,
                );
            }
        }

        return $sql;
    }

    /**
     * @param array<string, mixed> $index
     */
    private function indexPredicateSql(Postgres $driver, array $index): string
    {
        $predicate = trim((string)($index['where'] ?? ''));
        if ($predicate === '') {
            return '';
        }

        return ' WHERE ' . $predicate;
    }

    /**
     * Return a table-prefixed index identifier for names that cannot be kept as recorded.
     */
    private function indexIdentifier(string $tableName, string $indexName): string
    {
        $identifier = $tableName . '_' . $indexName;
        if (strlen($identifier) <= 63) {
            return $identifier;
        }

        return substr($identifier, 0, 54) . '_' . substr(sha1($identifier), 0, 8);
    }

    /**
     * @param array<string, mixed> $tables
     * @return array<int, string>
     */
    private function foreignKeySql(Postgres $driver, array $tables): array
    {
        $sql = [];
        foreach ($tables as $tableName => $tableSpec) {
            if (!is_string($tableName) || !is_array($tableSpec)) {
                continue;
            }
            foreach (($tableSpec['constraints'] ?? []) as $constraintName => $constraint) {
                if (
                    !is_string($constraintName)
                    || !is_array($constraint)
                    || ($constraint['type'] ?? null) !== 'foreign'
                ) {
                    continue;
                }
                $columnsSql = $this->columnsSql($driver, (array)($constraint['columns'] ?? []));
                $references = (array)($constraint['references'] ?? []);
                $referencedTable = $references[0] ?? null;
                $referencedColumns = $references[1] ?? [];
                $referencedColumnsSql = $this->columnsSql($driver, (array)$referencedColumns);
                if (!is_string($referencedTable) || $columnsSql === '' || $referencedColumnsSql === '') {
                    continue;
                }

                $foreignKeySql = sprintf(
                    'ALTER TABLE %s ADD CONSTRAINT %s FOREIGN KEY (%s) REFERENCES %s (%s)',
                    $driver->quoteIdentifier($tableName),
                    $driver->quoteIdentifier($constraintName),
                    $columnsSql,
                    $driver->quoteIdentifier($referencedTable),
                    $referencedColumnsSql,
                );
                if (!empty($constraint['delete'])) {
                    $foreignKeySql .= ' ON DELETE ' . $this->referentialActionSql($constraint['delete']);
                }
                if (!empty($constraint['update'])) {
                    $foreignKeySql .= ' ON UPDATE ' . $this->referentialActionSql($constraint['update']);
                }
                $sql[] = $foreignKeySql;
            }
        }

        return $sql;
    }

    /**
     * Validate and normalize a foreign key referential action.
     */
    private function referentialActionSql(mixed $action): string
    {
        $normalized = strtoupper(trim(preg_replace('/\s+/', ' ', (string)$action) ?? ''));
        $normalized = match ($normalized) {
            'NOACTION' => 'NO ACTION',
            'SETNULL' => 'SET NULL',
            'SETDEFAULT' => 'SET DEFAULT',
            default => $normalized,
        };
        $allowed = ['CASCADE', 'SET NULL', 'SET DEFAULT', 'RESTRICT', 'NO ACTION'];
        if (!in_array($normalized, $allowed, true)) {
            throw new InvalidArgumentException("Unsupported foreign key referential action: {$normalized}");
        }

        return $normalized;
    }

    /**
     * @param array<int, string> $columns
     */
    private function columnsSql(Postgres $driver, array $columns): string
    {
        return implode(', ', array_map(
            fn(string $column): string => $driver->quoteIdentifier($column),
            array_values(array_filter($columns, 'is_string')),
        ));
    }

    /**
     * @param callable(array<string, mixed>):void|null $progressReporter
     * @param array<string, mixed> $context
     */
    private function report(?callable $progressReporter, string $phase, string $message, array $context = []): void
    {
        if ($progressReporter === null) {
            return;
        }

        $progressReporter(array_merge($context, [
            'phase' => $phase,
            'message' => $message,
        ]));
    }
}
