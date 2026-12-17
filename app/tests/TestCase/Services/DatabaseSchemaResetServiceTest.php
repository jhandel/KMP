<?php
declare(strict_types=1);

namespace App\Test\TestCase\Services;

use App\Services\BackupSchemaManifestService;
use App\Services\BackupService;
use App\Services\Cache\ReadModelCacheRestore;
use App\Services\DatabaseSchemaResetService;
use App\Test\TestCase\BaseTestCase;
use Cake\Database\Connection;
use Cake\Database\Driver\Postgres;
use Cake\Database\Driver\Sqlite;
use Cake\Utility\Text;
use PDO;
use ReflectionMethod;
use RuntimeException;

/**
 * @covers \App\Services\DatabaseSchemaResetService
 */
class DatabaseSchemaResetServiceTest extends BaseTestCase
{
    public function testResetUsesTheRestoreConnectionInsteadOfTheDefault(): void
    {
        $target = $this->createMock(Connection::class);
        $target->expects($this->once())->method('getDriver')->willReturn(new Sqlite([]));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Backup schema reset requires PostgreSQL.');
        (new DatabaseSchemaResetService())->reset(
            ['version' => 1, 'tables' => []],
            fn() => $this->fail('The restore must stop before dropping any tables.'),
            $target,
        );
    }

    public function testSchemaResetPreservesCacheInvalidationAndRotatesGeneration(): void
    {
        $before = ReadModelCacheRestore::capture($this->connection);
        $this->assertNotEmpty($before);
        $oldRevision = $this->connection->execute('SELECT revision FROM application_read_cache_revision')->fetchColumn(0);
        $manifest = (new BackupSchemaManifestService())->export([], 'test');
        (new DatabaseSchemaResetService())->reset($manifest);
        $this->assertCount(count($before), ReadModelCacheRestore::capture($this->connection));
        $this->assertNotSame($oldRevision, $this->connection->execute('SELECT revision FROM application_read_cache_revision')->fetchColumn(0));
        $this->connection->execute('DELETE FROM branches WHERE FALSE');
        $this->assertSame(1, (int)$this->connection->execute('SELECT count(*) FROM application_read_cache_changes')->fetchColumn(0));
    }

    public function testRestoredSequencesAdvanceNumericIdsAndSkipNativeUuidIds(): void
    {
        $this->connection->execute('CREATE TABLE backup_uuid_sequence_test (id UUID PRIMARY KEY)');
        $this->connection->execute('CREATE TABLE backup_serial_sequence_test (id SERIAL PRIMARY KEY)');
        $id = Text::uuid();
        $restoredNumericId = 37;
        $this->connection->execute('INSERT INTO backup_uuid_sequence_test VALUES (?)', [$id]);
        $this->connection->execute('INSERT INTO backup_serial_sequence_test VALUES (?)', [$restoredNumericId]);
        $reset = new ReflectionMethod(BackupService::class, 'resetPostgresSequences');
        $reset->invoke(
            new BackupService('test'),
            $this->connection,
            $this->connection->getSchemaCollection(),
            $this->connection->getDriver(),
            ['backup_uuid_sequence_test', 'backup_serial_sequence_test'],
        );

        $nextId = $this->connection->execute(
            'INSERT INTO backup_serial_sequence_test DEFAULT VALUES RETURNING id',
        )->fetchColumn(0);
        $this->assertSame($restoredNumericId + 1, (int)$nextId);
        $this->assertSame(
            $id,
            $this->connection->execute('SELECT id FROM backup_uuid_sequence_test')->fetchColumn(0),
        );
    }

    public function testNativeUuidColumnsSurviveSchemaExportAndRecreation(): void
    {
        $table = 'backup_uuid_test';
        $this->connection->execute("CREATE TABLE $table (id UUID PRIMARY KEY, tenant_id UUID NOT NULL)");
        $manifest = (new BackupSchemaManifestService())->export([], 'test');
        $plan = new ReflectionMethod(DatabaseSchemaResetService::class, 'buildResetPlan');
        $sql = $plan->invoke(new DatabaseSchemaResetService(), $this->connection->getDriver(), [
            $table => $manifest['tables'][$table],
        ]);
        $this->connection->execute("DROP TABLE $table");
        $this->connection->execute($sql['tables'][0]['sql']);
        $id = Text::uuid();
        $tenantId = Text::uuid();
        $this->connection->execute("INSERT INTO $table (id, tenant_id) VALUES (?, ?)", [$id, $tenantId]);

        $row = $this->connection->execute(
            "SELECT id, tenant_id, pg_typeof(id)::text AS id_type, pg_typeof(tenant_id)::text AS tenant_type FROM $table",
        )->fetch('assoc');
        $this->assertSame([
            'id' => $id,
            'tenant_id' => $tenantId,
            'id_type' => 'uuid',
            'tenant_type' => 'uuid',
        ], $row);
    }

