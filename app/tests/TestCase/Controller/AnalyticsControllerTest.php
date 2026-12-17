<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Test\TestCase\Support\HttpIntegrationTestCase;
use Cake\Cache\Cache;
use Cake\I18n\Date;
use Cake\I18n\DateTime;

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

    public function testRosterIncludesTheExpiryDayButNotTomorrowsAssignments(): void
    {
        $this->makeWarrantRoleCurrent();
        $day = Date::today();
        $member = self::TEST_MEMBER_AGATHA_ID;
        $this->getTableLocator()->get('Members')->updateAll(
            ['membership_expires_on' => $day, 'email_address' => 'expiry-test@example.org'],
            ['id' => $member],
        );
        $url = '/analytics/permissions-warrants-roster?hide=1&validOn=' . $day->format('Y-m-d');
        $this->get($url);
        $this->assertResponseOk();
        $this->assertResponseContains('expiry-test@example.org');

        $this->getTableLocator()->get('MemberRoles')->updateAll(
            ['start_on' => DateTime::tomorrow()],
            ['member_id' => $member],
        );
        $this->get($url);
        $this->assertResponseOk();
        $this->assertResponseNotContains('expiry-test@example.org');
    }

    public function testAnalyticsAccessAloneDoesNotRevealPrivateFieldsOrFilterByHiddenDates(): void
    {
        $this->makeWarrantRoleCurrent();
        $this->getTableLocator()->get('PermissionPolicies')->deleteAll(['policy_method' => 'canViewPii']);
        Cache::clearGroup('security');
        $this->getTableLocator()->get('Members')->updateAll([
            'membership_number' => '9876543',
            'membership_expires_on' => Date::yesterday(),
            'email_address' => 'roster-test@example.org',
            'sca_name' => 'Roster Privacy Test',
        ], ['id' => self::TEST_MEMBER_AGATHA_ID]);
        $this->authenticateAsMember(self::TEST_MEMBER_EIRIK_ID);

        foreach (['roles-list', 'permissions-warrants-roster', 'permissions-warrants-roster?hide=1'] as $path) {
            $this->get('/analytics/' . $path);
            $this->assertResponseOk();
            $this->assertResponseContains('Roster Privacy Test');
            $this->assertResponseNotContains('roster-test@example.org');
            $this->assertResponseNotContains('9876543');
        }
    }

    private function makeWarrantRoleCurrent(): void
    {
        $this->getTableLocator()->get('MemberRoles')->updateAll(
            ['start_on' => DateTime::yesterday(), 'expires_on' => null],
            ['member_id' => self::TEST_MEMBER_AGATHA_ID],
        );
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
