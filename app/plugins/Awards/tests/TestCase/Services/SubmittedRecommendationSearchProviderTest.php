<?php
declare(strict_types=1);

namespace Awards\Test\TestCase\Services;

use App\Model\Entity\Member;
use App\Services\AuthorizationService;
use App\Test\TestCase\BaseTestCase;
use Authorization\Policy\OrmResolver;
use Awards\Model\Entity\Recommendation;
use Awards\Services\SubmittedRecommendationSearchProvider;
use Cake\I18n\DateTime;

/**
 * Global search finds a member's own award recommendations, as their Submitted Award Recs tab
 * lists them: by recipient or award, showing only recipient, award, and date sent.
 */
class SubmittedRecommendationSearchProviderTest extends BaseTestCase
{
    private const AWARD_ID = 1;

    private const AWARD_NAME = 'Award of the Sable Falcon';

    private const REASON = 'Taught the zebrafinch workshop';

    public function testTheSubmitterFindsTheirRecommendationByRecipientOrAward(): void
    {
        $this->recommend(self::TEST_MEMBER_AGATHA_ID, self::TEST_MEMBER_BRYCE_ID, 'Bryce Local Seneschal Demoer');
        $agatha = $this->viewer(self::TEST_MEMBER_AGATHA_ID);

        foreach (['Bryce', 'Sable Falcon'] as $term) {
            $hits = $this->search($term, $agatha);
            $this->assertCount(1, $hits, $term);
            $this->assertSame('Bryce Local Seneschal Demoer', $hits[0]->title);
            $this->assertStringStartsWith(self::AWARD_NAME . ' · Sent ', (string)$hits[0]->subtitle);
            $this->assertSame(
                [
                    'controller' => 'Members',
                    'action' => 'view',
                    self::TEST_MEMBER_AGATHA_ID,
                    'plugin' => null,
                    '?' => ['tab' => 'member-submitted-recs'],
                ],
                $hits[0]->url,
            );
        }
    }

    public function testNoOneElseFindsItIncludingTheRecipientAndAdministrators(): void
    {
        $this->recommend(self::TEST_MEMBER_AGATHA_ID, self::TEST_MEMBER_BRYCE_ID, 'Bryce Local Seneschal Demoer');

        foreach ([self::TEST_MEMBER_BRYCE_ID, self::TEST_MEMBER_DEVON_ID, self::ADMIN_MEMBER_ID] as $memberId) {
            $this->assertSame([], $this->search('Bryce', $this->viewer($memberId)), (string)$memberId);
        }
    }

    public function testTheReasonIsNeverSearchedAndTheStateIsNeverShown(): void
    {
        $this->recommend(self::TEST_MEMBER_AGATHA_ID, self::TEST_MEMBER_BRYCE_ID, 'Bryce Local Seneschal Demoer');
        $agatha = $this->viewer(self::TEST_MEMBER_AGATHA_ID);

        $this->assertSame([], $this->search('zebrafinch', $agatha));
        $hit = $this->search('Bryce', $agatha)[0];
        $this->assertStringNotContainsString('Submitted', (string)$hit->subtitle);
        $this->assertStringNotContainsString(self::REASON, (string)$hit->subtitle);
    }

    public function testEveryMemberMayUseIt(): void
    {
        $this->assertTrue(
            (new SubmittedRecommendationSearchProvider())->isAvailableTo($this->viewer(self::TEST_MEMBER_AGATHA_ID)),
        );
    }

    /**
     * @return list<\App\Services\Search\SearchHit>
     */
    private function search(string $term, Member $viewer): array
    {
        return (new SubmittedRecommendationSearchProvider())->search($term, $viewer, 6);
    }

    private function viewer(int $memberId): Member
    {
        $member = $this->getTableLocator()->get('Members')->get($memberId);
        assert($member instanceof Member);
        $member->setAuthorization(new AuthorizationService(new OrmResolver()));

        return $member;
    }

    private function recommend(int $requesterId, int $recipientId, string $recipientName): void
    {
        $recommendations = $this->getTableLocator()->get('Awards.Recommendations');
        $recommendation = $recommendations->newEntity([
            'requester_id' => $requesterId,
            'member_id' => $recipientId,
            'branch_id' => self::KINGDOM_BRANCH_ID,
            'award_id' => self::AWARD_ID,
            'status' => 'In Progress',
            'state' => 'Submitted',
            'state_date' => DateTime::now(),
            'requester_sca_name' => 'Agatha Local MoAS Demoer',
            'member_sca_name' => $recipientName,
            'contact_email' => 'agatha@example.test',
            'contact_number' => '555-555-0100',
            'reason' => self::REASON,
            'call_into_court' => 'No',
            'court_availability' => 'Anytime',
        ]);
        $this->assertInstanceOf(Recommendation::class, $recommendations->saveOrFail($recommendation));
    }
}
