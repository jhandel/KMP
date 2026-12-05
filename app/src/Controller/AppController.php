<?php
declare(strict_types=1);

/**
 * Base controller for KMP application.
 *
 * Provides shared functionality: request detection, navigation history,
 * plugin validation, view cell management, and Turbo/AJAX handling.
 *
 * @property \Authentication\Controller\Component\AuthenticationComponent $Authentication
 * @property \Authorization\Controller\Component\AuthorizationComponent $Authorization
 * @see \App\Services\ModuleTabs For module content on core pages
 */

namespace App\Controller;

use App\KMP\StaticHelpers;
use App\KMP\TenantContext;
use App\Model\Entity\Member;
use App\Services\ImpersonationService;
use App\Services\ModuleTabs;
use App\Services\RestoreStatusService;
use App\Services\Training\TrainingTenantGuard;
use App\Services\TurboConfig;
use Cake\Controller\Controller;
use Cake\Datasource\EntityInterface;
use Cake\Event\Event;
use Cake\Event\EventInterface;
use Cake\Event\EventManager;
use Cake\Http\Exception\NotFoundException;
use Cake\Http\Response;
use Closure;
use Psr\Http\Message\UriInterface;

class AppController extends Controller
{
    use TurboResponseTrait;

    /** @var string Event for plugin view cell registration */
    public const VIEW_PLUGIN_EVENT = 'KMP.plugins.callForViewCells';

    /** @var string Event for plugin view data enhancement */
    public const VIEW_DATA_EVENT = 'KMP.plugins.callForViewData';

    /** @var int Shared default page size for mobile actionable queues. */
    public const MOBILE_QUEUE_DEFAULT_PER_PAGE = 25;

    /** @var int Shared maximum page size for mobile actionable queues. */
    public const MOBILE_QUEUE_MAX_PER_PAGE = 50;

    /**
     * Builds the module content the current page declared through {@see self::showModuleTabs()}.
     *
     * @var \Closure(\App\Model\Entity\Member|null): array<string, list<array<string, mixed>>>|null
     */
    private ?Closure $moduleTabsFactory = null;

    /**
     * Whether an intentionally fragment-style response still needs plugin view cells.
     *
     * @var bool
     */
    protected bool $pluginViewCellsEnabledForFragment = false;

    /**
     * @var bool Whether current request is for CSV export (.csv extension)
     */
    protected bool $isCsvRequest = false;

    /**
     * Check if current request is for CSV export.
     *
     * @return bool
     */
    public function isCsvRequest(): bool
    {
        return $this->isCsvRequest;
    }

    /**
     * Build shared pagination values for mobile actionable queues.
     *
     * @param int $total Total actionable records
     * @return array<string, int|bool>
     */
    protected function mobileQueuePagination(int $total): array
    {
        $page = max(1, (int)$this->request->getQuery('page', 1));
        $perPage = min(
            self::MOBILE_QUEUE_MAX_PER_PAGE,
            max(1, (int)$this->request->getQuery('per_page', self::MOBILE_QUEUE_DEFAULT_PER_PAGE)),
        );
        $pageCount = (int)max(1, ceil($total / $perPage));
        $page = min($page, $pageCount);

        return [
            'page' => $page,
            'perPage' => $perPage,
            'total' => $total,
            'pageCount' => $pageCount,
            'hasNextPage' => $page < $pageCount,
            'offset' => ($page - 1) * $perPage,
        ];
    }

    /**
     * Remove internal pagination values before sending the mobile JSON payload.
     *
     * @param array<string, int|bool> $pagination Pagination data
     * @return array<string, int|bool>
     */
    protected function mobileQueuePaginationPayload(array $pagination): array
    {
        unset($pagination['offset']);

        return $pagination;
    }

