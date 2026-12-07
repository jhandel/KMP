<?php
declare(strict_types=1);

namespace Awards\Services;

use App\KMP\TimezoneHelper;
use App\Model\Entity\Member;
use App\Services\Search\SearchHit;
use App\Services\Search\TableSearchProvider;
use Awards\Model\Entity\Recommendation;
use Cake\Datasource\EntityInterface;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\Table;

/**
 * Award recommendations the viewer submitted, as their own Submitted Award Recs tab shows them.
 *
 * Every member may see their own submissions there (`RecommendationPolicy::canViewSubmittedByMember`),
 * so the rows are those whose requester is the viewer. A result shows only what that tab
 * shows that is safe in a list: the recipient, the award, and the date sent. It never shows
 * the recommendation's state, notes, or the reason, and it links to the tab rather than the
 * recommendation, which the submitter may not open.
 */
final class SubmittedRecommendationSearchProvider extends TableSearchProvider
{
    /**
     * @inheritDoc
     */
    public function key(): string
    {
        return 'my-recommendations';
    }

    /**
     * @inheritDoc
     */
    public function label(): string
    {
        return __('Recommendations I submitted');
    }

    /**
     * @inheritDoc
     */
    public function icon(): string
    {
        return 'speakerphone';
    }

    /**
     * @inheritDoc
     */
    public function module(): ?string
    {
        return 'Awards';
    }

    /**
     * @inheritDoc
     */
    protected function tableAlias(): string
    {
        return 'Awards.Recommendations';
    }

    /**
     * @inheritDoc
     */
    protected function canSearch(Member $viewer, Table $table): bool
    {
        if ($viewer->id === null) {
            return false;
        }
        $own = $table->newEmptyEntity();
        $own->set('requester_id', (int)$viewer->id);

        return $viewer->checkCan('ViewSubmittedByMember', $own);
    }

    /**
     * Only recommendations the viewer sent.
     */
    protected function scope(Member $viewer, SelectQuery $query): SelectQuery
    {
        return $query->where(['Recommendations.requester_id' => (int)$viewer->id]);
    }

    /**
     * @inheritDoc
     */
    protected function matchQuery(Table $table, string $term, Member $viewer): SelectQuery
    {
        $query = $table->find()
            ->select([
                'Recommendations.id',
                'Recommendations.member_sca_name',
                'Recommendations.award_id',
                'Recommendations.created',
            ])
            ->contain(['Awards' => ['fields' => ['Awards.id', 'Awards.name']]])
            ->where([
                'OR' => [
                    ...$this->scaNameContains('Recommendations.member_sca_name', $term),
                    $this->contains('Awards.name', $term),
                ],
            ]);

        return $this->prefixFirst($query, 'Recommendations.member_sca_name', $term)
            ->orderBy(['Recommendations.created' => 'DESC', 'Recommendations.id' => 'DESC']);
    }

    /**
     * @inheritDoc
     */
    protected function toHit(EntityInterface $row, Member $viewer): SearchHit
    {
        assert($row instanceof Recommendation);
        $sent = TimezoneHelper::formatDate(TimezoneHelper::toUserTimezone($row->created, $viewer));
        $details = array_filter([
            $row->award?->name,
            $sent !== '' ? __('Sent {0}', $sent) : null,
        ]);

        return new SearchHit(
            (string)$row->member_sca_name,
            $details === [] ? null : implode(' · ', $details),
            [
                'controller' => 'Members',
                'action' => 'view',
                (int)$viewer->id,
                'plugin' => null,
                '?' => ['tab' => 'member-submitted-recs'],
            ],
        );
    }
}
