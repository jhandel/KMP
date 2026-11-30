<?php
declare(strict_types=1);

namespace GitHubIssueSubmitter;

use Cake\Console\CommandCollection;
use Cake\Core\BasePlugin;
use Cake\Core\ContainerInterface;
use Cake\Http\MiddlewareQueue;
use Cake\Routing\RouteBuilder;

/**
 * GitHubIssueSubmitter Plugin - Anonymous Feedback Collection and GitHub Integration
 *
 * Provides anonymous feedback collection through direct GitHub issue creation.
 * Users can submit bug reports, feature requests, and feedback without authentication.
 *
 * Its default settings are created per tenant by App\Services\TenantDefaultSettingsInitializer.
 *
 * @package GitHubIssueSubmitter
 * @since 1.0.0
 * @see https://github.com/Ansteorra/KMP/blob/main/docs/5.4-github-issue-submitter-plugin.md Full documentation
 */
class GitHubIssueSubmitterPlugin extends BasePlugin
{
    protected bool $bootstrapEnabled = false;

    /**
     * Add routes for the plugin.
     *
     * Configures routing with base path `/git-hub-issue-submitter` for feedback
     * submission endpoints. Uses fallback routes for standard CakePHP conventions.
     *
     * @param \Cake\Routing\RouteBuilder $routes The route builder to update.
     * @return void
     */
    public function routes(RouteBuilder $routes): void
    {
        $routes->plugin(
            'GitHubIssueSubmitter',
            ['path' => '/git-hub-issue-submitter'],
            function (RouteBuilder $builder): void {
                // Add custom routes here

                $builder->fallbacks();
            },
        );
        parent::routes($routes);
    }

    /**
     * Add middleware for the plugin.
     *
     * @param \Cake\Http\MiddlewareQueue $middlewareQueue The middleware queue to update.
     * @return \Cake\Http\MiddlewareQueue
     */
    public function middleware(MiddlewareQueue $middlewareQueue): MiddlewareQueue
    {
        // Add your middlewares here

        return $middlewareQueue;
    }

    /**
     * Add commands for the plugin.
     *
     * @param \Cake\Console\CommandCollection $commands The command collection to update.
     * @return \Cake\Console\CommandCollection
     */
    public function console(CommandCollection $commands): CommandCollection
    {
        // Add your commands here

        $commands = parent::console($commands);

        return $commands;
    }

    /**
     * Register application container services.
     *
     * @param \Cake\Core\ContainerInterface $container The Container to update.
     * @return void
     * @link https://book.cakephp.org/4/en/development/dependency-injection.html#dependency-injection
     */
    public function services(ContainerInterface $container): void
    {
        // Add your services here
    }
}
