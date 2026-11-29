<?php
declare(strict_types=1);

namespace Activities\Test\TestCase\Services;

use Activities\Services\ActivitiesNavigationProvider;
use App\Model\Entity\Member;
use App\Test\TestCase\BaseTestCase;

class ActivitiesProvidersTest extends BaseTestCase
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
        $items = ActivitiesNavigationProvider::getNavigationItems($this->user);
        $this->assertIsArray($items);
        $this->assertNotEmpty($items);
    }

    public function testNavigationItemsHaveRequiredKeys(): void
    {
        $items = ActivitiesNavigationProvider::getNavigationItems($this->user);
        foreach ($items as $item) {
            $this->assertArrayHasKey('type', $item);
            $this->assertArrayHasKey('label', $item);
            $this->assertArrayHasKey('order', $item);
            if ($item['type'] === 'link') {
                $this->assertArrayHasKey('url', $item);
                $this->assertArrayHasKey('icon', $item);
                $this->assertArrayHasKey('mergePath', $item);
            }
        }
    }

    public function testNavigationContainsExpectedLabels(): void
    {
        $items = ActivitiesNavigationProvider::getNavigationItems($this->user);
        $labels = array_column($items, 'label');
        $this->assertContains('Activity Groups', $labels);
        $this->assertContains('Activities', $labels);
        $this->assertContains('Activity Authorizations', $labels);
    }

    public function testNavigationUrlsReferenceActivitiesPlugin(): void
    {
        $items = ActivitiesNavigationProvider::getNavigationItems($this->user);
        $linkItems = array_filter($items, fn($i) => $i['type'] === 'link');
        foreach ($linkItems as $item) {
            $this->assertSame('Activities', $item['url']['plugin']);
        }
    }

    public function testNavigationActivityGroupsIsLink(): void
    {
        $items = ActivitiesNavigationProvider::getNavigationItems($this->user);
        $activityGroups = null;
        foreach ($items as $item) {
            if ($item['label'] === 'Activity Groups') {
                $activityGroups = $item;
                break;
            }
        }
        $this->assertNotNull($activityGroups);
        $this->assertSame('link', $activityGroups['type']);
    }

    public function testNavigationAcceptsOptionalParams(): void
    {
        $items = ActivitiesNavigationProvider::getNavigationItems($this->user, ['foo' => 'bar']);
        $this->assertIsArray($items);
        $this->assertNotEmpty($items);
    }
}
