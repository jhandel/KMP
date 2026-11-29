<?php
declare(strict_types=1);

namespace App\Test\TestCase\Services\WorkflowEngine;

use App\Services\WorkflowEngine\TriggerDispatcher;
use App\Services\WorkflowEngine\WorkflowEngineInterface;
use Cake\Event\Event;
use Cake\Event\EventManager;
use Cake\TestSuite\TestCase;

/**
 * The dispatcher, and with it the workflow engine, is only built when a trigger event fires.
 */
class TriggerDispatcherLazyAttachTest extends TestCase
{
    public function testResolverRunsOnlyWhenATriggerEventFires(): void
    {
        $manager = new EventManager();
        $engine = $this->createMock(WorkflowEngineInterface::class);
        $engine->expects($this->once())
            ->method('dispatchTrigger')
            ->with('Officers.HireRequested', ['officerId' => 42], 7)
            ->willReturn([]);
        $resolved = 0;

        TriggerDispatcher::attachLazily(function () use (&$resolved, $engine): TriggerDispatcher {
            $resolved++;

            return new TriggerDispatcher($engine);
        }, $manager);

        $this->assertSame(0, $resolved, 'Attaching must not build the dispatcher.');

        $manager->dispatch(new Event('Unrelated.event', $this));
        $this->assertSame(0, $resolved);

        $manager->dispatch(new Event('Workflow.trigger', $this, [
            'eventName' => 'Officers.HireRequested',
            'eventData' => ['officerId' => 42],
            'triggeredBy' => 7,
        ]));
        $this->assertSame(1, $resolved);
    }

    public function testReattachingReplacesThePreviousListener(): void
    {
        $manager = new EventManager();
        $first = $this->createMock(WorkflowEngineInterface::class);
        $first->expects($this->never())->method('dispatchTrigger');
        $second = $this->createMock(WorkflowEngineInterface::class);
        $second->expects($this->once())->method('dispatchTrigger')->willReturn([]);

        TriggerDispatcher::attachLazily(fn(): TriggerDispatcher => new TriggerDispatcher($first), $manager);
        TriggerDispatcher::attachLazily(fn(): TriggerDispatcher => new TriggerDispatcher($second), $manager);

        $manager->dispatch(new Event('Workflow.trigger', $this, ['eventName' => 'Core.ManualStart']));
    }

    public function testEagerAttachReplacesALazyListener(): void
    {
        $manager = new EventManager();
        $lazy = $this->createMock(WorkflowEngineInterface::class);
        $lazy->expects($this->never())->method('dispatchTrigger');
        $eager = $this->createMock(WorkflowEngineInterface::class);
        $eager->expects($this->once())->method('dispatchTrigger')->willReturn([]);

        TriggerDispatcher::attachLazily(fn(): TriggerDispatcher => new TriggerDispatcher($lazy), $manager);
        (new TriggerDispatcher($eager))->attachToEventManager($manager);

        $manager->dispatch(new Event('Workflow.trigger', $this, ['eventName' => 'Core.ManualStart']));
    }
}
