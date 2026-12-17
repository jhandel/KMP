<?php
declare(strict_types=1);

// phpcs:disable Generic.Files.LineLength.TooLong

namespace Officers\Controller;

/**
 * Rosters Controller
 *
 * Manages officer roster generation and bulk warrant request processing.
 *
 * @property \Officers\Model\Table\OfficersTable $Officers
 */

use App\Model\Entity\Warrant;
use App\Model\Entity\WarrantPeriod;
use App\Services\WarrantManager\WarrantManagerInterface;
use App\Services\WarrantManager\WarrantRequest;
use Cake\I18n\DateTime;
use Cake\ORM\TableRegistry;
use Officers\Model\Entity\Officer;
use stdClass;

class RostersController extends AppController
{
    /**
     * Initialize controller.
     *
     * @return void
     */
    public function initialize(): void
    {
        parent::initialize();
        //$this->Authorization->authorizeModel('index','add','searchMembers','addPermission','deletePermission');
    }

    /**
     * Generate officer roster with eligibility validation.
     *
     * Displays officers organized by department with warrant eligibility checking.
     *
     * @return void
     */
    public function add()
    {
        $hide = false;
        $warrantOnly = false;
        $this->authorizeCurrentUrl();
        $departmentTbl = TableRegistry::getTableLocator()->get('Officers.Departments');
        $warrantPeriodsQuery = TableRegistry::getTableLocator()->get('WarrantPeriods')
            ->find()
            ->select(['id', 'start_date', 'end_date'])
            ->where(['end_date >=' => Warrant::kingdomToday()->toDateString()])
            ->all();
        $warrantPeriods = ['-1' => 'Select Warrant Period'];
        $warrantPeriod = null;
        $department = null;
        foreach ($warrantPeriodsQuery as $warrantPeriod) {
            $warrantPeriods[$warrantPeriod->id] = $warrantPeriod->name;
        }

        $departmentsData = [];
        $warrantPeriodObj = null;
        if ($this->request->getQuery('warrantPeriod')) {
            $hide = $this->request->getQuery('hide');
            $department = $this->request->getQuery('department');
            $warrantPeriod = $this->request->getQuery('warrantPeriod');
            $warrantPeriodObj = TableRegistry::getTableLocator()->get('WarrantPeriods')->get($warrantPeriod);
            $deptTempQuery = $departmentTbl->find('all')
                ->where(['id ' => $department])
                ->contain([
                    'Offices' => function ($q) use ($warrantOnly) {
                        $q = $q->select(['id', 'name', 'department_id', 'requires_warrant'])
                            ->where(['requires_warrant' => 1]);

                        return $q;
                    },
                    'Offices.Officers' => function ($q) use ($warrantPeriodObj) {
                        return $q->where([
                            'Officers.status IN' => [Officer::CURRENT_STATUS, Officer::UPCOMING_STATUS],
                            'or' => [
                                'Officers.expires_on >=' => $warrantPeriodObj->start_date,
                                'Officers.expires_on IS' => null,
                            ],
                        ]);
                    },
                    'Offices.Officers.Warrants' => fn($q) => $q->where([
                        'Warrants.status' => Warrant::CURRENT_STATUS,
                        'Warrants.expires_on >=' => $warrantPeriodObj->start_date,
                    ]),
                    'Offices.Officers.Members' => function ($q) {
                        return $q->select([
                            'membership_number',
                            'sca_name',
                            'id',
                            'membership_expires_on',
                            'first_name',
                            'last_name',
                            'email_address',
                            'phone_number',
                            'street_address',
                            'city',
                            'state',
                            'zip',
                            'warrantable',
                            'status',
                            'birth_month',
                            'birth_year',
                        ]);
                    },
                    'Offices.Officers.Branches' => function ($q) {
                        return $q->select(['name']);
                    },
                    'Offices.Officers.Offices' => function ($q) {
                        return $q->select(['name']);
                    },
                ]);
            $deptTempData = $deptTempQuery->all();
            //organize the data so we can display it in the view departmentData should have the department name, id, and then an array of officers called dept_officers
            foreach ($deptTempData as $dept) {
                $deptData = new stdClass();
                $deptData->name = $dept->name;
                $deptData->id = $dept->id;
                $deptData->dept_officers = [];
                $deptData->hasDanger = false;
                foreach ($dept->offices as $office) {
                    foreach ($office->officers as $officer) {
                        [$start, $end] = $this->warrantDates($officer, $warrantPeriodObj);
                        $officer->new_warrant_exp_date = $end;
                        $officer->new_warrant_start_date = $start;
                        $issues = [];
                        if ($start > $end) {
                            $issues[] = __('Assignment outside this period');
                        } elseif ($officer->member->membership_expires_on?->toDateString() < $start->toDateString()) {
                            $issues[] = __('Membership expires before the warrant starts');
                        }
                        foreach ($officer->warrants as $warrant) {
                            if (
                                $warrant->member_id === $officer->member_id
                                && $warrant->member_role_id === $officer->granted_member_role_id
                                && $warrant->coversPeriod($start, $end)
                            ) {
                                $issues[] = __('Already covered by an approved warrant');
                                break;
                            }
                        }
                        $officer->start_date_message = $issues;
                        $officer->danger = $issues !== [];
                        if (!$officer->member->warrantable) {
                            $officer->danger = true;
                            $officer->warrant_message = $officer->member->getNonWarrantableReasons();
                        }
                        $deptData->dept_officers[] = $officer;
                        if ($officer->danger) {
                            $deptData->hasDanger = true;
                        }
                    }
                }
                //now lets sort the $deptData->dept_officers by branch name and then office name
                usort($deptData->dept_officers, function ($a, $b) {
                    if ($a->branch->name == $b->branch->name) {
                        return $a->office->name <=> $b->office->name;
                    }

                    return $a->branch->name <=> $b->branch->name;
                });
                $departmentsData[] = $deptData;
            }
        }
        $departmentQuery = $departmentTbl->find()->orderBy(['name' => 'ASC']);
        $departmentList = ['-1' => 'Select Department'];
        foreach ($departmentQuery as $dept) {
            $departmentList[$dept->id] = $dept->name;
        }
        $this->set(compact('department', 'departmentList', 'departmentsData', 'hide', 'warrantPeriod', 'warrantPeriods'));
    }

