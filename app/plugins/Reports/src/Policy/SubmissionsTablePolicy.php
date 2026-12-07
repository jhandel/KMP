<?php
declare(strict_types=1);

namespace Reports\Policy;

use App\KMP\KmpIdentityInterface;
use App\Model\Entity\BaseEntity;
use App\Policy\BasePolicy;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\Table;
use Reports\Model\Entity\Submission;
use Reports\Services\OversightScope;
use Reports\Services\ReportSharing;

/**
 * Lists of reports. Uses the same readers as {@see SubmissionPolicy}.
 */
class SubmissionsTablePolicy extends BasePolicy
{
    /**
     * Limit a submissions query to reports the member may read (except reports they can file but did not
     * start, which the Reports page lists separately).
     *
     * @param \Cake\ORM\Query\SelectQuery $query Submissions query.
     */
    public function scopeIndex(KmpIdentityInterface $user, $query): SelectQuery
    {
        $scope = new OversightScope();
        $visible = $scope->conditions($user, 'Submissions');
        if ($visible === null) {
            return $query;
        }

        $visible = array_merge(
            $visible,
            $scope->ownConditions($user, 'Submissions'),
            (new ReportSharing())->conditions($user, 'Submissions', $scope),
        );
        $or = [['Submissions.submitted_by_member_id' => (int)$user->getIdentifier()]];
        $or[] = ['Submissions.status !=' => Submission::STATUS_DRAFT, 'OR' => $visible];

        return $query->where(['OR' => $or]);
    }

    /**
     * The reports list and its grid data and answer export.
     *
     * @param \Cake\ORM\Query\SelectQuery $query Submissions query.
     */
    public function scopeGridData(KmpIdentityInterface $user, $query): SelectQuery
    {
        return $this->scopeIndex($user, $query);
    }

    /**
     * Grid CSV: any member, of the rows the scope gives them.
     *
     * @param \Cake\ORM\Table|\App\Model\Entity\BaseEntity $entity Submissions table.
     */
    public function canExport(KmpIdentityInterface $user, BaseEntity|Table $entity, ...$optionalArgs): bool
    {
        return true;
    }

    /**
     * @param \Cake\ORM\Query\SelectQuery $query Submissions query.
     */
    public function scopeExportAnswers(KmpIdentityInterface $user, $query): SelectQuery
    {
        return $this->scopeIndex($user, $query);
    }
}
