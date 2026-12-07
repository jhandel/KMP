<?php
declare(strict_types=1);

namespace App\Services\Search;

use App\KMP\TimezoneHelper;
use App\Model\Entity\Member;
use App\Model\Entity\Warrant;
use Cake\Datasource\EntityInterface;
use Cake\I18n\DateTime;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\Table;
use DateTimeZone;

/**
 * Pending, current, and upcoming warrants, as the Warrants list shows them.
 *
 * That list checks `index` on the table and on a warrant, and applies no row scope. The
 * revocation reason is never searched or shown. Warrants have no page of their own, so a
 * result links to its roster, or to the member when the roster cannot be opened.
 */
final class WarrantSearchProvider extends TableSearchProvider
{
    /**
     * @inheritDoc
     */
    public function key(): string
    {
        return 'warrants';
    }

    /**
     * @inheritDoc
     */
    public function label(): string
    {
        return __('Warrants');
    }

    /**
     * @inheritDoc
     */
    public function icon(): string
    {
        return 'certificate';
    }

    /**
     * @inheritDoc
     */
    protected function tableAlias(): string
    {
        return 'Warrants';
    }

    /**
     * @inheritDoc
     */
    protected function canSearch(Member $viewer, Table $table): bool
    {
        return $viewer->checkCan('index', $table) && $viewer->checkCan('index', $table->newEmptyEntity());
    }

    /**
     * @inheritDoc
     */
    protected function scope(Member $viewer, SelectQuery $query): SelectQuery
    {
        return $query;
    }

    /**
     * @inheritDoc
     */
    protected function matchQuery(Table $table, string $term, Member $viewer): SelectQuery
    {
        $today = (new DateTime('today', new DateTimeZone(TimezoneHelper::getAppTimezone() ?? 'UTC')))
            ->format('Y-m-d');
        $query = $table->find()
            ->select([
                'Warrants.id',
                'Warrants.name',
                'Warrants.status',
                'Warrants.start_on',
                'Warrants.member_id',
                'Warrants.warrant_roster_id',
            ])
            ->contain([
                'Members' => ['fields' => ['Members.id', 'Members.sca_name', 'Members.branch_id']],
                'WarrantRosters' => ['fields' => ['WarrantRosters.id', 'WarrantRosters.name']],
            ])
            ->where([
                'OR' => [
                    ['Warrants.status' => Warrant::PENDING_STATUS],
                    ['Warrants.status' => Warrant::CURRENT_STATUS, 'Warrants.expires_on >=' => $today],
                ],
            ])
            ->where([
                'OR' => [
                    $this->contains('Warrants.name', $term),
                    ...$this->scaNameContains('Members.sca_name', $term),
                ],
            ]);

        return $this->prefixFirst($query, 'Warrants.name', $term)
            ->orderBy(['Warrants.start_on' => 'DESC', 'Warrants.id' => 'DESC']);
    }

    /**
     * @inheritDoc
     */
    protected function toHit(EntityInterface $row, Member $viewer): SearchHit
    {
        assert($row instanceof Warrant);
        $status = (string)$row->status;
        if ($status === Warrant::CURRENT_STATUS && $row->start_on !== null && $row->start_on->isFuture()) {
            $status = Warrant::UPCOMING_STATUS;
        }
        $details = array_filter([$row->member?->sca_name, __($status)]);

        $url = null;
        if ($row->warrant_roster !== null && $viewer->checkCan('view', $row->warrant_roster)) {
            $url = ['controller' => 'WarrantRosters', 'action' => 'view', $row->warrant_roster->id, 'plugin' => null];
        } elseif ($row->member !== null && $viewer->checkCan('view', $row->member)) {
            $url = ['controller' => 'Members', 'action' => 'view', $row->member->id, 'plugin' => null];
        }

        return new SearchHit((string)$row->name, $details === [] ? null : implode(' · ', $details), $url);
    }
}
