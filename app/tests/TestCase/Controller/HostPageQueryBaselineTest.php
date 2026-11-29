<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\KMP\Telemetry\RequestQueryCounter;
use App\Test\TestCase\Support\HttpIntegrationTestCase;
use Psr\Log\LoggerInterface;
use ReflectionProperty;

/**
 * Baseline for how often a host page loads its own record.
 *
 * Module tabs are attached to core pages through route-matched view cells. Each provider and
 * cell reloads the record the controller already has. These ceilings record that cost so the
 * explicit-tabs phase in `docs/module-integration.md` can lower them and nothing raises them.
 */
class HostPageQueryBaselineTest extends HttpIntegrationTestCase
{
    /**
     * Ceilings measured before module tabs were composed explicitly. Lower them as repeats go away.
     */
    private const GATHERING_VIEW_HOST_LOADS = 11;
    private const GATHERING_ACTIVITY_VIEW_HOST_LOADS = 5;
    private const BRANCH_VIEW_HOST_LOADS = 5;
    private const MEMBER_VIEW_HOST_LOADS = 14;

    protected function setUp(): void
    {
        parent::setUp();
        $this->enableCsrfToken();
        $this->enableSecurityToken();
        $this->authenticateAsSuperUser();
    }

    public function testGatheringViewLoadsItsGatheringWithinBaseline(): void
    {
        $gathering = $this->getTableLocator()->get('Gatherings')->find()->orderBy(['id' => 'ASC'])->firstOrFail();

        $loads = $this->countPrimaryLoads('gatherings', '/gatherings/view/' . $gathering->public_id);

        $this->assertResponseOk();
        $this->assertLessThanOrEqual(self::GATHERING_VIEW_HOST_LOADS, $loads);
    }

    public function testGatheringActivityViewLoadsItsActivityWithinBaseline(): void
    {
        $activity = $this->getTableLocator()->get('GatheringActivities')->find()->orderBy(['id' => 'ASC'])->firstOrFail();

        $loads = $this->countPrimaryLoads('gathering_activities', '/gathering-activities/view/' . $activity->id);

        $this->assertResponseOk();
        $this->assertLessThanOrEqual(self::GATHERING_ACTIVITY_VIEW_HOST_LOADS, $loads);
    }

    public function testBranchViewLoadsItsBranchWithinBaseline(): void
    {
        $branch = $this->getTableLocator()->get('Branches')->get(self::TEST_BRANCH_LOCAL_ID);

        $loads = $this->countPrimaryLoads('branches', '/branches/view/' . $branch->public_id, 'public_id');

        $this->assertResponseOk();
        $this->assertLessThanOrEqual(self::BRANCH_VIEW_HOST_LOADS, $loads);
    }

    public function testMemberViewLoadsItsMemberWithinBaseline(): void
    {
        $loads = $this->countPrimaryLoads('members', '/members/view/' . self::TEST_MEMBER_AGATHA_ID);

        $this->assertResponseOk();
        $this->assertLessThanOrEqual(self::MEMBER_VIEW_HOST_LOADS, $loads);
    }

    /**
     * Count SELECTs whose primary table is `$table` while requesting `$url`.
     *
     * @param string $table Host table name.
     * @param string $url Page to request.
     * @param string|null $mustMention Only count statements that mention this text.
     */
    private function countPrimaryLoads(string $table, string $url, ?string $mustMention = null): int
    {
        $driver = $this->getTableLocator()->get('Members')->getConnection()->getDriver();
        $originalLogger = $driver->getLogger();
        $wasLogging = (new ReflectionProperty($driver, 'logQueries'))->getValue($driver);
        $loads = 0;
        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('log')->willReturnCallback(
            function ($level, $message) use (&$loads, $table, $mustMention): void {
                $sql = (string)$message;
                if (!preg_match('/\bFROM ' . preg_quote($table, '/') . '\b(?!_)/', $sql)) {
                    return;
                }
                if ($mustMention !== null && !str_contains($sql, $mustMention)) {
                    return;
                }
                $loads++;
            },
        );
        $driver->setLogger(new RequestQueryCounter($logger));
        $driver->enableQueryLogging();
        try {
            $this->get($url);
        } finally {
            (new ReflectionProperty($driver, 'logger'))->setValue($driver, $originalLogger);
            if (!$wasLogging) {
                $driver->disableQueryLogging();
            }
        }

        return $loads;
    }
}
