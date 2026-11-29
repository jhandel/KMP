<?php
declare(strict_types=1);

namespace App\Services\WorkflowEngine;

use Cake\Event\EventInterface;
use Cake\Event\EventListenerInterface;
use Cake\Event\EventManager;
use Cake\Log\Log;
use Closure;
use Throwable;
use WeakMap;

/**
 * Dispatches trigger events to find and start matching workflows.
 *
 * Supports two dispatch patterns:
 *  1. Explicit: call `dispatch()` directly from service/controller code.
 *  2. Event-driven: call `attachToEventManager()` during bootstrap, then fire
 *     CakePHP events with subject 'Workflow.trigger' and data keys
 *     'eventName', 'eventData', 'triggeredBy'.
 *
 * The explicit pattern is preferred for clarity and testability.
 * Event-driven dispatch is useful for decoupling plugins that don't want
 * a direct dependency on TriggerDispatcher.
 */
class TriggerDispatcher implements EventListenerInterface
{
    private const WORKFLOW_EVENT = 'Workflow.trigger';

    /**
     * Listener installed per event manager, so re-attaching replaces it instead of stacking.
     *
     * @var \WeakMap<\Cake\Event\EventManager, self|\Closure>|null
     */
    private static ?WeakMap $attachedListeners = null;

    private WorkflowEngineInterface $engine;

    /**
     * Constructor.
     *
     * @param \App\Services\WorkflowEngine\WorkflowEngineInterface $engine Workflow engine
     */
    public function __construct(WorkflowEngineInterface $engine)
    {
        $this->engine = $engine;
    }

    /**
     * Return the engine backing this dispatcher for follow-up workflow operations.
     *
     * @return \App\Services\WorkflowEngine\WorkflowEngineInterface
     */
    public function getEngine(): WorkflowEngineInterface
    {
        return $this->engine;
    }

    /**
     * Register this dispatcher as a CakePHP event listener.
     *
     * Call during Application::bootstrap() or plugin bootstrap to enable
     * automatic workflow dispatch from CakePHP events:
     *
     *   $triggerDispatcher->attachToEventManager();
     *
     * Then fire events anywhere:
     *   EventManager::instance()->dispatch(new Event('Workflow.trigger', $this, [
     *       'eventName' => 'Officers.HireRequested',
     *       'eventData' => ['officerId' => 42],
     *       'triggeredBy' => $memberId,
     *   ]));
     */
    public function attachToEventManager(?EventManager $eventManager = null): void
    {
        $manager = $eventManager ?? EventManager::instance();
        self::detach($manager);
        $manager->on($this);
        self::$attachedListeners[$manager] = $this;
    }

    /**
     * Listen for workflow trigger events without building the dispatcher or its engine.
     *
     * The resolver runs when the first trigger event fires, so requests that never touch a
     * workflow do not pay for the engine's dependency graph.
     *
     * @param callable():self $resolver Returns the dispatcher, typically from the container.
     * @param \Cake\Event\EventManager|null $eventManager Event manager; the global one by default.
     * @return void
     */
    public static function attachLazily(callable $resolver, ?EventManager $eventManager = null): void
    {
        $manager = $eventManager ?? EventManager::instance();
        self::detach($manager);
        $listener = static function (EventInterface $event) use ($resolver): void {
            $resolver()->handleWorkflowEvent($event);
        };
        $manager->on(self::WORKFLOW_EVENT, $listener);
        self::$attachedListeners[$manager] = $listener;
    }

    /**
     * Remove whichever listener a previous attach call installed.
     */
    private static function detach(EventManager $manager): void
    {
        self::$attachedListeners ??= new WeakMap();
        $listener = self::$attachedListeners[$manager] ?? null;
        if ($listener instanceof self) {
            $manager->off($listener);
        } elseif ($listener instanceof Closure) {
            $manager->off(self::WORKFLOW_EVENT, $listener);
        }
        unset(self::$attachedListeners[$manager]);
    }

    /**
     * CakePHP EventListenerInterface — events this listener handles.
     *
     * @return array<string, mixed>
     */
    public function implementedEvents(): array
    {
        return [
            self::WORKFLOW_EVENT => 'handleWorkflowEvent',
        ];
    }

    /**
     * Handle a CakePHP event by dispatching to the workflow engine.
     */
    public function handleWorkflowEvent(EventInterface $event): void
    {
        $data = (array)$event->getData();
        $eventName = $data['eventName'] ?? $event->getName();
        $eventData = $data['eventData'] ?? [];
        $triggeredBy = $data['triggeredBy'] ?? null;

        $this->dispatch($eventName, $eventData, $triggeredBy);
    }

    /**
     * Dispatch a trigger event to find and start matching workflows.
     *
     * @param string $eventName Event identifier (e.g., 'Officers.HireRequested')
     * @param array $eventData Data associated with the event
     * @param int|null $triggeredBy Member who triggered
     * @return array Array of ServiceResult from started workflows
     */
    public function dispatch(string $eventName, array $eventData = [], ?int $triggeredBy = null): array
    {
        try {
            return $this->engine->dispatchTrigger($eventName, $eventData, $triggeredBy);
        } catch (Throwable $e) {
            Log::error("TriggerDispatcher failed for {$eventName}: " . $e->getMessage());

            return [];
        }
    }
}
