<?php
declare(strict_types=1);

namespace App\Services;

use App\Model\Table\AppSettingsTable;
use Awards\Services\AwardsDefaultSettings;
use Cake\Cache\Cache;
use Cake\Database\Exception\DatabaseException;
use Cake\Database\Exception\MissingConnectionException;
use Cake\I18n\DateTime;
use Cake\Log\Log;
use Cake\ORM\TableRegistry;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * Single owner of the default application settings every tenant database must contain.
 *
 * Defaults are create-only: an existing row is never overwritten, including one a kingdom
 * has deliberately emptied. Bump {@see self::CURRENT_CONFIG_VERSION} whenever a default is
 * added so existing tenants pick it up on their next request, job, or schedule run.
 */
class TenantDefaultSettingsInitializer
{
    public const CURRENT_CONFIG_VERSION = '26.11.29.a';

    private const VERSION_SETTING = 'KMP.configVersion';

    /**
     * Settings that earlier releases created and no longer use.
     */
    private const RETIRED_SETTINGS = [
        'Member.AdditionalInfo.DisableAuthorizationSharing',
    ];

    /**
     * Ensure defaults for whichever database is bound as the default connection.
     *
     * Safe to call on every tenant entry: it costs one cached settings read when the tenant
     * is current. It never interrupts the caller; a failure is logged and retried next time.
     */
    public function ensureDefaults(): void
    {
        try {
            if ($this->isCurrent()) {
                return;
            }
        } catch (DatabaseException | MissingConnectionException | PDOException) {
            // No reachable settings table (for example tooling that boots without a database).
            return;
        }

        try {
            if ((new RestoreStatusService())->isLocked()) {
                return;
            }
            $this->initialize();
        } catch (Throwable $exception) {
            Log::error(sprintf(
                'Tenant default settings were not applied: %s: %s',
                $exception::class,
                $exception->getMessage(),
            ));
        }
    }

    /**
     * Create every missing default setting, then record the configuration version.
     *
     * @throws \RuntimeException When a default could not be written; the version is left unchanged.
     */
    public function initialize(): void
    {
        if ($this->isCurrent()) {
            return;
        }

        $table = $this->settingsTable();
        $existing = array_fill_keys(
            $table->find()->select(['name'])->all()->extract('name')->toList(),
            true,
        );

        foreach ($this->defaults() as [$name, $value, $type]) {
            if (isset($existing[$name])) {
                continue;
            }
            if (!$table->setAppSetting($name, $value, $type, true)) {
                throw new RuntimeException(sprintf('Default setting %s could not be created.', $name));
            }
        }

        foreach (self::RETIRED_SETTINGS as $name) {
            if (isset($existing[$name])) {
                $table->deleteAppSetting($name, true);
            }
        }

        if (!Cache::clear('_cake_model_')) {
            Log::warning('Failed clearing _cake_model_ cache during config version update.');

            return;
        }
        if (!$table->setAppSetting(self::VERSION_SETTING, self::CURRENT_CONFIG_VERSION, null, true)) {
            throw new RuntimeException('Tenant configuration version could not be recorded.');
        }
    }

    /**
     * Whether the bound database already has the defaults for this release.
     */
    private function isCurrent(): bool
    {
        return $this->settingsTable()->getSetting(self::VERSION_SETTING) === self::CURRENT_CONFIG_VERSION;
    }

    /**
     * Resolve the settings table from the current locator so the active tenant is always used.
     */
    private function settingsTable(): AppSettingsTable
    {
        $table = TableRegistry::getTableLocator()->get('AppSettings');
        assert($table instanceof AppSettingsTable);

        return $table;
    }

    /**
     * @return list<array{0: string, 1: string, 2: string|null}> Setting name, default value, and type.
     */
    private function defaults(): array
    {
        $yesterday = DateTime::now()->subDays(1)->toDateString();

        return [
            // Core
            ['KMP.BranchInitRun', '', null],
            ['KMP.KingdomName', 'please_set', null],
            ['KMP.LongSiteTitle', 'Kingdom Management Portal', null],
            ['KMP.ShortSiteTitle', 'KMP', null],
            ['KMP.BannerLogo', 'badge.png', 'image'],
            ['KMP.Login.Graphic', 'populace_badge.png', 'image'],
            ['KMP.EnablePublicRegistration', 'yes', null],
            ['KMP.DefaultTimezone', 'America/Chicago', null],
            ['App.version', '0.0.0', null],
            ['Member.ViewCard.Graphic', 'auth_card_back.gif', 'image'],
            ['Member.ViewCard.HeaderColor', 'gold', null],
            ['Member.ViewCard.Template', 'view_card', null],
            ['Member.ViewMobileCard.Template', 'view_mobile_card', null],
            ['Member.MobileCard.ThemeColor', 'gold', null],
            ['Member.MobileCard.BgColor', 'gold', null],
            ['Members.AccountVerificationContactEmail', 'please_set', null],
            ['Members.AccountDisabledContactEmail', 'please_set', null],
            ['Members.NewMemberSecretaryEmail', 'member@test.com', null],
            ['Members.NewMinorSecretaryEmail', 'minorSet@test.com', null],
            ['Email.SystemEmailFromAddress', 'site@test.com', null],
            ['Email.SiteAdminSignature', 'site', null],
            ['Activity.SecretaryEmail', 'please_set', null],
            ['Activity.SecretaryName', 'please_set', null],
            ['Warrant.LastCheck', $yesterday, null],
            ['KMP.RequireActiveWarrantForSecurity', 'yes', null],
            ['Warrant.RosterApprovalsRequired', '2', null],
            ['KMP.AppSettings.HelpUrl', 'https://github.com/Ansteorra/KMP/wiki/App-Settings', null],
            ['Branches.Types', yaml_emit(['Kingdom', 'Principality', 'Region', 'Local Group', 'N/A']), 'yaml'],

            // Activities
            ['Activities.NextStatusCheck', $yesterday, null],
            ['Plugin.Activities.Active', 'yes', null],

            // Officers
            ['Officer.NextStatusCheck', $yesterday, null],
            ['Plugin.Officers.Active', 'yes', null],

            // Waivers
            ['Plugin.Waivers.Active', 'yes', null],
            ['Plugin.Waivers.ShowInNavigation', 'yes', null],
            ['Waivers.ComplianceDays', '2', null],

            // Awards
            ['Plugin.Awards.Active', 'yes', null],
            ...AwardsDefaultSettings::defaults(),

            // Queue administration and feedback submission
            ['Plugin.Queue.Active', 'yes', null],
            ['KMP.GitHub.Owner', 'Ansteorra', null],
            ['KMP.GitHub.Project', 'KMP', null],
            ['Plugin.GitHubIssueSubmitter.Active', 'yes', null],
            [
                'Plugin.GitHubIssueSubmitter.PopupMessage',
                'This Feedback form is anonymous and will be submitted to the KMP GitHub repository. '
                    . 'Please do not include any pii or use this for support requests.',
                null,
            ],
        ];
    }
}
