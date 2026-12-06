<?php
declare(strict_types=1);

namespace Reports\Controller;

use Cake\Http\Exception\BadRequestException;
use Cake\Http\Response;
use Cake\Routing\Router;
use Reports\Model\Entity\Form;
use Reports\Model\Entity\Schedule;
use Reports\Services\PickerOptions;

/**
 * Schedules of a report form (the designer's "When it's due" tab). Changing a schedule needs the same
 * rights as editing its form.
 *
 * @property \Reports\Model\Table\SchedulesTable $Schedules
 */
class SchedulesController extends AppController
{
    /**
     * Add a schedule to a form.
     *
     * @param string|null $formId Form id.
     * @return \Cake\Http\Response|null|void
     */
    public function add(?string $formId = null)
    {
        $form = $this->loadForm($formId);
        $this->Authorization->authorize($form, 'edit');
        $schedule = $this->Schedules->newEntity(
            ['cadence' => 'monthly', 'period_anchor_month' => 1, 'stand_in_policy' => 'upline_only', 'active' => true],
            ['validate' => false],
        );
        $schedule->form_id = $form->id;

        if ($this->request->is('post')) {
            $schedule = $this->Schedules->patchEntity($schedule, $this->scheduleData());
            if (!$form->isRetired() && $this->Schedules->save($schedule)) {
                $this->Flash->success(__('The schedule was added.'));

                return $this->redirect($this->designerUrl($form));
            }
            $this->Flash->error($form->isRetired()
                ? __('A retired form can\'t get new schedules.')
                : __('The schedule could not be saved. Check the highlighted fields.'));
        }

        $this->renderEditor($form, $schedule);
    }

    /**
     * Change a schedule.
     *
     * @param string|null $id Schedule id.
     * @return \Cake\Http\Response|null|void
     */
    public function edit(?string $id = null)
    {
        $schedule = $this->loadSchedule($id);
        $form = $this->loadForm((string)$schedule->form_id);
        $this->Authorization->authorize($form, 'edit');

        if ($this->request->is(['post', 'put', 'patch'])) {
            $schedule = $this->Schedules->patchEntity($schedule, $this->scheduleData());
            if ($this->Schedules->save($schedule)) {
                $this->Flash->success(__('The schedule was saved. Reports already open keep their dates.'));

                return $this->redirect($this->designerUrl($form));
            }
            $this->Flash->error(__('The schedule could not be saved. Check the highlighted fields.'));
        }

        $this->renderEditor($form, $schedule);
    }

    /**
     * Remove a schedule. Reports already created for it are kept.
     *
     * @param string|null $id Schedule id.
     */
    public function delete(?string $id = null): ?Response
    {
        $this->request->allowMethod(['post', 'delete']);
        $schedule = $this->loadSchedule($id);
        $form = $this->loadForm((string)$schedule->form_id);
        $this->Authorization->authorize($form, 'edit');
        if ($this->Schedules->delete($schedule)) {
            $this->Flash->success(__('The schedule was removed. Reports already created for it are kept.'));
        } else {
            $this->Flash->error(__('The schedule could not be removed.'));
        }

        return $this->redirect($this->designerUrl($form));
    }

    /**
     * Excuse a branch from a schedule, with a reason and an optional end date.
     *
     * @param string|null $id Schedule id.
     */
    public function exempt(?string $id = null): ?Response
    {
        $this->request->allowMethod(['post']);
        $schedule = $this->loadSchedule($id);
        $form = $this->loadForm((string)$schedule->form_id);
        $this->Authorization->authorize($form, 'edit');
        $exemptions = $this->fetchTable('Reports.ScheduleExemptions');
        $exemption = $exemptions->newEntity([
            'branch_id' => $this->request->getData('branch_id'),
            'reason' => trim((string)$this->request->getData('reason')),
            'until' => $this->request->getData('until') ?: null,
        ]);
        $exemption->schedule_id = $schedule->id;
        if ($exemptions->save($exemption)) {
            $this->Flash->success(__(
                'The branch is excused. Reports already created stay until they are filed or excused.',
            ));
        } else {
            $messages = [];
            foreach ($exemption->getErrors() as $errors) {
                $messages = array_merge($messages, array_values($errors));
            }
            $this->Flash->error(__('The branch was not excused: {0}', implode(' ', $messages)));
        }

        return $this->redirect($this->designerUrl($form));
    }

