<?php
declare(strict_types=1);

namespace Reports\Test\TestCase;

use Cake\Database\Connection;
use Cake\Database\Driver\Sqlite;
use Cake\Datasource\ConnectionManager;

/**
 * Points the `platform` connection at an in-memory database holding the report template library tables, the
 * way the platform admin portal tests do, and puts the real connection back afterwards.
 */
trait TemplateLibraryTrait
{
    private mixed $savedPlatformConfig = null;

    /**
     * Use an empty in-memory platform database with the library tables.
     */
    protected function useLibraryDatabase(): Connection
    {
        $this->savedPlatformConfig = ConnectionManager::getConfig('platform');
        ConnectionManager::drop('platform');
        ConnectionManager::setConfig('platform', [
            'className' => Connection::class,
            'driver' => Sqlite::class,
            'database' => ':memory:',
            'cacheMetadata' => false,
            'quoteIdentifiers' => false,
        ]);
        $connection = ConnectionManager::get('platform');
        assert($connection instanceof Connection);
        self::createLibraryTables($connection);

        return $connection;
    }

    /**
     * Put the real platform connection back.
     */
    protected function restoreLibraryDatabase(): void
    {
        ConnectionManager::drop('platform');
        if ($this->savedPlatformConfig !== null) {
            ConnectionManager::setConfig('platform', $this->savedPlatformConfig);
        }
    }

    /**
     * Create the library tables, matching `CreateReportFormTemplates`.
     */
    protected static function createLibraryTables(Connection $connection): void
    {
        $connection->execute(
            'CREATE TABLE IF NOT EXISTS report_form_templates (
                id VARCHAR(36) PRIMARY KEY,
                slug VARCHAR(120) NOT NULL UNIQUE,
                name VARCHAR(255) NOT NULL,
                description TEXT NULL,
                category VARCHAR(100) NULL,
                department VARCHAR(255) NULL,
                document TEXT NOT NULL,
                version INTEGER NOT NULL DEFAULT 1,
                change_summary TEXT NULL,
                status VARCHAR(20) NOT NULL DEFAULT \'published\',
                published_by VARCHAR(255) NULL,
                published_at TEXT NOT NULL,
                created_at TEXT NOT NULL,
                modified_at TEXT NULL
            )',
        );
        $connection->execute(
            'CREATE TABLE IF NOT EXISTS report_form_template_submissions (
                id VARCHAR(36) PRIMARY KEY,
                tenant_id VARCHAR(36) NULL,
                tenant_slug VARCHAR(80) NOT NULL,
                tenant_name VARCHAR(255) NOT NULL,
                form_name VARCHAR(255) NOT NULL,
                document TEXT NOT NULL,
                note TEXT NULL,
                submitted_by_name VARCHAR(255) NULL,
                submitted_by_email VARCHAR(255) NULL,
                status VARCHAR(20) NOT NULL DEFAULT \'pending\',
                template_id VARCHAR(36) NULL,
                review_note TEXT NULL,
                reviewed_by VARCHAR(255) NULL,
                reviewed_at TEXT NULL,
                submitted_at TEXT NOT NULL
            )',
        );
    }
}
