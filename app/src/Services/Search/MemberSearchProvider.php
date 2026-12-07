<?php
declare(strict_types=1);

namespace App\Services\Search;

use App\KMP\CaseInsensitiveQuery;
use App\Model\Entity\Member;
use Cake\Datasource\EntityInterface;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\Table;

/**
 * Members the viewer can see on the Members list.
 *
 * SCA name matches for every listed member. Legal name, email, and membership number match
 * only for members whose private fields the viewer may read, and are never shown in a result.
 */
final class MemberSearchProvider extends TableSearchProvider
{
    private const RANK_PRIVATE_FIELD = 2;

    private const PRIVATE_FIELDS = [
        'Members.first_name',
        'Members.last_name',
        'Members.email_address',
        'Members.membership_number',
    ];

    /**
     * @inheritDoc
     */
    public function key(): string
    {
        return 'members';
    }

    /**
     * @inheritDoc
     */
    public function label(): string
    {
        return __('Members');
    }

    /**
     * @inheritDoc
     */
    public function icon(): string
    {
        return 'users';
    }

    /**
     * @inheritDoc
     */
    protected function tableAlias(): string
    {
        return 'Members';
    }

    /**
     * @inheritDoc
     */
    protected function matchQuery(Table $table, string $term, Member $viewer): SelectQuery
    {
        $nameMatches = $this->everyWord($term, [], ['Members.sca_name']);

        // Private fields match only inside the same scope the member API uses, so a hidden
        // email or legal name cannot be confirmed through search results.
        $readablePrivateIds = $viewer->applyScope('viewPii', $table->find()->select(['Members.id']));
        // Every word within the private fields alone, never mixed with the SCA name, so a
        // private value cannot be confirmed by pairing it with a public one.
        $privateMatches = $this->everyWord($term, self::PRIVATE_FIELDS);

        $query = $table->find();
        // 0: SCA name starts with the text, 1: SCA name contains it, 2: only a private field matched.
        $rank = $query->expr()->case()
            ->when(CaseInsensitiveQuery::startsWith('Members.sca_name', self::literal($term)))
            ->then(0)
            ->when($nameMatches)
            ->then(1)
            ->else(self::RANK_PRIVATE_FIELD);
        $query
            ->select([
                'Members.id',
                'Members.sca_name',
                'Members.status',
                'Members.branch_id',
                'Members.parent_id',
                'match_rank' => $rank,
            ])
            ->contain(['Branches' => ['fields' => ['Branches.id', 'Branches.name']]])
            ->where([
                'OR' => [
                    $nameMatches,
                    ['Members.id IN' => $readablePrivateIds, $privateMatches],
                ],
            ])
            ->orderBy(['match_rank' => 'ASC', 'Members.sca_name' => 'ASC', 'Members.id' => 'ASC']);
        $query->getSelectTypeMap()->addDefaults(['match_rank' => 'integer']);

        return $query;
    }

    /**
     * @inheritDoc
     */
    protected function toHit(EntityInterface $row, Member $viewer): SearchHit
    {
        assert($row instanceof Member);
        $details = array_filter([
            $row->branch?->name,
            $row->status === Member::STATUS_DEACTIVATED ? __('Deactivated') : null,
            // Say why a member with a different SCA name is listed, without showing the value.
            (int)$row->get('match_rank') === self::RANK_PRIVATE_FIELD ? __('Matches private details') : null,
        ]);

        return new SearchHit(
            (string)$row->sca_name,
            $details === [] ? null : implode(' · ', $details),
            $viewer->checkCan('view', $row)
                ? ['controller' => 'Members', 'action' => 'view', $row->id, 'plugin' => null]
                : null,
        );
    }
}