    /**
     * Remove a branch's exemption, so the schedule expects reports there again.
     *
     * @param string|null $id Exemption id.
     */
    public function removeExemption(?string $id = null): ?Response
    {
        $this->request->allowMethod(['post', 'delete']);
        if ($id === null || !ctype_digit($id)) {
            throw new BadRequestException();
        }
        $exemptions = $this->fetchTable('Reports.ScheduleExemptions');
        $exemption = $exemptions->get((int)$id);
        $schedule = $this->loadSchedule((string)$exemption->schedule_id);
        $form = $this->loadForm((string)$schedule->form_id);
        $this->Authorization->authorize($form, 'edit');
        $exemptions->delete($exemption);
        $this->Flash->success(__('The exemption was removed.'));

        return $this->redirect($this->designerUrl($form));
    }

    /**
     * Shared add/edit page.
     */
    private function renderEditor(Form $form, Schedule $schedule): void
    {
        $this->set([
            'form' => $form,
            'schedule' => $schedule,
            'offices' => (new PickerOptions())->offices(),
            'cadences' => Schedule::CADENCES,
            'standInPolicies' => Schedule::STAND_IN_POLICIES,
            'uplineNotices' => Schedule::UPLINE_NOTICES,
        ]);
        $this->viewBuilder()->setTemplate('edit');
    }

    /**
     * Editable schedule fields from the request.
     *
     * @return array<string, mixed>
     */
    private function scheduleData(): array
    {
        $data = [];
        foreach (
            [
                'office_id', 'cadence', 'period_anchor_month', 'due_offset_days', 'todo_lead_days',
                'allow_deputies', 'stand_in_policy', 'vacancy_grace_months', 'upline_notice', 'starts_on',
                'ends_on', 'active',
            ] as $field
        ) {
            $value = $this->request->getData($field);
            if ($value !== null) {
                $data[$field] = $value;
            }
        }
        $reminders = $this->request->getData('reminder_days_text');
        if ($reminders !== null) {
            $data['reminder_days'] = self::parseReminderDays((string)$reminders);
        }

        return $data;
    }

    /**
     * Reminder days typed as "3, 0, -7": whole numbers, or the raw parts when one isn't, so validation can
     * say so. Empty means no extra reminders.
     *
     * @return list<int|string>|null
     */
    public static function parseReminderDays(string $text): ?array
    {
        $parts = array_values(array_filter(array_map('trim', explode(',', $text)), fn($p) => $p !== ''));
        if ($parts === []) {
            return null;
        }
        $days = array_map(fn(string $p) => preg_match('/^-?\d+$/', $p) ? (int)$p : $p, $parts);
        $days = array_values(array_unique($days, SORT_REGULAR));
        usort($days, fn($a, $b) => is_int($a) && is_int($b) ? $b <=> $a : 0);

        return $days;
    }

    /**
     * Load a form by id.
     */
    private function loadForm(?string $id): Form
    {
        if ($id === null || !ctype_digit($id)) {
            throw new BadRequestException();
        }

        return $this->fetchTable('Reports.Forms')->get((int)$id, contain: ['Departments']);
    }

    /**
     * Load a schedule by id.
     */
    private function loadSchedule(?string $id): Schedule
    {
        if ($id === null || !ctype_digit($id)) {
            throw new BadRequestException();
        }

        return $this->Schedules->get((int)$id);
    }

    /**
     * Designer URL on the "When it's due" tab.
     */
    private function designerUrl(Form $form): string
    {
        return Router::url([
            'controller' => 'Forms',
            'action' => 'view',
            $form->id,
            '?' => ['tab' => 'schedules'],
        ]);
    }
}
