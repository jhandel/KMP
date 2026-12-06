<?php
declare(strict_types=1);

namespace Reports\Services;

use App\KMP\TenantContext;
use Cake\Datasource\ConnectionManager;
use Cake\Routing\Router;
use Throwable;

/**
 * Absolute links to report pages for email. In a web request the request's host is used; in the hourly
 * generator, which runs outside a request, it is the kingdom's primary host from the platform database.
 * Paths are the module's fixed public URLs, so links build without a loaded route table.
 */
final class ReportLinks
{
    private ?string $origin;

    /**
     * @param string|null $origin Scheme and host, e.g. https://ansteorra.example.org; looked up when null.
     */
    public function __construct(?string $origin = null)
    {
        $this->origin = $origin !== null ? rtrim($origin, '/') : null;
    }

    /**
     * Where to file (or continue) the report for an obligation.
     */
    public function file(int $obligationId): string
    {
        return $this->origin() . Router::url('/reports/submissions/file/' . $obligationId);
    }

    /**
     * A submitted report.
     */
    public function view(int $submissionId): string
    {
        return $this->origin() . Router::url('/reports/submissions/view/' . $submissionId);
    }

    /**
     * Where the filer changes a catalog report.
     */
    public function fill(int $submissionId): string
    {
        return $this->origin() . Router::url('/reports/submissions/fill/' . $submissionId);
    }

    /**
     * The Reports list.
     */
    public function reports(): string
    {
        return $this->origin() . Router::url('/reports/submissions');
    }

    /**
     * Scheme and host for links.
     */
    public function origin(): string
    {
        if ($this->origin !== null) {
            return $this->origin;
        }
        if (Router::getRequest() !== null) {
            return $this->origin = rtrim(Router::fullBaseUrl(), '/');
        }
        $tenant = TenantContext::tryCurrent();
        if ($tenant !== null) {
            try {
                $row = ConnectionManager::get('platform')->execute(
                    "SELECT host FROM tenant_hosts WHERE tenant_id = :tenant AND status = 'active'
                        ORDER BY is_primary DESC, host ASC LIMIT 1",
                    ['tenant' => $tenant->id],
                )->fetch('assoc');
                if (is_array($row) && !empty($row['host'])) {
                    return $this->origin = 'https://' . $row['host'];
                }
            } catch (Throwable) {
                // No platform database here (tests, single-kingdom installs): use the configured base URL.
            }
        }

        return $this->origin = rtrim(Router::fullBaseUrl(), '/');
    }
}
