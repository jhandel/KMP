<?php
declare(strict_types=1);

namespace Officers\Test\TestCase\Controller;

use App\Test\TestCase\Support\HttpIntegrationTestCase;

/**
 * Global search results for officers and offices.
 */
class OfficersGlobalSearchTest extends HttpIntegrationTestCase
{
    /** Bryce's current Local Seneschal assignment at Stargate in the seed. */
    private const BRYCE_SENESCHAL_OFFICER_ID = 949;

    public function testAnyMemberFindsACurrentOfficerAndTheBranchOfficersTab(): void
    {
        $branch = $this->getTableLocator()->get('Branches')->get(self::TEST_BRANCH_STARGATE_ID);

        $this->authenticateAsMember(self::TEST_MEMBER_AGATHA_ID);
        $this->get('/search/suggest?q=Local+Seneschal');

        $this->assertResponseOk();
        $this->assertResponseContains('id="global-search-group-officers"');
        $this->assertResponseContains('Local Seneschal — Barony of Stargate');
        $this->assertResponseContains('Bryce Local Seneschal Demoer');
        $this->assertResponseContains('/branches/view/' . $branch->public_id . '?tab=branch-officers');
        $this->assertResponseNotContains(
            'id="global-search-group-offices"',
            'Offices are setup records for members who manage them.',
        );
    }

    public function testAnOfficerIsFoundByTheHoldersName(): void
    {
        $this->authenticateAsMember(self::TEST_MEMBER_AGATHA_ID);
        $this->get('/search/suggest?q=Bryce+Local');

        $this->assertResponseOk();
        $this->assertResponseContains('id="global-search-group-officers"');
        $this->assertResponseContains('Local Seneschal — Barony of Stargate');
    }

    public function testBranchAndOfficeWordsCombine(): void
    {
        $this->authenticateAsMember(self::TEST_MEMBER_AGATHA_ID);

        $this->get('/search/suggest?q=Stargate+Seneschal');

        $this->assertResponseOk();
        $this->assertResponseContains('Local Seneschal — Barony of Stargate');
        $this->assertResponseNotContains('Kingdom Seneschal — Ansteorra');
    }

    public function testAnEmergencyReplacementIsLabelledER(): void
    {
        $this->getTableLocator()->get('Officers.Officers')->updateAll(
            ['is_emergency_replacement' => true],
            ['id' => self::BRYCE_SENESCHAL_OFFICER_ID],
        );

        $this->authenticateAsMember(self::TEST_MEMBER_AGATHA_ID);
        $this->get('/search/suggest?q=Bryce+Local');

        $this->assertResponseOk();
        $this->assertResponseContains('Local Seneschal (ER) — Barony of Stargate');
    }

    public function testFormerOfficersAndRevocationReasonsAreNotSearched(): void
    {
        $this->getTableLocator()->get('Officers.Officers')->updateAll(
            ['revoked_reason' => 'Zanzibarian conduct note'],
            ['id' => self::BRYCE_SENESCHAL_OFFICER_ID],
        );

        $this->authenticateAsMember(self::TEST_MEMBER_AGATHA_ID);
        $this->get('/search/suggest?q=Zanzibarian');
        $this->assertResponseOk();
        $this->assertResponseNotContains('id="global-search-group-officers"');

        // Bryce's Local MoAS assignment at Bonwicke was released.
        $this->get('/search/suggest?q=Bonwicke');
        $this->assertResponseOk();
        $this->assertResponseNotContains('Local MoAS — Barony of Bonwicke');
    }

    public function testAnAdministratorAlsoFindsTheOffice(): void
    {
        $this->authenticateAsSuperUser();
        $this->get('/search/suggest?q=Local+Seneschal');

        $this->assertResponseOk();
        $this->assertResponseContains('id="global-search-group-officers"');
        $this->assertResponseContains('id="global-search-group-offices"');
        $this->assertResponseContains('/officers/offices/view/');
    }
}
