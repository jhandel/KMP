<?php
declare(strict_types=1);

namespace Awards\Services;

use App\Services\Search\NamedListSearchProvider;

/** Award domains, for members who may use the Award Domains list. */
final class DomainSearchProvider extends NamedListSearchProvider
{
    /**
     * @inheritDoc
     */
    public function key(): string
    {
        return 'award-domains';
    }

    /**
     * @inheritDoc
     */
    public function label(): string
    {
        return __('Award domains');
    }

    /**
     * @inheritDoc
     */
    public function icon(): string
    {
        return 'world';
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
        return 'Awards.Domains';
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
        return ['plugin' => 'Awards', 'controller' => 'Domains'];
    }
}
