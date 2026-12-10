<?php
declare(strict_types=1);

namespace App\Services\Backup;

/**
 * Upgrades decoded backup payloads before they are restored to the current schema.
 */
interface BackupPayloadMigratorInterface
{
    /**
     * Stable migrator name recorded in upgrade stats.
     */
    public function name(): string;

    /**
     * Tables whose rows this migrator reads or writes.
     *
     * Restore loads only these tables into memory before upgrading; every other
     * table is present in the payload as an empty placeholder and its rows are
     * streamed from the archive afterwards. A migrator must not read or write
     * rows of any table it does not list.
     *
     * @return list<string>
     */
    public function tables(): array;

    /**
     * @param array<string, mixed> $payload Decoded backup payload.
     */
    public function shouldRun(array $payload): bool;

    /**
     * @param array<string, mixed> $payload Decoded backup payload.
     * @return array{payload: array<string, mixed>, stats: array<string, int>}
     */
    public function migrate(array $payload): array;
}
