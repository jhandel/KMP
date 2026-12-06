<?php
declare(strict_types=1);

namespace Reports\Policy;

use App\KMP\KmpIdentityInterface;
use App\Model\Entity\BaseEntity;
use App\Policy\BasePolicy;
use Reports\Services\FormEditorAccess;

/**
 * One report form. Viewing needs `Manage Report Forms` at any scope. Changing a form needs a Global
 * grant, or a grant plus a current office in the form's owning department at the kingdom's top
 * branch (design decision 5).
 */
class FormPolicy extends BasePolicy
{
    private ?FormEditorAccess $access = null;

    /**
     * @inheritDoc
     */
    public function canEdit(KmpIdentityInterface $user, BaseEntity $entity, ...$optionalArgs): bool
    {
        return $this->canChange($user, __FUNCTION__, $entity);
    }

    /**
     * Publish the form's draft.
     */
    public function canPublish(KmpIdentityInterface $user, BaseEntity $entity, ...$optionalArgs): bool
    {
        return $this->canChange($user, __FUNCTION__, $entity);
    }

    /**
     * Retire or restore the form.
     */
    public function canRetire(KmpIdentityInterface $user, BaseEntity $entity, ...$optionalArgs): bool
    {
        return $this->canChange($user, __FUNCTION__, $entity);
    }

    /**
     * @inheritDoc
     */
    public function canDelete(KmpIdentityInterface $user, BaseEntity $entity, ...$optionalArgs): bool
    {
        return $this->canChange($user, __FUNCTION__, $entity);
    }

    /**
     * Change how long reports of the form are kept. Shortening a period removes data from reports already
     * filed, so it needs a Global `Manage Report Forms` grant (design section 11).
     */
    public function canChangeRetention(KmpIdentityInterface $user, BaseEntity $entity, ...$optionalArgs): bool
    {
        return $this->_hasPolicy($user, 'canEdit', $entity)
            && $this->_getBranchIdsForPolicy($user, 'canEdit') === null;
    }

    /**
     * Whether a member without a Global grant may still own forms of this department.
     */
    public function canUseDepartment(
        KmpIdentityInterface $user,
        ?int $departmentId,
        string $policyMethod = 'canEdit',
    ): bool {
        if ($this->_getBranchIdsForPolicy($user, $policyMethod) === null) {
            return true;
        }

        return $departmentId !== null
            && in_array($departmentId, $this->access()->headedDepartmentIds((int)$user->getIdentifier()), true);
    }

    /**
     * The permission check plus department ownership.
     */
    private function canChange(KmpIdentityInterface $user, string $method, BaseEntity $form): bool
    {
        if (!$this->_hasPolicy($user, $method, $form)) {
            return false;
        }
        $departmentId = $form->get('department_id');

        return $this->canUseDepartment($user, $departmentId === null ? null : (int)$departmentId, $method);
    }

    /**
     * Lazily created department-head lookup.
     */
    private function access(): FormEditorAccess
    {
        return $this->access ??= new FormEditorAccess();
    }
}
