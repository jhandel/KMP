<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\KMP\TimezoneHelper;
use App\Test\TestCase\Support\HttpIntegrationTestCase;
use Cake\I18n\DateTime;
use Cake\ORM\TableRegistry;
use PHPUnit\Framework\Attributes\DataProvider;

class SearchControllerTest extends HttpIntegrationTestCase
{
    public function testSuggestionsRequireSignIn(): void
    {
        $this->get('/search/suggest?q=Agatha');

        $this->assertRedirectContains('/members/login');
    }

    public function testResultsPageRequiresSignIn(): void
    {
        $this->get('/search?q=Agatha');

        $this->assertRedirectContains('/members/login');
    }

    public function testSuggestionsArePrivateListboxOptionsGroupedByKind(): void
    {
        $this->authenticateAsSuperUser();
        $this->configRequest(['headers' => ['X-Requested-With' => 'XMLHttpRequest']]);

        $this->get('/search/suggest?q=Stargate');

        $this->assertResponseOk();
        $this->assertHeader('Cache-Control', 'no-store, private');
        $this->assertResponseContains('data-global-search-results');
        $this->assertResponseContains('id="global-search-group-branches"');
        $this->assertResponseContains('role="option"');
        $this->assertResponseContains('Barony of Stargate');
        $this->assertResponseNotContains('<html');
    }

    public function testSuggestionsFindAMemberByScaName(): void
    {
        $this->authenticateAsSuperUser();

        $this->get('/search/suggest?q=Agatha+Local');

        $this->assertResponseOk();
        $this->assertResponseContains('id="global-search-group-members"');
        $this->assertResponseContains('Agatha Local MoAS Demoer');
        $this->assertResponseContains('/members/view/' . self::TEST_MEMBER_AGATHA_ID);
        $this->assertResponseNotContains('Matches private details');
    }

    public function testMenuPagesAreNotSearched(): void
    {
        $this->authenticateAsSuperUser();

        $this->get('/search/suggest?q=App+Settings');

        $this->assertResponseOk();
        $this->assertResponseNotContains('id="global-search-group-pages"');
        $this->assertResponseNotContains('/app-settings"');
    }

    public function testShortTextSearchesNothing(): void
    {
        $this->authenticateAsSuperUser();

        $this->get('/search/suggest?q=a');

        $this->assertResponseOk();
        $this->assertResponseContains('Type at least 2 characters to search.');
        $this->assertResponseNotContains('role="option"');
    }

    public function testNoQuickResultsPointsToTheResultsPageForPastGatherings(): void
    {
        $this->authenticateAsSuperUser();

        $this->get('/search/suggest?q=zzqqxxnomatch');

        $this->assertResponseOk();
        $this->assertResponseContains('No quick results for &quot;zzqqxxnomatch&quot;.');
        $this->assertResponseContains('id="global-search-option-all"');
        $this->assertResponseContains('Also searches Past gatherings');
    }

    public function testAPastGatheringIsOnlyOnTheResultsPageUnderItsOwnHeading(): void
    {
        $gatherings = TableRegistry::getTableLocator()->get('Gatherings');
        $gathering = $gatherings->find()->where(['end_date <' => DateTime::now()])->firstOrFail();
        $gathering->set('name', 'Zephyr Bygone Revel');
        $gatherings->saveOrFail($gathering, ['checkRules' => false]);
        $this->authenticateAsSuperUser();

        $this->get('/search/suggest?q=Zephyr+Bygone');
        $this->assertResponseOk();
        $this->assertResponseNotContains('Zephyr Bygone Revel');
        $this->assertResponseContains('Also searches Past gatherings');

        $this->get('/search?q=Zephyr+Bygone');
        $this->assertResponseOk();
        $this->assertResponseContains('id="search-results-past-gatherings"');
        $this->assertResponseContains('Past gatherings');
        $this->assertResponseContains('Zephyr Bygone Revel');
        $this->assertResponseNotContains('id="search-results-gatherings"');
    }

    public function testMoreLinksJumpToTheirSection(): void
    {
        $this->authenticateAsSuperUser();

        $this->get('/search/suggest?q=Demoer');
        $this->assertResponseOk();
        $this->assertResponseContains('q=Demoer&amp;type=members#search-results-members');
        $this->assertResponseNotContains('&amp;amp;');

        $this->get('/search?q=Stargate&type=branches');
        $this->assertResponseOk();
        $this->assertResponseContains('id="search-results-branches"');
        $this->assertResponseContains('q=Stargate#search-results-branches');
    }

