<?php
declare(strict_types=1);

namespace Officers\Services;

use App\Model\Entity\Warrant;
use Cake\I18n\DateTime;
use Cake\ORM\Locator\LocatorAwareTrait;
use Officers\Model\Entity\Officer;

/**
 * Lookups behind the Emergency Replacement (ER) rules: who is the office's warranted primary, and who is its ER.
 */
class EmergencyReplacementAccess
{
    use LocatorAwareTrait;

    /**
     * Whether the member is the current primary officer of the office at the branch, with a current warrant
     * when the office requires one.
     */
    public function isWarrantedPrimary(int $memberId, int $officeId, int $branchId): bool
    {
        $officers = $this->fetchTable('Officers.Officers');
        $primary = $officers->find('current')
            ->contain(['Offices' => fn($q) => $q->select(['id', 'requires_warrant'])])
            ->where([
                'Officers.member_id' => $memberId,
                'Officers.office_id' => $officeId,
                'Officers.branch_id' => $branchId,
                'Officers.status' => Officer::CURRENT_STATUS,
                'Officers.is_emergency_replacement' => false,
            ])
            ->first();
        if ($primary === null) {
            return false;
        }
        if (!$primary->office->requires_warrant) {
            return true;
        }
        $now = DateTime::now();

        return $this->fetchTable('Warrants')->exists([
            'entity_type' => 'Officers.Officers',
            'entity_id' => $primary->id,
            'member_id' => $memberId,
            'status' => Warrant::CURRENT_STATUS,
            'start_on <=' => $now,
            'OR' => ['expires_on IS' => null, 'expires_on >=' => $now],
        ]);
    }

    /**
     * The office's current or upcoming ER at the branch, if any.
     */
    public function currentEmergencyReplacement(int $officeId, int $branchId): ?Officer
    {
        /** @var \Officers\Model\Entity\Officer|null */
        return $this->fetchTable('Officers.Officers')->find()
            ->contain(['Members' => fn($q) => $q->select(['id', 'sca_name'])])
            ->where([
                'Officers.office_id' => $officeId,
                'Officers.branch_id' => $branchId,
                'Officers.is_emergency_replacement' => true,
                'Officers.status IN' => [Officer::CURRENT_STATUS, Officer::UPCOMING_STATUS],
            ])
            ->orderBy(['Officers.start_on' => 'ASC'])
            ->first();
    }
}
