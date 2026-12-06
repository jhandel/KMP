<?php
declare(strict_types=1);

namespace App\Test\TestCase\Services;

use App\KMP\StaticHelpers;
use App\Model\Table\AppSettingsTable;
use App\Services\RestoreStatusService;
use App\Services\TenantDefaultSettingsInitializer;
use App\Test\TestCase\BaseTestCase;
use Awards\Model\Entity\Recommendation;
use Cake\Cache\Cache;

/**
 * A tenant database that has only been migrated must end up with every setting the application
 * reads without a fallback, and an existing tenant must never have its own values overwritten.
 */
class TenantDefaultSettingsInitializerTest extends BaseTestCase
{
    private AppSettingsTable $settings;

    protected function setUp(): void
    {
        parent::setUp();
        $settings = $this->getTableLocator()->get('AppSettings');
        $this->assertInstanceOf(AppSettingsTable::class, $settings);
        $this->settings = $settings;
        $this->resetSettingCaches();
    }

    protected function tearDown(): void
    {
        Cache::clear('restore_status');
        parent::tearDown();
        $this->resetSettingCaches();
    }

    public function testBlankTenantReceivesEverySettingReadWithoutFallback(): void
    {
        $this->settings->deleteAll([]);
        $this->resetSettingCaches();

        (new TenantDefaultSettingsInitializer())->initialize();
        $this->resetSettingCaches();

        foreach (
            [
                'KMP.ShortSiteTitle',
                'KMP.LongSiteTitle',
                'KMP.KingdomName',
                'KMP.BannerLogo',
                'KMP.Login.Graphic',
                'KMP.AppSettings.HelpUrl',
                'App.version',
                'Branches.Types',
                'Members.AccountVerificationContactEmail',
                'Member.MobileCard.ThemeColor',
                'Member.MobileCard.BgColor',
                'Warrant.LastCheck',
                'Awards.RecButtonClass',
                'Awards.RecommendationStatuses',
                'Awards.RecommendationStatesRequireCanViewHidden',
                'Awards.RecommendationStateRules',
            ] as $name
        ) {
            $this->assertNotNull(StaticHelpers::getAppSetting($name), $name . ' should exist on a blank tenant');
        }

        $this->assertArrayHasKey('In Progress', Recommendation::getStatuses());
        $this->assertContains('No Action', Recommendation::getHiddenStates());
        $this->assertSame(
            TenantDefaultSettingsInitializer::CURRENT_CONFIG_VERSION,
            $this->settings->getSetting('KMP.configVersion'),
        );
    }

    public function testBlankTenantHasEveryRoutedPluginEnabled(): void
    {
        $this->settings->deleteAll([]);
        $this->resetSettingCaches();

        (new TenantDefaultSettingsInitializer())->initialize();
        $this->resetSettingCaches();

        foreach (['Activities', 'Officers', 'Awards', 'Waivers', 'Queue', 'GitHubIssueSubmitter'] as $plugin) {
            $this->assertTrue(StaticHelpers::pluginEnabled($plugin), $plugin . ' should be enabled by default');
        }
        $this->assertFalse(StaticHelpers::pluginEnabled('Reports'), 'Reports stays off until switched on');
    }

    public function testExistingValuesAreNeverOverwritten(): void
    {
        $this->settings->setAppSetting('Members.NewMinorSecretaryEmail', '', null, true);
        $this->settings->setAppSetting('Waivers.ComplianceDays', '0', null, true);
        $this->settings->setAppSetting('Plugin.Awards.Active', 'no', null, true);
        $this->settings->setAppSetting('KMP.configVersion', '0.0.0', null, true);
        $this->resetSettingCaches();

        (new TenantDefaultSettingsInitializer())->initialize();

        $this->assertSame('', $this->storedValue('Members.NewMinorSecretaryEmail'));
        $this->assertSame('0', $this->storedValue('Waivers.ComplianceDays'));
        $this->assertSame('no', $this->storedValue('Plugin.Awards.Active'));
    }

    public function testCurrentTenantIsLeftAlone(): void
    {
        $this->settings->setAppSetting(
            'KMP.configVersion',
            TenantDefaultSettingsInitializer::CURRENT_CONFIG_VERSION,
            null,
            true,
        );
        $this->settings->deleteAll(['name' => 'Awards.RecButtonClass']);
        $this->resetSettingCaches();

        (new TenantDefaultSettingsInitializer())->initialize();

        $this->assertFalse($this->settings->exists(['name' => 'Awards.RecButtonClass']));
    }

    public function testRetiredSettingIsRemoved(): void
    {
        $this->settings->setAppSetting('Member.AdditionalInfo.DisableAuthorizationSharing', 'bool|user', null, false);
        $this->settings->setAppSetting('KMP.configVersion', '0.0.0', null, true);
        $this->resetSettingCaches();

        (new TenantDefaultSettingsInitializer())->initialize();

        $this->assertFalse($this->settings->exists(['name' => 'Member.AdditionalInfo.DisableAuthorizationSharing']));
    }

    public function testEnsureDefaultsWaitsWhileRestoreHoldsTheLock(): void
    {
        $this->settings->setAppSetting('KMP.configVersion', '0.0.0', null, true);
        $this->settings->deleteAll(['name' => 'Awards.RecButtonClass']);
        $this->resetSettingCaches();
        $this->assertTrue((new RestoreStatusService())->acquireLock(['source' => 'test']));

        (new TenantDefaultSettingsInitializer())->ensureDefaults();

        $this->assertFalse($this->settings->exists(['name' => 'Awards.RecButtonClass']));
        $this->assertSame('0.0.0', $this->storedValue('KMP.configVersion'));

        Cache::clear('restore_status');
        (new TenantDefaultSettingsInitializer())->ensureDefaults();

        $this->assertTrue($this->settings->exists(['name' => 'Awards.RecButtonClass']));
        $this->assertSame(
            TenantDefaultSettingsInitializer::CURRENT_CONFIG_VERSION,
            $this->storedValue('KMP.configVersion'),
        );
    }

    private function storedValue(string $name): ?string
    {
        $row = $this->settings->find()->select(['value'])->where(['name' => $name])->disableHydration()->first();

        return $row === null ? null : $row['value'];
    }

    /**
     * Direct deletes bypass the table callbacks, so drop both the shared and request-local caches.
     */
    private function resetSettingCaches(): void
    {
        Cache::clear('default');
        AppSettingsTable::clearRequestCaches();
    }
}