    public function testWildcardCharactersMatchLiterally(): void
    {
        $this->authenticateAsSuperUser();

        $this->get('/search/suggest?q=%25%25');

        $this->assertResponseOk();
        $this->assertResponseNotContains('global-search-group-');
    }

    public function testKindsListOnlyWhatTheMemberMaySearch(): void
    {
        $this->get('/search/kinds');
        $this->assertRedirectContains('/members/login');

        $this->authenticateAsMember(self::TEST_MEMBER_AGATHA_ID);
        $this->get('/search/kinds');

        $this->assertResponseOk();
        $this->assertHeader('Cache-Control', 'no-store, private');
        $this->assertContentType('application/json');
        $keys = array_column(json_decode((string)$this->_response->getBody(), true)['kinds'], 'key');
        $this->assertContains('gatherings', $keys);
        $this->assertContains('past-gatherings', $keys);
        $this->assertNotContains('members', $keys);
        $this->assertNotContains('roles', $keys);
    }

    public function testSuggestionsCanBeNarrowedToOneKind(): void
    {
        $this->authenticateAsSuperUser();

        $this->get('/search/suggest?q=Stargate&type=branches');

        $this->assertResponseOk();
        $this->assertResponseContains('id="global-search-group-branches"');
        $this->assertResponseNotContains('id="global-search-group-officers"');
        $this->assertResponseContains('See all Branches for &quot;Stargate&quot;');
        $this->assertResponseContains('q=Stargate&amp;type=branches');
    }

    public function testPastGatheringsShowInTheBoxWhenPicked(): void
    {
        $gatherings = TableRegistry::getTableLocator()->get('Gatherings');
        $gathering = $gatherings->find()->where(['end_date <' => DateTime::now()])->firstOrFail();
        $gathering->set('name', 'Zephyr Bygone Revel');
        $gatherings->saveOrFail($gathering, ['checkRules' => false]);
        $this->authenticateAsSuperUser();

        $this->get('/search/suggest?q=Zephyr+Bygone&type=past-gatherings');

        $this->assertResponseOk();
        $this->assertResponseContains('id="global-search-group-past-gatherings"');
        $this->assertResponseContains('Zephyr Bygone Revel');
    }

    public function testAKindWithNoMatchesSaysSo(): void
    {
        $this->authenticateAsSuperUser();

        $this->get('/search/suggest?q=zzqqxxnomatch&type=branches');

        $this->assertResponseContains('No Branches for &quot;zzqqxxnomatch&quot;.');
    }

    public function testTheResultsPageKeepsThePickedKindInTheHeader(): void
    {
        $this->authenticateAsSuperUser();

        $this->get('/search?q=Stargate&type=branches');

        $this->assertResponseOk();
        $this->assertResponseRegExp('/<option value="branches" selected>\s*Branches\s*<\/option>/');
        $this->assertResponseContains('<option value="past-gatherings">');
        $this->assertResponseContains('data-global-search-kinds-loaded-value="true"');
    }

    public function testOtherPagesLoadTheKindsLater(): void
    {
        $this->authenticateAsSuperUser();

        $this->get('/branches');

        $this->assertResponseOk();
        $this->assertResponseContains('data-global-search-kinds-loaded-value="false"');
        $this->assertResponseNotContains('<option value="branches"');
    }

    public function testResultsPageListsGroupsWithHeadings(): void
    {
        $this->authenticateAsSuperUser();

        $this->get('/search?q=Stargate');

        $this->assertResponseOk();
        $this->assertHeader('Cache-Control', 'no-store, private');
        $this->assertResponseContains('id="search-results-branches"');
        $this->assertResponseContains('Barony of Stargate');
        $this->assertResponseContains('<h1 class="h3">Search Results</h1>');
    }

    public function testTheHeaderSearchBoxKeepsTheTextAndThePageHasNoFormOfItsOwn(): void
    {
        $this->authenticateAsSuperUser();

        $this->get('/search?q=Stargate');

        $this->assertResponseOk();
        $this->assertResponseRegExp('/id="global-search-input"\s+name="q" value="Stargate"/');
        $this->assertSame(1, substr_count((string)$this->_response->getBody(), 'role="search"'));
    }

    public function testTheResultsPageWithoutTextPointsToTheSearchBox(): void
    {
        $this->authenticateAsSuperUser();

        $this->get('/search');

        $this->assertResponseOk();
        $this->assertResponseContains('Type in the search box at the top of the page to search.');
    }

