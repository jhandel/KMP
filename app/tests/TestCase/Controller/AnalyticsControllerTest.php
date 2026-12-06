<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Test\TestCase\Support\HttpIntegrationTestCase;

/**
 * The statistics pages that moved from Reports to Analytics.
 */
class AnalyticsControllerTest extends HttpIntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->authenticateAsSuperUser();
    }

    public function testRolesListRendersAtAnalyticsUrl(): void
    {
        $this->get('/analytics/roles-list');

        $this->assertResponseOk();
        $this->assertResponseContains('Role Assignments');
    }

    public function testPermissionsWarrantsRosterRendersAtAnalyticsUrl(): void
    {
        $this->get('/analytics/permissions-warrants-roster');

        $this->assertResponseOk();
    }

    public function testOfficersRosterRendersAtAnalyticsUrl(): void
    {
        $this->get('/officers/analytics/department-officers-roster');

        $this->assertResponseOk();
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function oldReportUrls(): array
    {
        return [
            'core dashed' => ['/reports/roles-list', '/analytics/roles-list'],
            'core camel case' => ['/reports/PermissionsWarrantsRoster', '/analytics/permissions-warrants-roster'],
            'activities' => ['/activities/reports/authorizations', '/activities/analytics/authorizations'],
            'officers' => [
                '/officers/reports/departmentOfficersRoster',
                '/officers/analytics/department-officers-roster',
            ],
        ];
    }

    /**
     * @dataProvider oldReportUrls
     */
    public function testOldReportUrlRedirectsPermanently(string $oldUrl, string $newUrl): void
    {
        $this->get($oldUrl);

        $this->assertResponseCode(301);
        $this->assertHeader('Location', 'http://localhost' . $newUrl);
    }

    public function testOldReportUrlKeepsItsFilters(): void
    {
        $this->get('/reports/roles-list?validOn=2026-07-24');

        $this->assertResponseCode(301);
        $this->assertHeader('Location', 'http://localhost/analytics/roles-list?validOn=2026-07-24');
    }
}
