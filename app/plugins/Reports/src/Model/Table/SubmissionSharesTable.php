<?php
declare(strict_types=1);

namespace Reports\Model\Table;

use App\Model\Table\BaseTable;
use Reports\Model\Entity\SubmissionShare;

/**
 * Members told about a report by its people (`reports_submission_shares`), one row per report and member.
 *
 * @method \Reports\Model\Entity\SubmissionShare newEmptyEntity()
 */
class SubmissionSharesTable extends BaseTable
{
    /**
     * @inheritDoc
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable('reports_submission_shares');
        $this->setPrimaryKey('id');
        $this->setEntityClass(SubmissionShare::class);

        $this->addBehavior('Timestamp', ['events' => ['Model.beforeSave' => ['created' => 'new']]]);

        $this->setDisplayField('id');

        $this->belongsTo('Submissions', [
            'className' => 'Reports.Submissions',
            'foreignKey' => 'submission_id',
            'joinType' => 'INNER',
        ]);
        $this->belongsTo('Members', [
            'className' => 'Members',
            'foreignKey' => 'member_id',
            'joinType' => 'INNER',
        ]);
        $this->belongsTo('AddedByMembers', [
            'className' => 'Members',
            'foreignKey' => 'added_by',
            'propertyName' => 'added_by_member',
        ]);
    }
}
