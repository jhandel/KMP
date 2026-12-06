<?php
declare(strict_types=1);

namespace Reports\Model\Table;

use App\Model\Table\BaseTable;
use Reports\Model\Entity\FormVersion;

/**
 * Versions of report forms (`reports_form_versions`).
 *
 * @method \Reports\Model\Entity\FormVersion get(mixed $primaryKey, array|string $finder = 'all', \Psr\SimpleCache\CacheInterface|string|null $cache = null, \Closure|string|null $cacheKey = null, mixed ...$args)
 * @method \Reports\Model\Entity\FormVersion newEmptyEntity()
 */
class FormVersionsTable extends BaseTable
{
    /**
     * @inheritDoc
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable('reports_form_versions');
        $this->setDisplayField('version');
        $this->setPrimaryKey('id');
        $this->setEntityClass(FormVersion::class);

        $this->addBehavior('Timestamp');
        $this->addBehavior('Muffin/Footprint.Footprint');

        $this->belongsTo('Forms', [
            'className' => 'Reports.Forms',
            'foreignKey' => 'form_id',
            'joinType' => 'INNER',
        ]);
        $this->belongsTo('PublishedByMembers', [
            'className' => 'Members',
            'foreignKey' => 'published_by',
            'propertyName' => 'published_by_member',
        ]);

        $this->setJsonColumnTypesIfPresent(['schema']);
    }
}
