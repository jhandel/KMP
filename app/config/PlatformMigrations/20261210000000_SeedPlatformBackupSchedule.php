<?php
declare(strict_types=1);

use Migrations\BaseMigration;

// phpcs:disable PSR1.Classes.ClassDeclaration.MissingNamespace
// phpcs:disable Squiz.Classes.ClassFileName.NoMatch

class SeedPlatformBackupSchedule extends BaseMigration
{
    /** Back up the platform metadata database on the backup-policy cadence. */
    public function up(): void
    {
        $this->table('platform_schedules')->insert([[
            'id' => 'c3f1b6d2-5a4e-4f0b-9d7c-2e8a1b9f6c40',
            'name' => 'platform-backup',
            'cron_expression' => '0 3 * * *',
            'command' => 'platform:run-cake-command',
            'enabled' => true,
            'tenant_scope' => 'platform',
            'tenant_id' => null,
            'payload' => json_encode(['command' => 'platform_backups_enqueue'], JSON_THROW_ON_ERROR),
            'options' => json_encode(['fail_fast' => true], JSON_THROW_ON_ERROR),
            'status' => 'idle',
            'created_at' => date('Y-m-d H:i:s'),
        ]])->saveData();
    }

    /** Remove the platform backup schedule. */
    public function down(): void
    {
        $this->execute("DELETE FROM platform_schedules WHERE name = 'platform-backup'");
    }
}
