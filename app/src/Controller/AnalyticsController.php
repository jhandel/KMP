<?php
declare(strict_types=1);

namespace App\Controller;

use App\Model\Entity\Member;
use App\Services\MemberPrivacy;
use Cake\Http\Exception\BadRequestException;
use Cake\I18n\Date;
use Cake\I18n\DateTime;

class AnalyticsController extends AppController
{
    private const MEMBER_FIELDS = [
        'id', 'sca_name', 'membership_number', 'membership_expires_on',
        'branch_id', 'parent_id', 'birth_year', 'birth_month',
    ];

    /**
     * Roles list.
     */
    public function rolesList()
    {
        $this->authorizeCurrentUrl();
        $validOn = $this->validOn();
        $roles = $this->fetchTable('Roles')->find()
            ->select(['id', 'name'])
            ->contain([
                'MemberRoles' => fn($q) => $q->find('current', effectiveDate: $validOn),
                'MemberRoles.Members' => fn($q) => $q->select(self::MEMBER_FIELDS),
                'MemberRoles.ApprovedBy' => fn($q) => $q->select(['sca_name', 'id']),
                'MemberRoles.Members.Branches' => fn($q) => $q->select(['name']),
            ])
            ->all();
        foreach ($roles as $role) {
            foreach ($role->member_roles as $assignment) {
                $assignment->member = $this->rosterMember($assignment->member);
            }
        }
        $this->set(compact('roles', 'validOn'));
    }

    /**
     * Permissions warrants roster.
     */
    public function permissionsWarrantsRoster()
    {
        $this->authorizeCurrentUrl();
        $validOn = $this->validOn();
        $hide = filter_var($this->request->getQuery('hide'), FILTER_VALIDATE_BOOLEAN);
        $permissions = $this->fetchTable('Permissions')->find()
            ->contain([
                'Roles.MemberRoles' => fn($q) => $q->find('current', effectiveDate: $validOn)
                    ->select(['role_id', 'member_id', 'id']),
                'Roles.MemberRoles.Members' => fn($q) => $q->select([
                    ...self::MEMBER_FIELDS,
                    'first_name', 'last_name', 'email_address', 'phone_number',
                    'street_address', 'city', 'state', 'zip',
                ]),
                'Roles.MemberRoles.Members.Branches' => fn($q) => $q->select(['name']),
            ])
            ->where(['requires_warrant' => true])
            ->orderBy('name')
            ->all();

        $day = new Date($validOn);
        $permissionsRoster = [];
        foreach ($permissions as $permission) {
            $users = [];
            foreach ($permission->roles as $role) {
                foreach ($role->member_roles as $assignment) {
                    $member = $this->rosterMember($assignment->member);
                    // A private expiry date must not change the visible list when the filter is toggled.
                    if ($hide && $member->membership_expires_on !== null && $member->membership_expires_on < $day) {
                        continue;
                    }
                    $users[$member->id] = $member;
                }
            }
            usort($users, static fn($a, $b) => strcmp($a->sca_name, $b->sca_name));
            $permissionsRoster[$permission->name] = $users;
        }
        $this->set(compact('permissionsRoster', 'validOn', 'hide'));
    }

    /**
     * Restrict the displayed data for each member independently of access to the page.
     */
    private function rosterMember(Member $member): Member
    {
        $viewer = $this->request->getAttribute('identity');

        return MemberPrivacy::listRow($member, $viewer !== null && $viewer->can('viewPii', $member));
    }

    /**
     * Use the selected day's last instant, excluding assignments which start tomorrow.
     */
    private function validOn(): DateTime
    {
        $value = $this->request->getQuery('validOn');
        if ($value === null || $value === '') {
            return DateTime::now()->endOfDay();
        }
        if (
            !is_string($value) || !preg_match('/^(\\d{4})-(\\d{2})-(\\d{2})$/D', $value, $parts)
            || !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1])
        ) {
            throw new BadRequestException(__('Choose a valid date.'));
        }

        return (new DateTime($value))->endOfDay();
    }
}
