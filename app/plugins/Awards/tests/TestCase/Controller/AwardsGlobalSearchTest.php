<?php
declare(strict_types=1);

namespace Awards\Test\TestCase\Controller;

use App\Test\TestCase\Support\HttpIntegrationTestCase;
use Awards\Model\Entity\Bestowal;
use Awards\Model\Entity\Recommendation;

/**
 * Global search results for award recommendations and bestowals.
 */
class AwardsGlobalSearchTest extends HttpIntegrationTestCase
{
    public function testAnAdminFindsARecipientsRecommendationWithoutPrivateText(): void
    {
        $recommendation = $this->recommendationNamed('Zephyrine Searchable');
        $recommendation->set('reason', 'Confidential praise that must stay out of search.');
        $this->getTableLocator()->get('Awards.Recommendations')->saveOrFail($recommendation, ['checkRules' => false]);

        $this->authenticateAsSuperUser();
        $this->get('/search/suggest?q=Zephyrine');

        $this->assertResponseOk();
        $this->assertResponseContains('id="global-search-group-recommendations"');
        $this->assertResponseContains('Zephyrine Searchable');
        $this->assertResponseContains('/awards/recommendations/view/' . $recommendation->id);
        $this->assertResponseNotContains('Confidential praise');

        $this->get('/search/suggest?q=Confidential+praise');
        $this->assertResponseOk();
        $this->assertResponseNotContains('id="global-search-group-recommendations"');
    }

    public function testAMemberWithoutRecommendationAccessFindsNone(): void
    {
        $this->recommendationNamed('Zephyrine Searchable');

        $this->authenticateAsMember(self::TEST_MEMBER_AGATHA_ID);
        $this->get('/search/suggest?q=Zephyrine');

        $this->assertResponseOk();
        $this->assertResponseNotContains('Zephyrine Searchable');
        $this->assertResponseNotContains('id="global-search-group-recommendations"');
    }

    public function testGroupedChildrenStayOutLikeTheRecommendationsList(): void
    {
        $recommendations = $this->getTableLocator()->get('Awards.Recommendations');
        $head = $this->recommendationNamed('Zephyrine Head');
        $child = $recommendations->find()
            ->where(['recommendation_group_id IS' => null, 'id !=' => $head->id])
            ->orderBy(['id' => 'ASC'])
            ->firstOrFail();
        $child->set('member_sca_name', 'Zephyrine Child');
        $child->set('recommendation_group_id', $head->id);
        $recommendations->saveOrFail($child, ['checkRules' => false]);

        $this->authenticateAsSuperUser();
        $this->get('/search/suggest?q=Zephyrine');

        $this->assertResponseOk();
        $this->assertResponseContains('Zephyrine Head');
        $this->assertResponseNotContains('Zephyrine Child');
    }

    public function testAnAdminFindsABestowalAndAMemberWithoutAccessDoesNot(): void
    {
        $recommendations = $this->getTableLocator()->get('Awards.Recommendations');
        $awardId = $recommendations->find()->select(['award_id'])->orderBy(['id' => 'ASC'])->firstOrFail()->award_id;
        $bestowals = $this->getTableLocator()->get('Awards.Bestowals');
        $bestowal = $bestowals->saveOrFail($bestowals->newEntity([
            'member_id' => self::TEST_MEMBER_AGATHA_ID,
            'award_id' => $awardId,
            'source' => Bestowal::SOURCE_AD_HOC,
            'stack_rank' => 0,
        ]));
        $bestowal->set('member_sca_name', 'Quillon Bestowed');
        $bestowals->saveOrFail($bestowal, ['checkRules' => false]);

        $this->authenticateAsSuperUser();
        $this->get('/search/suggest?q=Quillon');
        $this->assertResponseOk();
        $this->assertResponseContains('id="global-search-group-bestowals"');
        $this->assertResponseContains('Quillon Bestowed');
        $this->assertResponseContains('/awards/bestowals/view/' . $bestowal->id);

        $this->authenticateAsMember(self::TEST_MEMBER_BRYCE_ID);
        $this->get('/search/suggest?q=Quillon');
        $this->assertResponseOk();
        $this->assertResponseNotContains('Quillon Bestowed');
        $this->assertResponseNotContains('id="global-search-group-bestowals"');
    }

    /**
     * Rename the recipient of one ungrouped, visible recommendation so a search can target it.
     */
    private function recommendationNamed(string $name): Recommendation
    {
        $recommendations = $this->getTableLocator()->get('Awards.Recommendations');
        $recommendation = $recommendations->find()
            ->where([
                'recommendation_group_id IS' => null,
                'state NOT IN' => Recommendation::getHiddenStates(),
            ])
            ->orderBy(['id' => 'ASC'])
            ->firstOrFail();
        $this->assertInstanceOf(Recommendation::class, $recommendation);
        $recommendation->set('member_sca_name', $name);
        $recommendations->saveOrFail($recommendation, ['checkRules' => false]);

        return $recommendation;
    }
}
