<?php
declare(strict_types=1);

namespace App\Command;

use App\Services\Platform\TenantMigrationPlan;
use Cake\Command\Command;
use Cake\Command\SchemacacheClearCommand;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;
use Cake\Datasource\ConnectionManager;
use Migrations\Command\MigrateCommand as Migrate;

/**
 * RevertDatabase command.
 */
class UpdateDatabaseCommand extends Command
{
    /**
     * Hook method for defining this command's option parser.
     *
     * @see https://book.cakephp.org/4/en/console-commands/commands.html#defining-arguments-and-options
     * @param \Cake\Console\ConsoleOptionParser $parser The parser to be defined
     * @return \Cake\Console\ConsoleOptionParser The built parser.
     */
    public function buildOptionParser(ConsoleOptionParser $parser): ConsoleOptionParser
    {
        $parser = parent::buildOptionParser($parser)
            ->addOption('plugin', [
                'short' => 'p',
                'help' => 'The plugin to run migrations for',
            ])
            ->addOption('connection', [
                'short' => 'c',
                'help' => 'Datasource connection to migrate.',
                'default' => 'default',
            ])
            ->addOption('no-lock', [
                'help' => 'Do not write schema lock files after migrations.',
                'boolean' => true,
                'default' => false,
            ]);

        return $parser;
    }

    /**
     * Implement this method with your command's logic.
     *
     * @param \Cake\Console\Arguments $args The command arguments.
     * @param \Cake\Console\ConsoleIo $io The console io
     * @return int|null|void The exit code or null for success
     */
    public function execute(Arguments $args, ConsoleIo $io): ?int
    {
        $connection = trim((string)$args->getOption('connection'));
        if ($connection === '') {
            $io->err('A migration connection is required.');

            return Command::CODE_ERROR;
        }
        $migrationArgs = ['migrate', '--connection', $connection];
        if ((bool)$args->getOption('no-lock')) {
            $migrationArgs[] = '--no-lock';
        }
        $exitCode = $this->executeCommand(
            SchemacacheClearCommand::class,
            ['--connection', $connection],
            $io,
        );
        if ($exitCode !== null && $exitCode !== Command::CODE_SUCCESS) {
            $io->err('Schema cache clear failed.');

            return Command::CODE_ERROR;
        }

        // The plan owns stream order and is the only place allowed to issue a migration target.
        $steps = TenantMigrationPlan::forConnection(
            ConnectionManager::get($connection),
            TenantMigrationPlan::loadedPluginsWithMigrations(),
        );
        foreach ($steps as $step) {
            $stepArgs = $migrationArgs;
            if ($step['plugin'] !== null) {
                $stepArgs[] = '-p';
                $stepArgs[] = $step['plugin'];
            }
            if ($step['target'] !== null) {
                $stepArgs[] = '--target';
                $stepArgs[] = $step['target'];
            }
            $exitCode = $this->executeCommand(new Migrate(), $stepArgs, $io);
            if ($exitCode !== null && $exitCode !== Command::CODE_SUCCESS) {
                $io->err(sprintf('%s migrations failed.', $step['plugin'] ?? 'Application'));

                return Command::CODE_ERROR;
            }
        }
        $io->out('Platform migrations are managed separately with: bin/cake platform_migrate');

        return Command::CODE_SUCCESS;
    }
}