    /**
     * Pre-action filter for application-wide processing.
     *
     * Handles: plugin validation, navigation history,
     * view cell loading, and Turbo Frame detection.
     *
     * @param \Cake\Event\EventInterface $event The beforeFilter event
     * @return \Cake\Http\Response|null|void
     */
    public function beforeFilter(EventInterface $event)
    {
        $this->isCsvRequest = $this->request->is('csv');
        $this->set('isCsvRequest', $this->isCsvRequest);

        // The single gate for module and plugin routes: stop before the action when it is off.
        $plugin = $this->request->getParam('plugin');
        if ($plugin != null && StaticHelpers::pluginEnabled($plugin) == false) {
            $response = $this->rejectDisabledPlugin((string)$plugin) ?? $this->getResponse();
            $event->setResult($response);
            $event->stopPropagation();

            return $response;
        }

        parent::beforeFilter($event);

        $lockResponse = $this->enforceRestoreLock($event);
        if ($lockResponse !== null) {
            return $lockResponse;
        }

        // Extract URL parameters
        $params = [
            'controller' => $this->request->getParam('controller'),
            'action' => $this->request->getParam('action'),
            'plugin' => $this->request->getParam('plugin'),
            'prefix' => $this->request->getParam('prefix'),
            $this->request->getParam('pass'),
        ];

        $currentUrl = $this->request->getRequestTarget();
        $this->set('currentUrl', $currentUrl);

        // Identity changes require a fresh session.
        $session = $this->getRequest()->getSession();

        // Exclude login/logout from history
        if ($params['controller'] == 'Members') {
            if ($params['action'] == 'logout') {
                $session->destroy();
            }
            if ($params['action'] == 'login') {
                $config = $this->getRequest()->getFlash()->getConfig();
                $flash = $session->read('Flash.' . $config['key']);
                $session->destroy();
                $session->write('Flash.' . $config['key'], $flash);
            }
        }
        $isFragmentRequest = $this->isFragmentRequest();

        $impersonationService = new ImpersonationService();
        $impersonationState = $impersonationService->getState($session);

        if ($isFragmentRequest) {
            $session->close();
        }

        // Turbo Frame handling
        if ($this->request->getHeader('Turbo-Frame')) {
            $this->viewBuilder()->setLayout('turbo_frame');
            $this->set('isTurboFrame', true);
            $this->set('turboFrameId', $this->request->getHeader('Turbo-Frame')[0]);
        } else {
            $this->set('isTurboFrame', false);
        }

        // Set view context variables
        $this->set('user', $this->request->getAttribute('identity'));
        $this->set('impersonationState', $impersonationState);
        $currentTenant = TenantContext::tryCurrent();
        $this->set(
            'trainingEnvironment',
            $currentTenant !== null && TrainingTenantGuard::isTrainingTenant($currentTenant),
        );

        $recordId = $this->request->getParam('pass');
        if (is_array($recordId) && count($recordId) > 0) {
            $recordId = $recordId[0];
        } elseif (is_array($recordId) && count($recordId) == 0) {
            $recordId = -1;
        } elseif (is_array($recordId)) {
            foreach ($recordId as $value) {
                $recordId .= $value . ', ';
            }
        }
        $this->set('recordId', $recordId);

        $recordModel = $params['controller'];
        if ($params['plugin'] != null) {
            $recordModel = $params['plugin'] . '.' . $recordModel;
        }
        $this->set('recordModel', $recordModel);

        // Dispatch view data event for plugins
        $event = new Event(static::VIEW_DATA_EVENT, $this, ['url' => $params]);
        EventManager::instance()->dispatch($event);
    }

    /**
     * Redirect/block requests while a restore lock is active.
     */
    private function enforceRestoreLock(EventInterface $event): ?Response
    {
        $restoreStatusService = new RestoreStatusService();
        if (!$restoreStatusService->isLocked()) {
            return null;
        }

        $controller = strtolower((string)$this->request->getParam('controller'));
        $action = strtolower((string)$this->request->getParam('action'));
        if ($this->isRestoreLockBypassRoute($controller, $action)) {
            return null;
        }

        $status = $restoreStatusService->getStatus();
        $message = (string)($status['message'] ?? 'A restore is currently running. Please try again shortly.');

        if ($this->request->is('ajax') || $this->request->accepts('application/json') || $this->request->is('json')) {
            $response = $this->response
                ->withType('application/json')
                ->withStatus(423)
                ->withStringBody((string)json_encode([
                    'status' => 'locked',
                    'message' => $message,
                    'restore' => $status,
                ]));
            $event->stopPropagation();
            $event->setResult($response);

            return $response;
        }

        $this->Flash->warning($message);
        $response = $this->redirect(['controller' => 'Backups', 'action' => 'index']);
        $event->stopPropagation();
        $event->setResult($response);

        return $response;
    }

    /**
     * Check if restore lock bypass route.
     *
     * @param string $controller
     * @param string $action
     * @return bool
     */
    private function isRestoreLockBypassRoute(string $controller, string $action): bool
    {
        if ($controller === 'backups' && in_array($action, ['index', 'status', 'restore'], true)) {
            return true;
        }

        if ($controller === 'health' && $action === 'index') {
            return true;
        }

        if ($controller === 'members' && in_array($action, ['login', 'logout'], true)) {
            return true;
        }

        if ($controller === 'sessions' && $action === 'keepalive') {
            return true;
        }

        return false;
    }

