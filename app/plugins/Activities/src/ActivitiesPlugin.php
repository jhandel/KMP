<?php
declare(strict_types=1);

namespace Activities;

use Activities\Services\ActivitiesApprovalContextRenderer;
use Activities\Services\ActivitiesNavigationProvider;
use Activities\Services\ActivitiesViewCellProvider;
use Activities\Services\ActivitiesWorkflowActions;
use Activities\Services\ActivitiesWorkflowConditions;
use Activities\Services\AuthorizationManagerInterface;
use Activities\Services\DefaultAuthorizationManager;
use App\KMP\KMPApiPluginInterface;
use App\KMP\KMPPluginInterface;
use App\Services\ActiveWindowManager\ActiveWindowManagerInterface;
use App\Services\ApprovalContext\ApprovalContextRendererRegistry;
use App\Services\NavigationRegistry;
use App\Services\ViewCellRegistry;
use App\Services\WorkflowEngine\TriggerDispatcher;
use Cake\Console\CommandCollection;
use Cake\Core\BasePlugin;
use Cake\Core\ContainerInterface;
use Cake\Core\PluginApplicationInterface;
use Cake\Http\MiddlewareQueue;
use Cake\Routing\RouteBuilder;

/**
 * ActivitiesPlugin - Member Authorization and Participation Management System
 *
 * Core plugin managing member authorization workflows for activity-based participation.
 * Provides authorization lifecycle management, multi-level approval workflows, and
 * temporal access control integrated with KMP's RBAC system.
 *
 * **See comprehensive documentation**: [5.6.1-activities-plugin-architecture.md](../../docs/5.6.1-activities-plugin-architecture.md)
 *
 * @see \Activities\Services\AuthorizationManagerInterface Authorization business logic service
 * @see \Activities\Services\DefaultAuthorizationManager Default authorization implementation
 * @see \Activities\Services\ActivitiesNavigationProvider Dynamic navigation provider
 * @see \Activities\Services\ActivitiesViewCellProvider Context-sensitive UI components
 * @package Activities
 */
class ActivitiesPlugin extends BasePlugin implements KMPPluginInterface, KMPApiPluginInterface
{
    /**
     * Plugin Migration Order
     *
     * Configurable migration order (default: 0) for controlling initialization
     * sequence relative to other plugins. Set to 1 for base system behavior.
     *
     * @var int Plugin initialization order
     */
    protected int $_migrationOrder = 0;

    /**
     * Get Migration Order for Plugin Initialization
     *
     * Returns the migration order determining when this plugin initializes
     * relative to other plugins.
     *
     * @return int Migration order value
     */
    public function getMigrationOrder(): int
    {
        return $this->_migrationOrder;
    }

    /**
     * Plugin Constructor with Configuration Support
     *
     * Initializes the plugin with configuration options, particularly the
     * migration order which can be overridden through plugin configuration.
     *
     * Configuration Options:
     * - **migrationOrder**: Override default migration order (default: 0)
     *
     * @param array $config Plugin configuration options
     */
    public function __construct($config = [])
    {
        if (!isset($config['migrationOrder'])) {
            $config['migrationOrder'] = 0;
        }
        $this->_migrationOrder = $config['migrationOrder'];
    }

    /**
     * Bootstrap Plugin Configuration and Service Registration
     *
     * Initializes the plugin by registering services, event handlers, navigation,
     * view cells, and configuration management. Manages configuration versioning
     * with automatic updates and backward compatibility.
     *
     * Configuration Version Management:
     * - Tracks current version to detect migration requirements
     * - Initializes default settings on first run
     * - Cleans up deprecated settings
     * - Ensures consistent configuration across deployments
     *
     * See documentation: [5.6.1-activities-plugin-architecture.md](../../docs/5.6.1-activities-plugin-architecture.md#plugin-initialization)
     *
     * @param \Cake\Core\PluginApplicationInterface $app The host application
     * @return void
     */
    public function bootstrap(PluginApplicationInterface $app): void
    {
        // Register dynamic navigation provider with NavigationRegistry
        // Navigation items are generated based on user permissions and context
        NavigationRegistry::register(
            'Activities',
            [], // No static navigation items - all dynamic
            function ($user, $params) {
                return ActivitiesNavigationProvider::getNavigationItems($user, $params);
            },
        );

        // Register view cell provider for dashboard and page integration
        // View cells provide context-sensitive UI components throughout the system
        ViewCellRegistry::register(
            'Activities',
            [], // No static view cells - all dynamic
            function ($urlParams, $user) {
                return ActivitiesViewCellProvider::getViewCells($urlParams, $user);
            },
        );

        // Register approval context renderer for unified approvals UI
        ApprovalContextRendererRegistry::register(
            'Activities',
            new ActivitiesApprovalContextRenderer(),
        );
    }

