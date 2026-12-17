<?php
declare(strict_types=1);

use Cake\Core\Configure;

// phpcs:disable Generic.Files.LineLength.TooLong

/**
 * Platform pages share the dashboard shell without loading a tenant's settings or navigation.
 *
 * @var \App\View\AppView $this
 * @var array<string, mixed>|null $platformAdmin
 */
$controller = (string)$this->request->getParam('controller');
$action = (string)$this->request->getParam('action');
$brand = (string)Configure::read('KMP.ShortSiteTitle', 'KMP');
$navigation = [
    __('Management') => [
        ['Dashboard', 'index', 'layout-dashboard', __('Overview')],
        ['Tenants', 'index', 'building-community', __('Tenants')],
        ['ReportTemplates', 'index', 'clipboard', __('Report templates')],
    ],
    __('Operations') => [
        ['Operations', 'jobs', 'list-check', __('Jobs')],
        ['Operations', 'schedules', 'calendar', __('Schedules')],
        ['Operations', 'backups', 'database', __('Backups')],
        ['Operations', 'health', 'activity', __('Health')],
    ],
];
?>
<!doctype html>
<html lang="en">
<head>
    <?= $this->Html->charset() ?>
    <meta name="turbo-visit-control" content="reload">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="kmp-short-site-title" content="<?= h($brand) ?>">
    <title><?= h($this->fetch('title') ?: __('Platform Admin')) ?> · <?= h($brand) ?></title>
    <?= $this->Html->meta('csrf-token', $this->request->getAttribute('csrfToken')) ?>
    <?= $this->Vite->css('app') ?>
    <?= $this->element('offline_session') ?>
</head>
<body class="platform-admin" data-turbo="false">
    <a class="visually-hidden-focusable position-absolute z-3 bg-body p-2" href="#main-content"><?= __('Skip to main content') ?></a>
    <header class="navbar navbar-dark bg-dark p-0 shadow-sm">
        <a class="navbar-brand px-2 px-sm-3 me-0 d-flex align-items-center gap-2" href="<?= $this->Url->build(['prefix' => 'PlatformAdmin', 'controller' => 'Dashboard', 'action' => 'index']) ?>">
            <?= $this->Icon->render('shield-check', ['class' => 'fs-4']) ?>
            <span><span class="d-none d-sm-inline"><?= h($brand) ?> </span><span class="fw-normal"><?= __('Platform Admin') ?></span></span>
        </a>
        <?php if ($platformAdmin) : ?>
            <div class="ms-auto d-flex align-items-center gap-2 px-2">
                <span class="text-light d-none d-sm-inline"><?= h($platformAdmin['email'] ?? '') ?></span>
                <?= $this->Form->postButton(__('Logout'), ['prefix' => 'PlatformAdmin', 'controller' => 'Auth', 'action' => 'logout'], ['class' => 'btn btn-sm btn-outline-light', 'form' => ['class' => 'd-inline', 'data-turbo' => 'false']]) ?>
                <button class="btn btn-sm btn-outline-secondary d-md-none" type="button" data-bs-toggle="collapse"
                    data-bs-target="#platform-menu" aria-controls="platform-menu" aria-expanded="false" aria-label="<?= __('Toggle navigation') ?>">
                    <span class="navbar-toggler-icon" aria-hidden="true"></span>
                </button>
            </div>
        <?php endif; ?>
    </header>
    <div class="container-fluid">
        <div class="row">
            <?php if ($platformAdmin) : ?>
                <nav id="platform-menu" aria-label="<?= __('Platform admin navigation') ?>" class="col-md-3 col-xl-2 sidebar bg-light collapse d-md-block">
                    <?php foreach ($navigation as $group => $items) : ?>
                        <div class="sidebar-heading fw-semibold text-body-secondary px-2 mt-4 mb-2"><?= h($group) ?></div>
                        <ul class="nav flex-column gap-1 mb-3">
                            <?php foreach ($items as [$section, $page, $icon, $label]) : ?>
                                <?php
                                $active = $controller === $section && ($section !== 'Operations' || $page === $action || ($page === 'jobs' && $action === 'job'));
                                $url = ['prefix' => 'PlatformAdmin', 'controller' => $section, 'action' => $page];
                                ?>
                                <li class="nav-item">
                                    <a href="<?= $this->Url->build($url) ?>" class="nav-link rounded d-flex gap-2 align-items-center px-2<?= $active ? ' active bg-primary-subtle fw-semibold' : '' ?>"<?= $active ? ' aria-current="page"' : '' ?>>
                                        <?= $this->Icon->render($icon, ['class' => 'fs-5']) ?><span><?= h($label) ?></span>
                                    </a>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endforeach; ?>
                </nav>
            <?php endif; ?>
            <main id="main-content" class="<?= $platformAdmin ? 'col-md-9 col-xl-10 px-md-4' : 'col-12' ?> py-4" tabindex="-1">
                <div id="flash-messages"><?= $this->Flash->render() ?></div>
                <?= $this->fetch('content') ?>
            </main>
        </div>
    </div>
    <?= $this->Vite->script('controllers') ?>
    <?= $this->Vite->script('index') ?>
</body>
</html>