    public function testResultsPageCanNarrowToOneKind(): void
    {
        $this->authenticateAsSuperUser();

        $this->get('/search?q=Stargate&type=branches');

        $this->assertResponseOk();
        $this->assertResponseContains('id="search-results-branches"');
        $this->assertResponseNotContains('id="search-results-members"');
        $this->assertResponseContains('Search everything for');
    }

    public function testPostIsRejected(): void
    {
        $this->authenticateAsSuperUser();
        $this->enableCsrfToken();
        $this->enableSecurityToken();

        $this->post('/search/suggest?q=Stargate');

        $this->assertResponseCode(405);
    }

    public function testPrivateFieldsOnlyMatchForViewersAllowedToReadThem(): void
    {
        $agatha = TableRegistry::getTableLocator()->get('Members')->get(self::TEST_MEMBER_AGATHA_ID);
        $email = (string)$agatha->email_address;

        // A super user may read every member's email, so searching by it finds the member
        // without showing the email in the result.
        $this->authenticateAsSuperUser();
        $this->get('/search/suggest?q=' . urlencode($email));
        $this->assertResponseOk();
        $this->assertResponseContains('Agatha Local MoAS Demoer');
        $this->assertResponseContains('Matches private details');
        $this->assertResponseNotContains(h($email) . '</span>');

        // Eirik can list Agatha by SCA name but may not read her private fields, so her email
        // must not confirm that she exists.
        $this->authenticateAsMember(self::TEST_MEMBER_EIRIK_ID);
        $this->get('/search/suggest?q=Agatha+Local');
        $this->assertResponseOk();
        $this->assertResponseContains('Agatha Local MoAS Demoer');

        $this->get('/search/suggest?q=' . urlencode($email));
        $this->assertResponseOk();
        $this->assertResponseNotContains('Agatha Local MoAS Demoer');
        $this->assertResponseNotContains('id="global-search-group-members"');
    }

    public function testALegalNameMatchesAcrossFirstAndLastNameButNeverMixedWithTheScaName(): void
    {
        $members = TableRegistry::getTableLocator()->get('Members');
        $agatha = $members->get(self::TEST_MEMBER_AGATHA_ID);
        $agatha->set(['first_name' => 'Zelda', 'last_name' => 'Quillfeather']);
        $members->saveOrFail($agatha, ['checkRules' => false, 'validate' => false]);

        $this->authenticateAsSuperUser();
        $this->get('/search/suggest?q=Quillfeather+Zelda');
        $this->assertResponseContains('Agatha Local MoAS Demoer');
        $this->assertResponseContains('Matches private details');

        // One public word and one private word must not combine into a match.
        $this->get('/search/suggest?q=MoAS+Quillfeather');
        $this->assertResponseNotContains('Agatha Local MoAS Demoer');

        $this->authenticateAsMember(self::TEST_MEMBER_EIRIK_ID);
        $this->get('/search/suggest?q=Zelda+Quillfeather');
        $this->assertResponseNotContains('Agatha Local MoAS Demoer');
        $this->get('/search/suggest?q=MoAS+Quillfeather');
        $this->assertResponseNotContains('Agatha Local MoAS Demoer');
    }

    public function testScaNameWordsMatchInAnyOrderAndWithWordsBetween(): void
    {
        $this->authenticateAsSuperUser();

        $this->get('/search/suggest?q=Demoer+Agatha');

        $this->assertResponseContains('Agatha Local MoAS Demoer');
    }

    public function testAMemberWithoutTheMembersListFindsNoOtherMembers(): void
    {
        $this->authenticateAsMember(self::TEST_MEMBER_AGATHA_ID);

        $this->get('/search/suggest?q=Bryce+Local');

        $this->assertResponseOk();
        $this->assertResponseNotContains('id="global-search-group-members"');
        $this->assertResponseNotContains('/members/view/' . self::TEST_MEMBER_BRYCE_ID . '"');
        // His office is public on the branch Officers tab, so he may still appear as an officer.
    }