    /**
     * Configure Plugin Routing
     *
     * Establishes URL routing for the Activities plugin under the `/activities` path.
     * Uses CakePHP's fallback routing for standard controller/action patterns.
     *
     * Route Examples:
     * - GET /activities → ActivitiesController::index()
     * - GET /activities/authorizations → AuthorizationsController::index()
     * - POST /activities/authorizations/request → AuthorizationsController::request()
     * - GET /activities/activity-groups → ActivityGroupsController::index()
     *
     * @param \Cake\Routing\RouteBuilder $routes The route builder for configuration
     * @return void
     */
    public function routes(RouteBuilder $routes): void
    {
        // Redirect old authorization approval queue to unified approvals
        $routes->scope('/', function (RouteBuilder $builder): void {
            $builder->redirect(
                '/activities/authorization-approvals/my-queue',
                '/approvals',
                ['status' => 302],
            );
            $builder->redirect(
                '/activities/authorization-approvals/my-queue/*',
                '/approvals',
                ['status' => 302],
            );
            $builder->redirect(
                '/activities/authorization-approvals/mobile-approve-authorizations',
                '/approvals',
                ['status' => 302],
            );
            $builder->redirect(
                '/activities/authorization-approvals/mobile-approve/*',
                '/approvals',
                ['status' => 302],
            );
            $builder->redirect(
                '/activities/authorization-approvals/mobile-deny/*',
                '/approvals',
                ['status' => 302],
            );
        });

        $routes->plugin(
            'Activities',
            ['path' => '/activities'],
            function (RouteBuilder $builder): void {
                // Custom routes can be added here for specific workflows
                // Currently using fallback routing for standard patterns

                $builder->fallbacks();
            },
        );
        parent::routes($routes);
    }

    /**
     * Register API routes for the Activities plugin.
     *
     * @param \Cake\Routing\RouteBuilder $builder API v1 route builder
     * @return void
     */
    public function registerApiRoutes(RouteBuilder $builder): void
    {
        $builder->connect('/activities/member-authorizations', [
            'controller' => 'Authorizations',
            'action' => 'memberAuthorizations',
            'plugin' => 'Activities',
            'prefix' => 'Api/V1',
        ]);
    }

    /**
     * Configure Plugin Middleware
     *
     * Extension point for plugin-specific middleware. Currently no custom middleware
     * is required. Potential applications include authorization checks, audit logging,
     * rate limiting, and additional validation layers.
     *
     * @param \Cake\Http\MiddlewareQueue $middlewareQueue The middleware queue to update
     * @return \Cake\Http\MiddlewareQueue Updated middleware queue
     */
    public function middleware(MiddlewareQueue $middlewareQueue): MiddlewareQueue
    {
        // Add plugin-specific middleware here when needed
        // Currently no custom middleware required

        return $middlewareQueue;
    }

    /**
     * Register Plugin Console Commands
     *
     * Extension point for CLI commands. Reserved for future administrative and
     * maintenance commands supporting cleanup, status updates, reporting, and
     * data migrations.
     *
     * Planned Commands:
     * - bin/cake activities cleanup_expired
     * - bin/cake activities status_report
     * - bin/cake activities migrate_data
     *
     * @param \Cake\Console\CommandCollection $commands The command collection to update
     * @return \Cake\Console\CommandCollection Updated command collection
     */
    public function console(CommandCollection $commands): CommandCollection
    {
        // Add plugin-specific CLI commands here when needed
        // Currently no custom commands implemented

        $commands = parent::console($commands);

        return $commands;
    }

    /**
     * Register Plugin Services with Dependency Injection Container
     *
     * Registers AuthorizationManagerInterface with its default implementation.
     * The service handles authorization lifecycle and business logic for all
     * authorization workflows.
     *
     * Service Details:
     * - Interface: Activities\Services\AuthorizationManagerInterface
     * - Implementation: Activities\Services\DefaultAuthorizationManager
     * - Dependency: App\Services\ActiveWindowManager\ActiveWindowManagerInterface
     * - Provides: Authorization request, approval, denial, and revocation workflows
     *
     * See documentation: [5.6.1-activities-plugin-architecture.md](../../docs/5.6.1-activities-plugin-architecture.md#service-registration)
     *
     * @param \Cake\Core\ContainerInterface $container The DI container to configure
     * @return void
     */
    public function services(ContainerInterface $container): void
    {
        // Register core authorization management service with dependency injection
        $container->add(
            AuthorizationManagerInterface::class,
            DefaultAuthorizationManager::class,
        )->addArguments([
            ActiveWindowManagerInterface::class,
            TriggerDispatcher::class,
        ]);

        // Register workflow actions for Activities plugin
        $container->add(ActivitiesWorkflowActions::class)
            ->addArgument(AuthorizationManagerInterface::class);

        // Register workflow conditions for Activities plugin
        $container->add(ActivitiesWorkflowConditions::class);

        // Register approval context renderer for Activities plugin
        $container->add(ActivitiesApprovalContextRenderer::class);
    }
}
