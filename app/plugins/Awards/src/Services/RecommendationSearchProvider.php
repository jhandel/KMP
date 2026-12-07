<?php
declare(strict_types=1);

namespace Awards\Services;

use App\Model\Entity\Member;
use App\Services\Search\SearchHit;
use App\Services\Search\TableSearchProvider;
use Awards\Model\Entity\Recommendation;
use Cake\Datasource\EntityInterface;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\Table;

/**
 * Award recommendations, as the Recommendations list shows them.
 *
 * Follows that list exactly: the viewer must pass `index` on a recommendation, grouped
 * children are left out, hidden states are left out unless the viewer may see them, and the
 * list's `index` scope decides which recommendations remain. Only the recipient's SCA name
 * is matched; the reason, notes, and contact details are never searched or shown.
 */
final class RecommendationSearchProvider extends TableSearchProvider
{
    /**
     * @inheritDoc
     */
    public function key(): string
    {
        return 'recommendations';
    }

    /**
     * @inheritDoc
     */
    public function label(): string
    {
        return __('Award recommendations');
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
        return $viewer->checkCan('index', $table->newEmptyEntity());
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
                'Recommendations.state',
                'Recommendations.created',
            ])
            ->contain(['Awards' => ['fields' => ['Awards.id', 'Awards.name', 'Awards.branch_id']]])
            ->where([
                'Recommendations.recommendation_group_id IS' => null,
                'OR' => $this->scaNameContains('Recommendations.member_sca_name', $term),
            ]);
        $query = (new RecommendationQueryService())->applyHiddenStateVisibility(
            $query,
            $viewer->checkCan('ViewHidden', $table->newEmptyEntity()),
        );

        return $this->prefixFirst($query, 'Recommendations.member_sca_name', $term)
            ->orderBy(['Recommendations.created' => 'DESC', 'Recommendations.id' => 'DESC']);
    }

    /**
     * @inheritDoc
     */
    protected function toHit(EntityInterface $row, Member $viewer): SearchHit
    {
        assert($row instanceof Recommendation);
        $details = array_filter([$row->award?->name, $row->state]);

        return new SearchHit(
            (string)$row->member_sca_name,
            $details === [] ? null : implode(' · ', $details),
            $viewer->checkCan('view', $row)
                ? ['plugin' => 'Awards', 'controller' => 'Recommendations', 'action' => 'view', $row->id]
                : null,
        );
    }
}
