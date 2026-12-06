<?php
declare(strict_types=1);

namespace Reports\Command;

use App\KMP\TenantMetadata;
use App\Services\Secrets\SecretStoreFactory;
use App\Services\TenantConnectionManager;
use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;
use Cake\Datasource\ConnectionManager;
use Reports\Services\StarterForms;
use RuntimeException;

/**
 * Creates the module's starter report forms as drafts in one kingdom.
 */
class LoadStarterFormsCommand extends Command
{
    /**
     * @inheritDoc
     */
    public static function defaultName(): string
    {
        return 'load_starter_forms';
    }

    /**
     * @inheritDoc
     */
    protected function buildOptionParser(ConsoleOptionParser $parser): ConsoleOptionParser
    {
        return parent::buildOptionParser($parser)
            ->setDescription(
                'Create the starter report forms, converted from FormCraft, as unpublished drafts in a kingdom. '
                . 'Forms that already exist by name are left alone.',
            )
            ->addOption('tenant', ['help' => 'Slug of the kingdom to load the forms into.'])
            ->addOption('only', ['help' => 'Comma-separated starter form slugs to load instead of all of them.'])
            ->addOption('list', ['boolean' => true, 'default' => false, 'help' => 'List the starter forms and stop.']);
    }

    /**
     * @inheritDoc
     */
    public function execute(Arguments $args, ConsoleIo $io): int
    {
        if ($args->getOption('list')) {
            foreach ((new StarterForms())->definitions() as $slug => $definition) {
                $io->out(sprintf('%-38s %s (%s)', $slug, $definition['name'], $definition['department']));
            }

            return self::CODE_SUCCESS;
        }

        $slug = strtolower(trim((string)$args->getOption('tenant')));
        if ($slug === '') {
            $io->error('Give the kingdom with --tenant <slug>.');

            return self::CODE_ERROR;
        }
        $row = ConnectionManager::get('platform')
            ->execute('SELECT * FROM tenants WHERE slug = :slug LIMIT 1', ['slug' => $slug])
            ->fetch('assoc');
        $tenant = is_array($row) ? TenantMetadata::fromPlatformRow($row) : null;
        if ($tenant === null || $tenant->status !== 'active') {
            $io->error(sprintf('There is no active kingdom "%s".', $slug));

            return self::CODE_ERROR;
        }
        $only = array_values(array_filter(array_map('trim', explode(',', (string)$args->getOption('only')))));

        try {
            $manager = new TenantConnectionManager(SecretStoreFactory::fromConfig());
            $result = $manager->withTenant($tenant, fn(): array => (new StarterForms())->load($only));
        } catch (RuntimeException $exception) {
            $io->error($exception->getMessage());

            return self::CODE_ERROR;
        }

        foreach ($result['created'] as $name) {
            $io->out("Created draft: $name");
        }
        foreach ($result['skipped'] as $name => $reason) {
            $io->out("Skipped $name: $reason");
        }
        foreach ($result['notes'] as $name => $notes) {
            foreach ($notes as $note) {
                $io->warning("$name: $note");
            }
        }
        $io->success(sprintf(
            '%d starter forms created as drafts, %d skipped.',
            count($result['created']),
            count($result['skipped']),
        ));

        return self::CODE_SUCCESS;
    }
}
