<?php
declare(strict_types=1);

use Migrations\BaseMigration;

// phpcs:disable PSR1.Classes.ClassDeclaration.MissingNamespace
// phpcs:disable Squiz.Classes.ClassFileName.NoMatch

class SeedReportsGenerateSchedule extends BaseMigration
{
    /**
     * Run the report generator hourly in each active kingdom. Kingdoms run on a UTC clock, so the command
     * applies each kingdom's time zone itself, and it exits at once where the Reports module is off.
     */
    public function up(): void
    {
        $this->table('platform_schedules')->insert([[
            'id' => '5d0f3c62-9a4e-4f61-bd0e-6c1f4b7a2e58',
            'name' => 'reports-generate',
            'cron_expression' => '7 * * * *',
            'command' => 'platform:run-cake-command',
            'enabled' => true,
            'tenant_scope' => 'all_active_tenants',
            'tenant_id' => null,
            'payload' => json_encode(['command' => 'reports_generate'], JSON_THROW_ON_ERROR),
            'options' => json_encode([
                'requires_tenant_connection' => true, 'fail_fast' => false, 'record_empty_runs' => false,
            ], JSON_THROW_ON_ERROR),
            'status' => 'idle',
            'created_at' => date('Y-m-d H:i:s'),
        ]])->saveData();
    }

    /** Remove the hourly report generator schedule. */
    public function down(): void
    {
        $this->execute("DELETE FROM platform_schedules WHERE name = 'reports-generate'");
    }
}
