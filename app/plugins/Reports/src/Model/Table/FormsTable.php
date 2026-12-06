<?php
declare(strict_types=1);

namespace Reports\Model\Table;

use App\Model\Table\BaseTable;
use Cake\Datasource\EntityInterface;
use Cake\Event\EventInterface;
use Cake\ORM\RulesChecker;
use Cake\Utility\Text;
use Cake\Validation\Validator;
use Reports\Model\Entity\Form;

/**
 * Report forms (`reports_forms`).
 *
 * @method \Reports\Model\Entity\Form get(mixed $primaryKey, array|string $finder = 'all', \Psr\SimpleCache\CacheInterface|string|null $cache = null, \Closure|string|null $cacheKey = null, mixed ...$args)
 * @method \Reports\Model\Entity\Form newEmptyEntity()
 */
class FormsTable extends BaseTable
{
    /**
     * @inheritDoc
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable('reports_forms');
        $this->setDisplayField('name');
        $this->setPrimaryKey('id');
        $this->setEntityClass(Form::class);

        $this->addBehavior('Timestamp');
        $this->addBehavior('Muffin/Footprint.Footprint');

        $this->belongsTo('Departments', [
            'className' => 'Officers.Departments',
            'foreignKey' => 'department_id',
        ]);
        $this->hasMany('Schedules', [
            'className' => 'Reports.Schedules',
            'foreignKey' => 'form_id',
        ]);
        $this->belongsTo('CurrentVersions', [
            'className' => 'Reports.FormVersions',
            'foreignKey' => 'current_version_id',
            'propertyName' => 'current_version',
        ]);
        $this->hasMany('FormVersions', [
            'className' => 'Reports.FormVersions',
            'foreignKey' => 'form_id',
            'sort' => ['FormVersions.version' => 'DESC'],
            'dependent' => true,
            'cascadeCallbacks' => false,
        ]);

        $this->setJsonColumnTypesIfPresent(['retention', 'filing_rules', 'anchor', 'route_to', 'extra_recipients']);
    }

    /**
     * @inheritDoc
     */
    public function validationDefault(Validator $validator): Validator
    {
        return $validator
            ->scalar('name')
            ->maxLength('name', 255)
            ->requirePresence('name', 'create')
            ->notEmptyString('name', __('Give the form a name.'))
            ->scalar('description')
            ->maxLength('description', 5000)
            ->allowEmptyString('description')
            ->scalar('category')
            ->maxLength('category', 100)
            ->allowEmptyString('category')
            ->integer('department_id')
            ->allowEmptyString('department_id');
    }

    /**
     * @inheritDoc
     */
    public function buildRules(RulesChecker $rules): RulesChecker
    {
        $rules->add(
            fn(EntityInterface $form): bool => !$this->exists(array_filter([
                'LOWER(Forms.name)' => mb_strtolower(trim((string)$form->get('name'))),
                'Forms.id !=' => $form->isNew() ? null : $form->get('id'),
            ], fn($value) => $value !== null)),
            'uniqueName',
            ['errorField' => 'name', 'message' => __('Another form already has this name.')],
        );
        $rules->add($rules->existsIn('department_id', 'Departments'), [
            'errorField' => 'department_id',
            'message' => __('Choose an existing department.'),
        ]);

        return $rules;
    }

    /**
     * Give a new form a unique slug from its name. The slug never changes afterwards.
     *
     * @param \Cake\Event\EventInterface $event Event.
     * @param \Cake\Datasource\EntityInterface $entity Form.
     */
    public function beforeSave(EventInterface $event, EntityInterface $entity): void
    {
        if (!$entity->isNew() || $entity->get('slug')) {
            return;
        }
        $base = substr(Text::slug(mb_strtolower((string)$entity->get('name'))), 0, 100) ?: 'form';
        $slug = $base;
        $n = 2;
        while ($this->exists(['slug' => $slug])) {
            $slug = $base . '-' . $n++;
        }
        $entity->set('slug', $slug);
    }
}
