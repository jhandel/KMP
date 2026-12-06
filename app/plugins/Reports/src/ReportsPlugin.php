<?php
declare(strict_types=1);

namespace Reports;

use App\Services\NavigationRegistry;
use Cake\Core\BasePlugin;
use Cake\Core\PluginApplicationInterface;
use Cake\Routing\RouteBuilder;
use Reports\Services\ReportsNavigationProvider;

/**
 * Reports module: report forms, and later schedules, obligations and submissions.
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
