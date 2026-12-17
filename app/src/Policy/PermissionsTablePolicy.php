<?php
declare(strict_types=1);

namespace App\Policy;

use App\KMP\KmpIdentityInterface;
use App\Model\Entity\BaseEntity;
use Cake\ORM\Table;

/** Authorizes permission policy exports and imports. */
class PermissionsTablePolicy extends BasePolicy
{
    /**
     * Check if user can export permission policies
     *
     * Only super users can export permission policies for security purposes.
     *
     * @param \App\KMP\KmpIdentityInterface $user User
     * @param \App\Model\Entity\BaseEntity|\App\Policy\Cake\ORM\Table $entity Entity
     * @param mixed ...$optionalArgs Optional arguments
     * @return bool
     */
    public function canExportPolicies(
        KmpIdentityInterface $user,
        BaseEntity|Table $entity,
        mixed ...$optionalArgs,
    ): bool {
        return $this->_isSuperUser($user);
    }

    /**
     * Check if user can import permission policies
     *
     * Only super users can import permission policies for security purposes.
     *
     * @param \App\KMP\KmpIdentityInterface $user User
     * @param \App\Model\Entity\BaseEntity|\App\Policy\Cake\ORM\Table $entity Entity
     * @param mixed ...$optionalArgs Optional arguments
     * @return bool
     */
    public function canImportPolicies(
        KmpIdentityInterface $user,
        BaseEntity|Table $entity,
        mixed ...$optionalArgs,
    ): bool {
        return $this->_isSuperUser($user);
    }

    /**
     * Check if user can preview import
     *
     * Only super users can preview import for security purposes.
     *
     * @param \App\KMP\KmpIdentityInterface $user User
     * @param \App\Model\Entity\BaseEntity|\App\Policy\Cake\ORM\Table $entity Entity
     * @param mixed ...$optionalArgs Optional arguments
     * @return bool
     */
    public function canPreviewImport(KmpIdentityInterface $user, BaseEntity|Table $entity, mixed ...$optionalArgs): bool
    {
        return $this->_isSuperUser($user);
    }
}
