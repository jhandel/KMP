<?php
declare(strict_types=1);

namespace Reports\Model\Table;

use App\Model\Table\BaseTable;
use Reports\Model\Entity\SubmissionRecipient;

/**
 * The record of who was told about each submission (`reports_submission_recipients`).
 *
 * @method \Reports\Model\Entity\SubmissionRecipient newEmptyEntity()
 */
class SubmissionRecipientsTable extends BaseTable
{
    /**
     * @inheritDoc
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable('reports_submission_recipients');
        $this->setPrimaryKey('id');
        $this->setEntityClass(SubmissionRecipient::class);

        $this->addBehavior('Timestamp', ['events' => ['Model.beforeSave' => ['created' => 'new']]]);

        $this->setDisplayField('id');

        $this->belongsTo('Submissions', [
            'className' => 'Reports.Submissions',
            'foreignKey' => 'submission_id',
            'joinType' => 'INNER',
        ]);
        $this->belongsTo('Offices', [
            'className' => 'Officers.Offices',
            'foreignKey' => 'office_id',
        ]);
        $this->belongsTo('Branches', [
            'className' => 'Branches',
            'foreignKey' => 'branch_id',
        ]);
        $this->belongsTo('Members', [
            'className' => 'Members',
            'foreignKey' => 'member_id',
        ]);
    }
}