    public function testAGatheringTheViewerCannotOpenHasNoLink(): void
    {
        $gatherings = TableRegistry::getTableLocator()->get('Gatherings');
        $gathering = $gatherings->find()->where(['public_page_enabled' => true])->firstOrFail();
        $gathering->set('name', 'Zephyr Unlinked Muster');
        // Upcoming, so the search box shows it.
        $gathering->set('start_date', DateTime::now()->addDays(7));
        $gathering->set('end_date', DateTime::now()->addDays(8));
        $gathering->set('public_page_enabled', false);
        $gatherings->saveOrFail($gathering, ['checkRules' => false]);

        $this->authenticateAsMember(self::TEST_MEMBER_AGATHA_ID);
        $this->get('/search/suggest?q=Zephyr+Unlinked');

        $this->assertResponseOk();
        $this->assertResponseContains('Zephyr Unlinked Muster');
        $this->assertResponseContains('aria-disabled="true"');
        $this->assertResponseNotContains('/gatherings/view/' . $gathering->public_id);
        $this->assertResponseNotContains('/gatherings/public-landing/' . $gathering->public_id);
    }

    public function testAWarrantIsFoundByHolderAndLinksToItsRoster(): void
    {
        $warrants = TableRegistry::getTableLocator()->get('Warrants');
        $warrant = $warrants->find()
            ->where(['member_id' => self::TEST_MEMBER_BRYCE_ID, 'status' => 'Current'])
            ->firstOrFail();
        $warrants->updateAll(
            ['expires_on' => date('Y-m-d', strtotime('+1 year')), 'revoked_reason' => 'Quixotic private note'],
            ['id' => $warrant->id],
        );

        $this->authenticateAsSuperUser();
        $this->get('/search?q=Bryce+Local&type=warrants');
        $this->assertResponseOk();
        $this->assertResponseContains('id="search-results-warrants"');
        $this->assertResponseContains(h((string)$warrant->name));
        $this->assertResponseContains('/warrant-rosters/view/' . $warrant->warrant_roster_id);

        $this->get('/search?q=Quixotic&type=warrants');
        $this->assertResponseOk();
        $this->assertResponseNotContains('id="search-results-warrants"');

        $this->authenticateAsMember(self::TEST_MEMBER_AGATHA_ID);
        $this->get('/search?q=Bryce+Local');
        $this->assertResponseOk();
        $this->assertResponseNotContains('id="search-results-warrants"');
    }

    public function testAnExpiredWarrantIsNotFound(): void
    {
        $warrants = TableRegistry::getTableLocator()->get('Warrants');
        $yesterday = DateTime::yesterday(TimezoneHelper::getAppTimezone() ?? 'UTC');
        $warrants->updateAll(
            ['status' => 'Current', 'expires_on' => $yesterday->toDateString()],
            ['member_id' => self::TEST_MEMBER_BRYCE_ID],
        );

        $this->authenticateAsSuperUser();
        $this->get('/search?q=Bryce+Local&type=warrants');

        $this->assertResponseOk();
        $this->assertResponseNotContains('id="search-results-warrants"');
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function setupRecords(): array
    {
        return [
            'role' => ['roles', 'Site Secretary', '/roles/view/'],
            'gathering type' => ['gathering-types', 'Local Martial Practice', '/gathering-types/view/'],
            'warrant roster' => ['warrant-rosters', 'Edge Case Warrant Roster', '/warrant-rosters/view/'],
            'activity' => ['activities', 'Fiberglass Spear', '/activities/activities/view/'],
            'award level' => ['award-levels', 'Non-Armigerous', '/awards/levels/view/'],
            'waiver type' => ['waiver-types', 'Equestrian Activity Waiver', '/waivers/waiver-types/view/'],
        ];
    }

    #[DataProvider('setupRecords')]
    public function testSetupRecordsAreFoundOnlyByMembersWhoManageThem(string $key, string $name, string $link): void
    {
        $query = '/search?q=' . rawurlencode($name);

        $this->authenticateAsSuperUser();
        $this->get($query . '&type=' . $key);
        $this->assertResponseOk();
        $this->assertResponseContains('id="search-results-' . $key . '"');
        $this->assertResponseContains($link);

        $this->authenticateAsMember(self::TEST_MEMBER_AGATHA_ID);
        $this->get($query);
        $this->assertResponseOk();
        $this->assertResponseNotContains('id="search-results-' . $key . '"');
    }

    public function testBusySuggestionsStopEarlyAndPointToAllResults(): void
    {
        $this->authenticateAsSuperUser();
        $this->get('/search/suggest?q=de');

        $this->assertResponseOk();
        $this->assertResponseContains('id="global-search-option-all"');
        $this->assertResponseContains('More kinds of records may match');
        $this->assertResponseContains('more may match');
    }
}