    /** Intersect the chosen period with the office term for both preview and submission. */
    private function warrantDates(Officer $officer, WarrantPeriod $period): array
    {
        $start = new DateTime($period->start_date->toDateString());
        $end = new DateTime($period->end_date->toDateString());

        return [
            $officer->start_on !== null ? max($start, $officer->start_on->startOfDay()) : $start,
            $officer->expires_on !== null ? min($end, $officer->expires_on->startOfDay()) : $end,
        ];
    }

    /**
     * Create bulk warrant requests from selected officers.
     *
     * @param \App\Services\WarrantManager\WarrantManagerInterface $warrantManager Warrant service
     * @return \Cake\Http\Response Redirects to warrant roster view
     */
    public function createRoster(WarrantManagerInterface $warrantManager)
    {
        $this->authorizeCurrentUrl();
        $this->request->allowMethod(['post']);
        $data = $this->request->getData();
        $officerTbl = TableRegistry::getTableLocator()->get('Officers.Officers');
        $department = TableRegistry::getTableLocator()->get('Officers.Departments')->get($data['department']);
        $warrantPeriod = TableRegistry::getTableLocator()->get('WarrantPeriods')->get($data['warrantPeriod']);
        $selectedOfficerIds = array_values(array_unique(array_map('intval', (array)$data['check_list'])));
        $officers = $officerTbl->find()
            ->where([
                'Officers.id IN' => $selectedOfficerIds,
            ])
            ->contain([
                'Offices',
                'Branches',
                'Members' => function ($q) {
                    return $q->select(['id', 'warrantable', 'membership_expires_on']);
                },
            ])
            ->all();
        $warrants = [];
        $user = $this->Authentication->getIdentity();
        if ($officers->count() !== count($selectedOfficerIds)) {
            $this->Flash->error(__('One or more selected officers could not be found.'));

            return $this->redirect($this->referer());
        }
        foreach ($officers as $officer) {
            if (!$user->checkCan('requestWarrant', $officer)) {
                $this->Flash->error(__('You are not authorized to create warrants for one or more selected officers.'));

                return $this->redirect($this->referer());
            }
            [$startOn, $endOn] = $this->warrantDates($officer, $warrantPeriod);
            if ($startOn > $endOn) {
                $this->Flash->error(__('One or more assignments fall outside this warrant period.'));

                return $this->redirect($this->referer());
            }
            $warrants[] = new WarrantRequest(
                'Renewal: ' . $officer->branch->name . ' '
                    . Officer::labelOfficeName($officer->office->name, $officer->is_emergency_replacement),
                'Officers.Officers',
                $officer->id,
                $user->id,
                $officer->member_id,
                $startOn,
                $endOn,
                $officer->granted_member_role_id,
            );
        }
        if ($warrants === []) {
            $this->Flash->error(__('You are not authorized to create warrants for the selected officers.'));

            return $this->redirect($this->referer());
        }
        $wmResult = $warrantManager->request("$department->name roster for " . $warrantPeriod->name, '', $warrants, $user->id);
        if (!$wmResult->success) {
            $this->Flash->error($wmResult->reason);

            return $this->redirect($this->referer());
        }
        $this->Flash->success('Roster Created');

        return $this->redirect(['plugin' => null, 'controller' => 'warrant-rosters', 'action' => 'view', $wmResult->data]);
    }
}
