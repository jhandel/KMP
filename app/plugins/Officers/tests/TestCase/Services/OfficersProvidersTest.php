<?php
declare(strict_types=1);

namespace Officers\Test\TestCase\Services;

use App\Model\Entity\Member;
use App\Test\TestCase\BaseTestCase;
use Officers\Services\OfficersNavigationProvider;

class OfficersProvidersTest extends BaseTestCase
{
    private Member $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->skipIfPostgres();
        $membersTable = $this->getTableLocator()->get('Members');
        $this->user = $membersTable->get(self::ADMIN_MEMBER_ID);
    }

    // ── Navigation Provider ──────────────────────────────────────────

    public function testNavigationReturnsArray(): void
    {
        $items = OfficersNavigationProvider::getNavigationItems($this->user);
        $this->assertIsArray($items);
        $this->assertNotEmpty($items);
    }

    public function testNavigationItemsHaveRequiredKeys(): void
    {
        $items = OfficersNavigationProvider::getNavigationItems($this->user);
        foreach ($items as $item) {
            $this->assertArrayHasKey('type', $item);
            $this->assertArrayHasKey('label', $item);
            $this->assertArrayHasKey('order', $item);
            $this->assertArrayHasKey('url', $item);
            $this->assertArrayHasKey('icon', $item);
            $this->assertArrayHasKey('mergePath', $item);
        }
    }

    public function testNavigationContainsExpectedLabels(): void
    {
        $items = OfficersNavigationProvider::getNavigationItems($this->user);
        $labels = array_column($items, 'label');
        $this->assertContains('Departments', $labels);
        $this->assertContains('Offices', $labels);
        $this->assertContains('Dept. Officer Roster', $labels);
        $this->assertContains('New Officer Roster', $labels);
    }

    public function testNavigationUrlsReferenceOfficersPlugin(): void
    {
        $items = OfficersNavigationProvider::getNavigationItems($this->user);
        foreach ($items as $item) {
            $this->assertSame('Officers', $item['url']['plugin']);
        }
    }

    public function testNavigationItemsAreAllLinks(): void
    {
        $items = OfficersNavigationProvider::getNavigationItems($this->user);
        foreach ($items as $item) {
            $this->assertSame('link', $item['type']);
        }
    }

    public function testNavigationAcceptsOptionalParams(): void
    {
        $items = OfficersNavigationProvider::getNavigationItems($this->user, ['context' => 'test']);
        $this->assertIsArray($items);
        $this->assertNotEmpty($items);
    }
}
