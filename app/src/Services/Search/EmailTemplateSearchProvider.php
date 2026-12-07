<?php
declare(strict_types=1);

namespace App\Services\Search;

use App\Model\Entity\Member;
use Cake\Datasource\EntityInterface;

/**
 * Email templates, for members who may use the Email Templates list.
 *
 * Matches name and slug only; subjects and bodies are never searched.
 */
final class EmailTemplateSearchProvider extends NamedListSearchProvider
{
    /**
     * @inheritDoc
     */
    public function key(): string
    {
        return 'email-templates';
    }

    /**
     * @inheritDoc
     */
    public function label(): string
    {
        return __('Email templates');
    }

    /**
     * @inheritDoc
     */
    public function icon(): string
    {
        return 'mail';
    }

    /**
     * @inheritDoc
     */
    protected function tableAlias(): string
    {
        return 'EmailTemplates';
    }

    /**
     * @inheritDoc
     */
    protected function fields(): array
    {
        return ['name', 'slug'];
    }

    /**
     * @inheritDoc
     */
    protected function route(): array
    {
        return ['plugin' => null, 'controller' => 'EmailTemplates'];
    }

    /**
     * @inheritDoc
     */
    protected function subtitle(EntityInterface $row): ?string
    {
        return $row->get('name') ? (string)$row->get('slug') : null;
    }

    /**
     * The view page checks `view` on the table as well as on the template.
     */
    protected function mayOpen(Member $viewer, EntityInterface $row): bool
    {
        return $viewer->checkCan('view', $this->fetchTable('EmailTemplates')) && $viewer->checkCan('view', $row);
    }
}
