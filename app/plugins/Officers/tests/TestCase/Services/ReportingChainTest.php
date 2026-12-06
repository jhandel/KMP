<?php
declare(strict_types=1);

namespace Officers\Test\TestCase\Services;

use App\Test\TestCase\BaseTestCase;
use Cake\Datasource\ConnectionManager;
use Cake\I18n\DateTime;
use Officers\Services\OfficeContactAddress;
use Officers\Services\ReportingChain;

/**
 * Who an office reports to, and the address an office is written to, over the seeded seneschal tree
 * (Ansteorra → Central Region → Barony of Elfsea; Southern Region → Barony of Stargate).
 */
class ReportingChainTest extends BaseTestCase
{
    private const KINGDOM_SENESCHAL = 28;

    private const REGIONAL_SENESCHAL = 30;

    private const LOCAL_SENESCHAL = 31;

    private const LOCAL_SENESCHAL_DEPUTY = 49;

    private const CENTRAL_REGION = 12;

    private const GLASLYN = 28;

    private const ELFSEA = 29;

    /** Regional Seneschal of Central Region. */
    private const CAROLINE = 2873;

    public function testChainClimbsEachReportsToOfficeAtTheMatchingBranch(): void
    {
        $chain = new ReportingChain();

        $this->assertSame([
            ['office_id' => self::REGIONAL_SENESCHAL, 'branch_id' => self::CENTRAL_REGION],
            ['office_id' => self::KINGDOM_SENESCHAL, 'branch_id' => self::KINGDOM_BRANCH_ID],
        ], $chain->above(self::LOCAL_SENESCHAL, self::ELFSEA));
        $this->assertNull($chain->upline(self::KINGDOM_SENESCHAL, self::KINGDOM_BRANCH_ID));
        $this->assertSame([], $chain->above(self::KINGDOM_SENESCHAL, self::KINGDOM_BRANCH_ID));
    }

    public function testDeputyReportsToTheOfficeItDeputisesForAtTheSameBranch(): void
    {
        $this->assertSame(
            ['office_id' => self::LOCAL_SENESCHAL, 'branch_id' => self::TEST_BRANCH_STARGATE_ID],
            (new ReportingChain())->upline(self::LOCAL_SENESCHAL_DEPUTY, self::TEST_BRANCH_STARGATE_ID),
        );
    }

    public function testOfficeAddressPrefersTheOfficerRowThenTheDefaultThenTheMember(): void
    {
        $addresses = new OfficeContactAddress();

        // The Stargate officer row carries its own address.
        $this->assertSame(
            'seneschal@stargate.ansteorra.org',
            $addresses->forSeat(self::LOCAL_SENESCHAL, self::TEST_BRANCH_STARGATE_ID),
        );
        // Elfsea's row has none: the office's contact name at the branch domain, held or not.
        $this->assertSame('seneschal@elfsea.ansteorra.org', $addresses->forSeat(self::LOCAL_SENESCHAL, self::ELFSEA));
        $this->assertSame('seneschal@glaslyn.ansteorra.org', $addresses->forSeat(self::LOCAL_SENESCHAL, self::GLASLYN));
        // Regional Seneschal has no contact name, so the officer's own email.
        $caroline = $this->getTableLocator()->get('Members')->get(self::CAROLINE);
        $this->assertSame(
            $caroline->email_address,
            (new OfficeContactAddress())->forSeat(self::REGIONAL_SENESCHAL, self::CENTRAL_REGION),
        );
    }

    public function testAnErRowAddressCountsWhenThePrimaryRowHasNone(): void
    {
        $now = DateTime::now();
        ConnectionManager::get('test')->insertQuery('officers_officers', [
            'member_id' => self::TEST_MEMBER_DEVON_ID,
            'branch_id' => self::CENTRAL_REGION,
            'office_id' => self::REGIONAL_SENESCHAL,
            'status' => 'Current',
            'start_on' => $now->subMonths(1)->format('Y-m-d H:i:s'),
            'expires_on' => $now->addYears(1)->format('Y-m-d H:i:s'),
            'is_emergency_replacement' => true,
            'email_address' => 'central-er@example.test',
            'approver_id' => self::ADMIN_MEMBER_ID,
            'approval_date' => $now->format('Y-m-d H:i:s'),
            'created' => $now->format('Y-m-d H:i:s'),
        ], ['is_emergency_replacement' => 'boolean'])->execute();

        $this->assertSame(
            'central-er@example.test',
            (new OfficeContactAddress())->forSeat(self::REGIONAL_SENESCHAL, self::CENTRAL_REGION),
        );
    }
}
