<?php
declare(strict_types=1);

namespace Awards\Services;

use App\Services\Search\NamedListSearchProvider;
use Cake\Datasource\EntityInterface;
use Cake\ORM\Query\SelectQuery;

/** Bestowal to-do templates, for members who may use the Bestowal To-Do Templates list. */
final class BestowalTodoTemplateSearchProvider extends NamedListSearchProvider
{
    /**
     * @inheritDoc
     */
    public function key(): string
    {
        return 'bestowal-todo-templates';
    }

    /**
     * @inheritDoc
     */
    public function label(): string
    {
        return __('Bestowal to-do templates');
    }

    /**
     * @inheritDoc
     */
    public function icon(): string
    {
        return 'checklist';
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
        return 'Awards.BestowalTodoTemplates';
    }

    /**
     * @inheritDoc
     */
    protected function fields(): array
    {
        return ['name'];
    }

    /**
     * @inheritDoc
     */
    protected function route(): array
    {
        return ['plugin' => 'Awards', 'controller' => 'BestowalTodoTemplates'];
    }

    /**
     * @inheritDoc
     */
    protected function related(SelectQuery $query): SelectQuery
    {
        return $query->select(['BestowalTodoTemplates.is_active']);
    }

    /**
     * @inheritDoc
     */
    protected function subtitle(EntityInterface $row): ?string
    {
        return $row->get('is_active') === false ? __('Inactive') : null;
    }
}
