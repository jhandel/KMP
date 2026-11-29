<?php
declare(strict_types=1);

namespace App\Test\TestCase\Services\WorkflowRegistry;

use App\Services\WorkflowRegistry\WorkflowActionRegistry;
use App\Services\WorkflowRegistry\WorkflowApproverResolverRegistry;
use App\Services\WorkflowRegistry\WorkflowConditionRegistry;
use App\Services\WorkflowRegistry\WorkflowEntityRegistry;
use App\Services\WorkflowRegistry\WorkflowPluginLoader;
use App\Services\WorkflowRegistry\WorkflowTriggerRegistry;
use Cake\TestSuite\TestCase;
use ReflectionProperty;

/**
 * The workflow catalogue is deferred at bootstrap and built by whichever registry is touched first.
 */
class WorkflowPluginLoaderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->clearRegistries();
    }

    protected function tearDown(): void
    {
        $this->clearRegistries();
        parent::tearDown();
    }

    public function testDeferLoadBuildsNothingUntilARegistryIsUsed(): void
    {
        WorkflowPluginLoader::deferLoad();

        $this->assertSame([], $this->rawTriggers(), 'Deferring must not build the catalogue.');

        $this->assertNotNull(WorkflowTriggerRegistry::getTrigger('Core.ManualStart'));
        $this->assertContains('Awards', WorkflowTriggerRegistry::getRegisteredSources());
        $this->assertContains('Core', WorkflowActionRegistry::getRegisteredSources());
        $this->assertContains('Core', WorkflowConditionRegistry::getRegisteredSources());
        $this->assertContains('Core', WorkflowEntityRegistry::getRegisteredSources());
        $this->assertNotSame([], WorkflowApproverResolverRegistry::getAllResolvers());
    }

    public function testAnyRegistryBuildsTheWholeCatalogueOnce(): void
    {
        WorkflowPluginLoader::deferLoad();

        WorkflowActionRegistry::getRegisteredSources();
        $this->assertNotSame([], $this->rawTriggers(), 'One registry read builds every registry.');

        WorkflowTriggerRegistry::unregister('Core');
        WorkflowActionRegistry::getRegisteredSources();
        $this->assertNotContains(
            'Core',
            WorkflowTriggerRegistry::getRegisteredSources(),
            'A second read must not rebuild the catalogue.',
        );
    }

    public function testRegistrationAfterDeferBehavesLikeEagerLoading(): void
    {
        WorkflowPluginLoader::deferLoad();

        WorkflowTriggerRegistry::register('Core', [[
            'event' => 'Test.Replacement',
            'label' => 'Replacement',
            'description' => 'Replaces the core trigger source',
            'payloadSchema' => [],
        ]]);

        $this->assertNotNull(WorkflowTriggerRegistry::getTrigger('Test.Replacement'));
        $this->assertNull(
            WorkflowTriggerRegistry::getTrigger('Core.ManualStart'),
            'The catalogue loads before the caller registers, so the caller still wins.',
        );
    }

    public function testClearAfterDeferLeavesTheRegistryEmpty(): void
    {
        WorkflowPluginLoader::deferLoad();

        WorkflowTriggerRegistry::clear();

        $this->assertSame([], WorkflowTriggerRegistry::getAllTriggers());
    }

    public function testWithoutDeferNothingIsLoaded(): void
    {
        $this->assertSame([], WorkflowTriggerRegistry::getAllTriggers());
    }

    /**
     * @return array<string, mixed>
     */
    private function rawTriggers(): array
    {
        return (new ReflectionProperty(WorkflowTriggerRegistry::class, 'triggers'))->getValue();
    }

    private function clearRegistries(): void
    {
        // Loading first settles any deferred load left by an earlier application bootstrap.
        WorkflowPluginLoader::ensureLoaded();
        WorkflowTriggerRegistry::clear();
        WorkflowActionRegistry::clear();
        WorkflowConditionRegistry::clear();
        WorkflowEntityRegistry::clear();
        WorkflowApproverResolverRegistry::clear();
    }
}
