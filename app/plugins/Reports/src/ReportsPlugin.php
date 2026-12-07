<?php
declare(strict_types=1);

namespace Reports;

use App\Services\ActionItems\ActionItemCompletionFormRegistry;
use App\Services\ActionItems\ActionItemDelegationRegistry;
use App\Services\NavigationRegistry;
use Cake\Core\BasePlugin;
use Cake\Core\PluginApplicationInterface;
use Cake\Routing\RouteBuilder;
use Reports\Services\ReportsNavigationProvider;
use Reports\Services\ReportTodoCompletionProvider;
use Reports\Services\ReportTodoDelegationProvider;
use Reports\Services\ReportTodos;

/**
 * Reports module: report forms, schedules, obligations, submissions and their to-dos.
 *
 * Off for every kingdom until a platform admin switches it on (see `ModuleAvailability::DEFAULT_OFF`).
 */
class ReportsPlugin extends BasePlugin
{
    /**
     * @inheritDoc
     */
    public function bootstrap(PluginApplicationInterface $app): void
    {
        parent::bootstrap($app);

        NavigationRegistry::register(
            'reports',
            [],
            fn($user, $params) => ReportsNavigationProvider::getNavigationItems($user, $params),
        );
        ActionItemCompletionFormRegistry::register('Reports', new ReportTodoCompletionProvider());
        ActionItemDelegationRegistry::register(ReportTodos::ENTITY_TYPE, new ReportTodoDelegationProvider());
    }

    /**
     * @inheritDoc
     */
    public function routes(RouteBuilder $routes): void
    {
        $routes->plugin(
            'Reports',
            ['path' => '/reports'],
            function (RouteBuilder $builder): void {
                $builder->connect('/', ['controller' => 'Forms', 'action' => 'index']);
                $builder->fallbacks();
            },
        );

        parent::routes($routes);
    }
}