    public function testPartialUniqueIndexSurvivesSchemaExportAndRecreation(): void
    {
        $this->assertInstanceOf(Postgres::class, $this->connection->getDriver());
        $table = 'backup_partial_index_test';
        $this->connection->execute("CREATE TABLE $table (id INT PRIMARY KEY, template_id INT, terminal BOOLEAN)");
        $this->connection->execute("CREATE UNIQUE INDEX backup_one_terminal ON $table (template_id) WHERE terminal");
        $manifest = (new BackupSchemaManifestService())->export([], 'test');
        $plan = new ReflectionMethod(DatabaseSchemaResetService::class, 'buildResetPlan');
        $sql = $plan->invoke(new DatabaseSchemaResetService(), $this->connection->getDriver(), [
            $table => $manifest['tables'][$table],
        ]);
        $this->connection->execute("DROP TABLE $table");
        $this->connection->execute($sql['tables'][0]['sql']);
        foreach ($sql['indexes'] as $indexSql) {
            $this->connection->execute($indexSql);
        }
        $this->connection->execute("INSERT INTO $table VALUES (1, 1, FALSE), (2, 1, FALSE), (3, 1, TRUE)");
        $this->assertSame(3, (int)$this->connection->execute("SELECT COUNT(*) FROM $table")->fetchColumn(0));
        // A duplicate terminal is still rejected, without aborting the enclosing test transaction.
        $this->connection->execute("INSERT INTO $table VALUES (4, 1, TRUE) ON CONFLICT DO NOTHING");
        $this->assertSame(3, (int)$this->connection->execute("SELECT COUNT(*) FROM $table")->fetchColumn(0));
    }

    public function testPartialIndexesRejectUnsupportedTargetBeforeReset(): void
    {
        $plan = new ReflectionMethod(DatabaseSchemaResetService::class, 'buildResetPlan');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Backup schema reset requires PostgreSQL');
        $plan->invoke(new DatabaseSchemaResetService(), new Sqlite([]), [
            'items' => [
                'columns' => ['id' => ['type' => 'integer']],
                'indexes' => ['active_items' => ['columns' => ['id'], 'where' => 'id > 0']],
            ],
        ]);
    }

    public function testColumnTypeSqlSupportsFractionalTemporalTypes(): void
    {
        $service = new DatabaseSchemaResetService();
        $method = new ReflectionMethod(DatabaseSchemaResetService::class, 'columnTypeSql');
        $driver = new Postgres([]);

        $this->assertSame(
            'TIMESTAMP(6)',
            $method->invoke($service, $driver, 'timestampfractional', [], false),
        );
        $this->assertSame(
            'TIMESTAMP(6)',
            $method->invoke($service, $driver, 'datetimefractional', [], false),
        );
        $this->assertSame(
            'TIME(6)',
            $method->invoke($service, $driver, 'timefractional', [], false),
        );
    }

    public function testColumnTypeSqlSupportsSmallInteger(): void
    {
        $service = new DatabaseSchemaResetService();
        $method = new ReflectionMethod(DatabaseSchemaResetService::class, 'columnTypeSql');
        $driver = new Postgres([]);

        $this->assertSame(
            'SMALLINT',
            $method->invoke($service, $driver, 'smallinteger', [], false),
        );
    }

    public function testColumnTypeSqlKeepsDecimalScaleFromSchemaManifest(): void
    {
        $service = new DatabaseSchemaResetService();
        $method = new ReflectionMethod(DatabaseSchemaResetService::class, 'columnTypeSql');
        $driver = new Postgres([]);

        // CakePHP describes DECIMAL(10,8) as length 10 (total digits) and precision 8 (fraction digits).
        $this->assertSame(
            'DECIMAL(10,8)',
            $method->invoke($service, $driver, 'decimal', ['length' => 10, 'precision' => 8], false),
        );
        $this->assertSame(
            'DECIMAL(11,8)',
            $method->invoke($service, $driver, 'decimal', ['precision' => 11, 'scale' => 8], false),
        );
        $this->assertSame('DECIMAL(10,0)', $method->invoke($service, $driver, 'decimal', [], false));
    }

