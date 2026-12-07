<?php
declare(strict_types=1);

namespace Reports\Services;

use App\Services\Search\NamedListSearchProvider;
use Cake\Datasource\EntityInterface;
use Cake\ORM\Query\SelectQuery;

/**
 * Report forms, for members who may use the Report Forms list.
 *
 * Matches name and category only. Recipients, filing rules, and routing are never selected.
 */
final class ReportFormSearchProvider extends NamedListSearchProvider
{
    /**
     * @inheritDoc
     */
    public function key(): string
    {
        return 'report-forms';
    }

    /**
     * @inheritDoc
     */
    public function label(): string
    {
        return __('Report forms');
    }

    /**
     * @inheritDoc
     */
    public function icon(): string
    {
        return 'forms';
    }

    /**
     * @inheritDoc
     */
    public function module(): ?string
    {
        return 'Reports';
    }

    /**
     * @inheritDoc
     */
    protected function tableAlias(): string
    {
        return 'Reports.Forms';
    }

    /**
     * @inheritDoc
     */
    protected function fields(): array
    {
        return ['name', 'category'];
    }

    /**
     * @inheritDoc
     */
    protected function route(): array
    {
        return ['plugin' => 'Reports', 'controller' => 'Forms'];
    }

    /**
     * @inheritDoc
     */
    protected function related(SelectQuery $query): SelectQuery
    {
        return $query->select(['Forms.retired_at']);
    }

    /**
     * @inheritDoc
     */
    protected function subtitle(EntityInterface $row): ?string
    {
        $details = array_filter([
            $row->get('category'),
            $row->get('retired_at') !== null ? __('Retired') : null,
        ]);

        return $details === [] ? null : implode(' · ', $details);
    }
}
