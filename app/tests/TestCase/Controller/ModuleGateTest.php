<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Model\Table\AppSettingsTable;
use App\Services\ViewCellRegistry;
use App\Test\TestCase\Support\HttpIntegrationTestCase;
use Cake\Cache\Cache;

/**
 * A module that is switched off for a kingdom must stop responding everywhere from one decision:
 * its pages, its API, its navigation, and its tabs on core pages.
 */
class ModuleGateTest extends HttpIntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->enableCsrfToken();
        $this->enableSecurityToken();
        $this->authenticateAsSuperUser();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        Cache::clear('default');
        AppSettingsTable::clearRequestCaches();
    }

    public function testEnabledModulePageResponds(): void
    {
        $this->get('/awards/awards');

        $this->assertResponseOk();
    }

    public function testDisabledModulePageRedirectsBeforeTheActionRuns(): void
    {
        $this->switchOff('Awards');

        $this->get('/awards/awards');

        $this->assertRedirectContains('/members/view/');
        $this->assertFlashMessage('Awards is not enabled for this kingdom.');
        $this->assertNull($this->viewVariable('gridKey'), 'The module action must not run.');
        $this->assertSame('', (string)$this->_response->getBody(), 'Nothing from the module may be rendered.');
    }

    public function testDisabledModuleApiIsNotFound(): void
    {
        $this->switchOff('Officers');
        $this->configRequest(['headers' => ['Accept' => 'application/json']]);

        $this->get('/api/v1/officers/roster');

        $this->assertResponseCode(404);
    }

    public function testDisabledModuleLeavesOtherModulesAlone(): void
    {
        $this->switchOff('Awards');

        $this->get('/officers/departments');

        $this->assertResponseOk();
    }

    public function testDisabledModuleContributesNoNavigationOrTabs(): void
    {
        $url = '/members/view/' . self::TEST_MEMBER_AGATHA_ID;

        $this->get($url);
        $this->assertResponseOk();
        $this->assertContains('member-officers', $this->memberTabIds());
        $this->assertResponseContains('/officers/');

        $this->switchOff('Officers');

        $this->get($url);
        $this->assertResponseOk();
        $this->assertNotContains('member-officers', $this->memberTabIds());
        $this->assertContains('member-authorizations', $this->memberTabIds());
        $this->assertResponseNotContains('/officers/', 'Cached navigation must drop the module too.');
    }

    /**
     * @return list<string> Ids of the module tabs offered to the page just requested.
     */
    private function memberTabIds(): array
    {
        $cells = (array)$this->viewVariable('pluginViewCells');

        return array_values(array_column($cells[ViewCellRegistry::PLUGIN_TYPE_TAB] ?? [], 'id'));
    }

    /**
     * Switch a module off the way an undecided kingdom has it stored: its inherited app setting.
     */
    private function switchOff(string $module): void
    {
        $settings = $this->getTableLocator()->get('AppSettings');
        $this->assertInstanceOf(AppSettingsTable::class, $settings);
        $settings->setAppSetting('Plugin.' . $module . '.Active', 'no', null, true);
        AppSettingsTable::clearRequestCaches();
    }
}