    /**
     * Load shared components: Authentication, Authorization, Flash.
     *
     * @return void
     */
    public function initialize(): void
    {
        parent::initialize();
        $this->loadComponent('Authentication.Authentication');
        $this->loadComponent('Authorization.Authorization');
        $this->loadComponent('Flash');
    }

    /**
     * Authorize the current URL/action via Authorization component.
     *
     * @return void
     * @throws \Authorization\Exception\ForbiddenException When authorization fails
     */
    protected function authorizeCurrentUrl()
    {
        // Build authorization context from current request parameters
        $params = [
            'controller' => $this->request->getParam('controller'),
            'action' => $this->request->getParam('action'),
            'plugin' => $this->request->getParam('plugin'),
            'prefix' => $this->request->getParam('prefix'),
            $this->request->getParam('pass'), // Additional URL parameters
        ];

        // Perform authorization check via Authorization component
        $this->Authorization->authorize($params);
    }

    /**
     * Finalize view-only data after the action has run.
     *
     * Deferring view cells prevents redirect-only requests from executing badge callbacks.
     *
     * @param \Cake\Event\EventInterface<\Cake\Controller\Controller> $event Event.
     * @return \Cake\Http\Response|null|void
     */
    public function beforeRender(EventInterface $event)
    {
        parent::beforeRender($event);

        if (
            TurboConfig::enabled() && !TurboConfig::boundary($this->request)
            && $this->request->is(['post', 'put', 'patch', 'delete'])
            && $this->response->getStatusCode() === 200
            && $this->response->getType() === 'text/html'
        ) {
            foreach ($this->viewBuilder()->getVars() as $value) {
                if ($value instanceof EntityInterface && $value->hasErrors()) {
                    $this->response = $this->response->withStatus(422);
                    break;
                }
            }
        }

        if ($this->viewBuilder()->hasVar('pluginViewCells')) {
            return;
        }

        // Only pages that declared module content pay for composing it; the mobile layout adds
        // its menu. Non-member identities (for example service principals) get neither.
        $cells = [];
        if (!$this->isFragmentRequest() || $this->pluginViewCellsEnabledForFragment) {
            $currentUser = $this->request->getAttribute('identity');
            $viewer = $currentUser instanceof Member ? $currentUser : null;
            if ($this->moduleTabsFactory !== null) {
                $cells = ($this->moduleTabsFactory)($viewer);
            }
            if ($this->viewBuilder()->getLayout() === 'mobile_app') {
                $cells += ModuleTabs::mobileMenu($viewer);
            }
        }

        $this->set('pluginViewCells', $cells);
    }

    /**
     * Declare the module content this page shows, built from the record the action already loaded.
     *
     * Example: `$this->showModuleTabs(fn(?Member $viewer) => ModuleTabs::forMember($member, $viewer));`
     * The factory runs at render time, and not at all for fragment responses that skip it.
     *
     * @param callable(\App\Model\Entity\Member|null): array<string, list<array<string, mixed>>> $factory Builder.
     * @return void
     */
    protected function showModuleTabs(callable $factory): void
    {
        $this->moduleTabsFactory = $factory(...);
    }

    /**
     * Refuse a request for a module or plugin that is switched off for this kingdom.
     *
     * API and JSON callers get a 404; browsers are sent somewhere useful with an explanation.
     *
     * @param string $plugin Module or plugin name from the route
     * @return \Cake\Http\Response|null
     */
    private function rejectDisabledPlugin(string $plugin): ?Response
    {
        $prefix = (string)$this->request->getParam('prefix');
        if (str_starts_with($prefix, 'Api') || $this->request->is('json')) {
            throw new NotFoundException(__('This feature is not available.'));
        }

        // Nothing module-owned is reached, so there is no resource left to authorize.
        $this->Authorization->skipAuthorization();
        $this->Flash->error(__('{0} is not enabled for this kingdom.', $plugin));
        $currentUser = $this->request->getAttribute('identity');
        if ($currentUser != null) {
            return $this->redirect([
                'plugin' => null,
                'controller' => 'Members',
                'action' => 'view',
                $currentUser->id,
            ]);
        }

        return $this->redirect(['plugin' => null, 'controller' => 'Members', 'action' => 'login']);
    }