    public function testGatheringCoordinatesKeepTheirScaleThroughSchemaExport(): void
    {
        $manifest = (new BackupSchemaManifestService())->export([], 'test');
        $columns = $manifest['tables']['gatherings']['columns'];
        $service = new DatabaseSchemaResetService();
        $method = new ReflectionMethod(DatabaseSchemaResetService::class, 'columnTypeSql');
        $driver = new Postgres([]);

        $this->assertSame('DECIMAL(10,8)', $method->invoke($service, $driver, 'decimal', $columns['latitude'], false));
        $this->assertSame('DECIMAL(11,8)', $method->invoke($service, $driver, 'decimal', $columns['longitude'], false));
    }

    public function testColumnTypeSqlPreservesPostgresCitext(): void
    {
        $service = new DatabaseSchemaResetService();
        $method = new ReflectionMethod(DatabaseSchemaResetService::class, 'columnTypeSql');

        $this->assertSame(
            'CITEXT',
            $method->invoke($service, new Postgres([]), 'citext', [], false),
        );
    }

    public function testReferentialActionSqlNormalizesCompactVariants(): void
    {
        $service = new DatabaseSchemaResetService();
        $method = new ReflectionMethod(DatabaseSchemaResetService::class, 'referentialActionSql');

        $this->assertSame('NO ACTION', $method->invoke($service, 'NOACTION'));
        $this->assertSame('SET NULL', $method->invoke($service, 'setNull'));
        $this->assertSame('SET DEFAULT', $method->invoke($service, 'setDefault'));
    }

    public function testDefaultSqlNormalizesPostgresBooleanIntegerDefaults(): void
    {
        $service = new DatabaseSchemaResetService();
        $method = new ReflectionMethod(DatabaseSchemaResetService::class, 'defaultSql');
        $driver = new Postgres([]);

        $this->assertSame('FALSE', $method->invoke($service, $driver, 0, 'boolean'));
        $this->assertSame('TRUE', $method->invoke($service, $driver, 1, 'boolean'));
    }

    public function testDefaultSqlNormalizesLegacyCharsetJsonDefaultForPostgres(): void
    {
        $service = new DatabaseSchemaResetService();
        $method = new ReflectionMethod(DatabaseSchemaResetService::class, 'defaultSql');
        $driver = new Postgres([]);

        $this->assertSame(
            "'{}'::jsonb",
            $method->invoke($service, $driver, "_utf8mb4\\'{}\\'", 'json'),
        );
    }

    public function testIndexSqlPrefixesIndexNamesRepeatedAcrossTables(): void
    {
        $service = new DatabaseSchemaResetService();
        $method = new ReflectionMethod(DatabaseSchemaResetService::class, 'indexSql');
        $driver = new Postgres([]);

        $sql = $method->invoke($service, $driver, [
            'activities_activity_groups' => [
                'constraints' => [
                    'name' => [
                        'type' => 'unique',
                        'columns' => ['name'],
                    ],
                ],
            ],
            'awards_domains' => [
                'constraints' => [
                    'name' => [
                        'type' => 'unique',
                        'columns' => ['name'],
                    ],
                ],
            ],
        ]);

        $this->assertSame(
            'CREATE UNIQUE INDEX "activities_activity_groups_name" ON "activities_activity_groups" ("name")',
            $sql[0],
        );
        $this->assertSame(
            'CREATE UNIQUE INDEX "awards_domains_name" ON "awards_domains" ("name")',
            $sql[1],
        );
    }

