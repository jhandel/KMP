<?php
declare(strict_types=1);

// phpcs:disable Generic.Files.LineLength.TooLong

/**
 * @var list<array<string, mixed>> $metricHours
 * @var list<array<string, mixed>> $metricRoutes
 * @var array<string, mixed> $metrics
 */
?>
<details class="card mb-3">
    <summary class="card-header fw-semibold"><?= __('Request details by route and hour') ?></summary>
    <p class="mx-3 mt-3"><?= __('Last 24 hours · {0} client errors · {1} server errors · {2} slow requests · {3} ms maximum', $metrics['error_count'] - $metrics['server_error_count'], $metrics['server_error_count'], $metrics['slow_request_count'], $metrics['duration_max_ms']) ?></p>
    <h2 class="h6 mx-3"><?= __('Top routes by errors and requests') ?></h2>
    <div class="table-responsive" role="region" tabindex="0" aria-label="<?= __('Traffic by route') ?>">
        <table class="table align-middle mb-0">
            <thead><tr><th scope="col"><?= __('Routed action') ?></th><th scope="col" class="text-end"><?= __('Requests') ?></th><th scope="col" class="text-end"><?= __('Errors') ?></th><th scope="col" class="text-end"><?= __('Server errors') ?></th><th scope="col" class="text-end"><?= __('Average') ?></th><th scope="col" class="text-end"><?= __('Maximum') ?></th></tr></thead>
            <tbody>
            <?php foreach ($metricRoutes as $route) : ?>
                <?php $routeRequests = max(1, (int)($route['request_count'] ?? 0)); ?>
                <tr>
                    <td class="fw-semibold"><?= h($route['route_name'] ?? '') ?></td>
                    <td class="text-end"><?= h(number_format((int)($route['request_count'] ?? 0))) ?></td>
                    <td class="text-end"><?= h(number_format((int)($route['error_count'] ?? 0))) ?></td>
                    <td class="text-end"><?= h(number_format((int)($route['server_error_count'] ?? 0))) ?></td>
                    <td class="text-end"><?= h((string)(int)round((int)($route['duration_total_ms'] ?? 0) / $routeRequests)) ?> ms</td>
                    <td class="text-end"><?= h((string)($route['duration_max_ms'] ?? 0)) ?> ms</td>
                </tr>
            <?php endforeach; ?>
            <?php if ($metricRoutes === []) : ?>
                <tr><td colspan="6" class="text-body-secondary"><?= __('No routed tenant traffic was recorded during this window.') ?></td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
    <h2 class="h6 mt-3 mx-3"><?= __('Hourly traffic') ?></h2>
    <div class="table-responsive" role="region" tabindex="0" aria-label="<?= __('Hourly traffic') ?>">
        <table class="table align-middle mb-0">
            <caption class="visually-hidden"><?= __('Hourly tenant request, error, and average response totals') ?></caption>
            <thead><tr><th scope="col"><?= __('Hour (UTC)') ?></th><th scope="col" class="text-end"><?= __('Requests') ?></th><th scope="col" class="text-end"><?= __('Errors') ?></th><th scope="col" class="text-end"><?= __('Server errors') ?></th><th scope="col" class="text-end"><?= __('Average') ?></th></tr></thead>
            <tbody>
            <?php foreach ($metricHours as $hour) : ?>
                <?php $hourRequests = max(1, (int)($hour['request_count'] ?? 0)); ?>
                <tr>
                    <td><?= h($hour['metric_hour'] ?? '') ?></td>
                    <td class="text-end"><?= h(number_format((int)($hour['request_count'] ?? 0))) ?></td>
                    <td class="text-end"><?= h(number_format((int)($hour['error_count'] ?? 0))) ?></td>
                    <td class="text-end"><?= h(number_format((int)($hour['server_error_count'] ?? 0))) ?></td>
                    <td class="text-end"><?= h((string)(int)round((int)($hour['duration_total_ms'] ?? 0) / $hourRequests)) ?> ms</td>
                </tr>
            <?php endforeach; ?>
            <?php if ($metricHours === []) : ?>
                <tr><td colspan="5" class="text-body-secondary"><?= __('No hourly traffic aggregates are available.') ?></td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</details>