    /** Successful HTML mutations follow with GET while preserving native boundary contracts. */
    public function redirect(UriInterface|array|string $url, int $status = 302): ?Response
    {
        if (
            $status === 302 && TurboConfig::enabled() && !TurboConfig::boundary($this->request)
            && $this->request->is(['post', 'put', 'patch', 'delete'])
        ) {
            $status = 303;
        }

        return parent::redirect($url, $status);
    }

    /**
     * Include declared module content in an AJAX or other fragment response.
     *
     * @return void
     */
    protected function enablePluginViewCellsForFragment(): void
    {
        $this->pluginViewCellsEnabledForFragment = true;
    }

    /**
     * Switch between mobile and desktop view modes.
     *
     * Stores preference in session and redirects to appropriate interface.
     * Mobile redirects to viewMobileCard, desktop to profile.
     *
     * @return \Cake\Http\Response Redirect response
     */
    public function switchView()
    {
        // Skip authorization check - view switching should be available to all authenticated users
        $this->Authorization->skipAuthorization();

        $mode = $this->request->getQuery('mode', 'desktop');

        // Validate mode parameter
        if (!in_array($mode, ['mobile', 'desktop'])) {
            $mode = 'desktop';
        }

        // Store preference in session
        $session = $this->request->getSession();
        $session->write('viewMode', $mode);

        // Get current user identity
        $currentUser = $this->request->getAttribute('identity');

        if (!$currentUser) {
            $this->Flash->error(__('Please sign in to use {0} view.', $mode));

            return $this->redirect(['controller' => 'Members', 'action' => 'login', 'plugin' => null]);
        }

        if ($mode === 'mobile') {
            $this->Flash->success(__('Switched to {0} view.', $mode));

            return $this->redirect([
                'controller' => 'Members',
                'action' => 'viewMobileCard',
                'plugin' => null,
            ]);
        }

        $this->Flash->success(__('Switched to {0} view.', $mode));

        // Redirect to desktop profile view
        return $this->redirect([
            'controller' => 'Members',
            'action' => 'profile',
            'plugin' => null,
        ]);
    }

    /**
     * Fragment requests render into existing pages and should not build app chrome.
     *
     * @return bool
     */
    private function isFragmentRequest(): bool
    {
        $screenRefresh = $this->request->is('get')
            && $this->request->getHeaderLine('X-KMP-UI-Refresh') === 'screen'
            && str_contains($this->request->getHeaderLine('Accept'), 'text/html');
        $isAjax = (!$screenRefresh && $this->request->is('ajax'))
            || $this->request->is('json') || $this->request->is('xml') || $this->request->is('csv');
        $turboRequest = $this->request->getHeader('Turbo-Frame') != null;
        $acceptHeader = $this->request->getHeaderLine('Accept');
        // Turbo retains stream preference on the GET following a form redirect.
        // Its HTML destination is a document and still needs plugin tabs/chrome.
        $turboStreamRequest = str_contains($acceptHeader, 'text/vnd.turbo-stream.html')
            && (!$this->request->is('get') || !str_contains($acceptHeader, 'text/html'));
        $controllerName = (string)$this->request->getParam('controller');
        $actionName = (string)$this->request->getParam('action');
        $gridDataRequest = str_ends_with($actionName, 'GridData') || str_ends_with($actionName, 'gridData');
        $assetRequest = $controllerName === 'AppSettings' && $actionName === 'asset';

        return $isAjax || $turboRequest || $turboStreamRequest || $gridDataRequest || $assetRequest;
    }

    /** Resolve shared tenant branding for the online and cached mobile templates. */
    protected function appSettingImageDataUri(string $settingName): ?string
    {
        $appSettings = $this->fetchTable('AppSettings');
        $payload = $appSettings->getAssetPayload($settingName);
        if ($payload !== null) {
            return sprintf('data:%s;base64,%s', (string)$payload['mime'], (string)$payload['data']);
        }

        $value = StaticHelpers::getAppSetting($settingName);
        if (!is_string($value) || $value === '' || str_starts_with($value, '/')) {
            return null;
        }

        $basePath = realpath(WWW_ROOT . 'img');
        $path = realpath(WWW_ROOT . 'img' . DS . $value);
        if ($basePath === false || $path === false || !is_file($path) || !str_starts_with($path, $basePath . DS)) {
            return null;
        }

        $contents = file_get_contents($path);
        if ($contents === false) {
            return null;
        }

        $mime = getimagesize($path);
        $mimeType = is_array($mime) && isset($mime['mime']) ? (string)$mime['mime'] : 'image/png';

        return sprintf('data:%s;base64,%s', $mimeType, base64_encode($contents));
    }
}