    public function testSchemaRoundTripKeepsIndexNamesAndIdentityColumns(): void
    {
        $table = 'backup_round_trip_test';
        $this->connection->execute(
            "CREATE TABLE $table (id INTEGER GENERATED BY DEFAULT AS IDENTITY, "
            . 'legacy_id SERIAL, code VARCHAR(20) NOT NULL, '
            . 'CONSTRAINT backup_round_trip_custom_pkey PRIMARY KEY (id), '
            . "CONSTRAINT backup_round_trip_code_check CHECK (code <> ''))",
        );
        $this->connection->execute("COMMENT ON COLUMN $table.code IS 'Owner''s short code'");
        $this->connection->execute("CREATE UNIQUE INDEX idx_backup_round_trip_code ON $table (code)");
        $this->connection->execute("CREATE INDEX idx_backup_round_trip_legacy ON $table (legacy_id)");
        $before = (new BackupSchemaManifestService())->export([], 'test')['tables'][$table];

        $plan = new ReflectionMethod(DatabaseSchemaResetService::class, 'buildResetPlan');
        $sql = $plan->invoke(new DatabaseSchemaResetService(), $this->connection->getDriver(), [$table => $before]);
        $this->connection->execute("DROP TABLE $table");
        $this->connection->execute($sql['tables'][0]['sql']);
        foreach (array_merge($sql['comments'], $sql['checks'], $sql['indexes']) as $statement) {
            $this->connection->execute($statement);
        }
        $after = (new BackupSchemaManifestService())->export([], 'test')['tables'][$table];

        $this->assertSame('BY DEFAULT', $before['columns']['id']['generated']);
        $this->assertSame("Owner's short code", $before['columns']['code']['comment']);
        $this->assertSame('check', $before['constraints']['backup_round_trip_code_check']['type']);
        $this->assertSame($before, $after);
        $this->assertSame(['backup_round_trip_custom_pkey', 'idx_backup_round_trip_code', 'idx_backup_round_trip_legacy'], $this->connection->execute(
            'SELECT relname FROM pg_class WHERE relkind = ? AND relname LIKE ? ORDER BY relname',
            ['i', '%backup_round_trip%'],
        )->fetchAll(PDO::FETCH_COLUMN));
    }

    public function testIndexNamesFromEarlierRestoresAreKeptAsRecorded(): void
    {
        $method = new ReflectionMethod(DatabaseSchemaResetService::class, 'indexSql');
        $sql = $method->invoke(new DatabaseSchemaResetService(), new Postgres([]), [
            'action_item_logs' => [
                'indexes' => [
                    'action_item_logs_idx_action_item_logs_item' => ['columns' => ['action_item_id']],
                ],
            ],
        ]);

        $this->assertSame([
            'CREATE INDEX "action_item_logs_idx_action_item_logs_item" ON "action_item_logs" ("action_item_id")',
        ], $sql);
    }

    public function testIndexNamesThatClashWithTablesOrSequencesArePrefixed(): void
    {
        $method = new ReflectionMethod(DatabaseSchemaResetService::class, 'indexSql');
        $sql = $method->invoke(new DatabaseSchemaResetService(), new Postgres([]), [
            'members' => [
                'columns' => ['id' => ['type' => 'integer', 'autoIncrement' => true]],
                'indexes' => ['notes_id_seq' => ['columns' => ['id']]],
            ],
            'notes' => [
                'columns' => ['id' => ['type' => 'integer', 'autoIncrement' => true]],
                'indexes' => ['members' => ['columns' => ['id']]],
            ],
        ]);

        $this->assertSame([
            'CREATE INDEX "members_notes_id_seq" ON "members" ("id")',
            'CREATE INDEX "notes_members" ON "notes" ("id")',
        ], $sql);
    }

    public function testLegacyPrimaryKeysAndAutoIncrementKeepPostgresDefaults(): void
    {
        $method = new ReflectionMethod(DatabaseSchemaResetService::class, 'createTableSql');
        $service = new DatabaseSchemaResetService();
        $driver = new Postgres([]);
        $spec = static fn(array $id, array $primary): array => [
            'columns' => ['id' => ['type' => 'integer', 'null' => false] + $id],
            'constraints' => ['primary' => ['type' => 'primary', 'columns' => ['id']] + $primary],
        ];

        $this->assertSame(
            'CREATE TABLE "items" ("id" SERIAL NOT NULL, PRIMARY KEY ("id"))',
            $method->invoke($service, $driver, 'items', $spec(['autoIncrement' => true], [])),
        );
        $this->assertSame(
            'CREATE TABLE "items" ("id" INTEGER GENERATED BY DEFAULT AS IDENTITY NOT NULL, '
            . 'CONSTRAINT "items_pkey" PRIMARY KEY ("id"))',
            $method->invoke($service, $driver, 'items', $spec(
                ['autoIncrement' => true, 'generated' => 'ALWAYS'],
                ['constraint' => 'items_pkey'],
            ), [
                'items' => ['primary' => 'items_pkey'],
            ]),
        );
    }
}
