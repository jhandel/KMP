<?php
declare(strict_types=1);

namespace Reports\Controller;

use App\Model\Entity\GatheringActivity;
use Cake\Http\Exception\BadRequestException;
use Cake\Http\Response;
use Cake\Routing\Router;
use Reports\Model\Entity\Form;
use Reports\Model\Entity\Trigger;
use Reports\Services\PickerOptions;
use Reports\Services\TriggerSync;

/**
 * Reports expected after gatherings (the designer's "After gatherings" tab). Changing a trigger needs the same
 * rights as editing its form. Gatherings are reconciled straight away, so the change shows on their Reports tabs.
 *
 * @property \Reports\Model\Table\TriggersTable $Triggers
 */
class TriggersController extends AppController
{
    /** Office choices per list: tried in this order at the report's branch and each branch above. */
    public const OFFICE_SLOTS = 3;

    /** Blank activity rows offered for the office map. */
    public const BLANK_MAP_ROWS = 3;

    /**
     * Add a trigger to a form.
     *
     * @param string|null $formId Form id.
     * @return \Cake\Http\Response|null|void
     */
    public function add(?string $formId = null)
    {
        $form = $this->loadForm($formId);
        $this->Authorization->authorize($form, 'edit');
        $trigger = $this->Triggers->newEntity(
            ['granularity' => Trigger::GATHERING_ACTIVITY, 'due_offset_days' => 14, 'active' => true, 'config' => []],
            ['validate' => false],
        );
        $trigger->form_id = $form->id;

        if ($this->request->is('post')) {
            $trigger = $this->Triggers->patchEntity($trigger, $this->triggerData());
            if (!$form->isRetired() && $this->Triggers->save($trigger)) {
                $this->afterChange();
                $this->Flash->success(__('Reports will be expected after matching gatherings.'));

                return $this->redirect($this->designerUrl($form));
            }
            $this->Flash->error($form->isRetired()
                ? __('A retired form can\'t get new triggers.')
                : __('The trigger could not be saved. Check the highlighted fields.'));
        }

        $this->renderEditor($form, $trigger);
    }

    /**
     * Change a trigger. Reports not filed yet follow the new offices; reports already filed keep theirs.
     *
     * @param string|null $id Trigger id.
     * @return \Cake\Http\Response|null|void
     */
    public function edit(?string $id = null)
    {
        $trigger = $this->loadTrigger($id);
        $form = $this->loadForm((string)$trigger->form_id);
        $this->Authorization->authorize($form, 'edit');

        if ($this->request->is(['post', 'put', 'patch'])) {
            $trigger = $this->Triggers->patchEntity($trigger, $this->triggerData());
            if ($this->Triggers->save($trigger)) {
                $this->afterChange();
                $this->Flash->success(__('The trigger was saved. Reports not filed yet follow it.'));

                return $this->redirect($this->designerUrl($form));
            }
            $this->Flash->error(__('The trigger could not be saved. Check the highlighted fields.'));
        }

        $this->renderEditor($form, $trigger);
    }

    /**
     * Remove a trigger. Reports already expected or filed for it are kept.
     *
     * @param string|null $id Trigger id.
     */
    public function delete(?string $id = null): ?Response
    {
        $this->request->allowMethod(['post', 'delete']);
        $trigger = $this->loadTrigger($id);
        $form = $this->loadForm((string)$trigger->form_id);
        $this->Authorization->authorize($form, 'edit');
        if ($this->Triggers->delete($trigger)) {
            $this->Flash->success(__('The trigger was removed. Reports already expected for it are kept.'));
        } else {
            $this->Flash->error(__('The trigger could not be removed.'));
        }

        return $this->redirect($this->designerUrl($form));
    }

    /**
     * Shared add/edit page.
     */
    private function renderEditor(Form $form, Trigger $trigger): void
    {
        $list = fn(string $table): array => $this->fetchTable($table)->find('list', keyField: 'id', valueField: 'name')
            ->orderBy(['name' => 'ASC'])
            ->toArray();
        $map = [];
        foreach ((array)($trigger->config['office_map'] ?? []) as $activityId => $officeIds) {
            $map[] = ['activity_id' => (int)$activityId, 'office_ids' => Trigger::ids($officeIds)];
        }
        for ($i = 0; $i < self::BLANK_MAP_ROWS; $i++) {
            $map[] = ['activity_id' => null, 'office_ids' => []];
        }
        $this->set([
            'form' => $form,
            'trigger' => $trigger,
            'mapRows' => $map,
            'activities' => $list('GatheringActivities'),
            'activityTypes' => array_values(array_diff(
                GatheringActivity::ACTIVITY_TYPES,
                [GatheringActivity::TYPE_ORDER_CIRCLE, GatheringActivity::TYPE_ROYAL_PROGRESS],
            )),
            'gatheringTypes' => $list('GatheringTypes'),
            'offices' => (new PickerOptions())->offices(),
            'granularities' => Trigger::GRANULARITIES,
            'slots' => self::OFFICE_SLOTS,
        ]);
        $this->viewBuilder()->setTemplate('edit');
    }

    /**
     * Editable trigger fields from the request.
     *
     * @return array<string, mixed>
     */
    private function triggerData(): array
    {
        $data = [];
        foreach (['granularity', 'due_offset_days', 'active'] as $field) {
            $value = $this->request->getData($field);
            if ($value !== null) {
                $data[$field] = $value;
            }
        }
        $officeMap = [];
        foreach ((array)$this->request->getData('map') as $row) {
            $activityId = Trigger::ids([$row['activity_id'] ?? null])[0] ?? null;
            $officeIds = Trigger::ids((array)($row['office_ids'] ?? []));
            if ($activityId !== null && $officeIds !== []) {
                $officeMap[(string)$activityId] = $officeIds;
            }
        }
        $data['config'] = array_filter([
            'activity_ids' => Trigger::ids((array)$this->request->getData('activity_ids')),
            'activity_types' => array_values(array_filter(
                array_map('strval', (array)$this->request->getData('activity_types')),
                fn(string $type): bool => $type !== '',
            )),
            'exclude_gathering_type_ids' => Trigger::ids((array)$this->request->getData('exclude_gathering_type_ids')),
            'office_map' => $officeMap,
            'default_office_ids' => Trigger::ids((array)$this->request->getData('default_office_ids')),
        ], fn(array $value): bool => $value !== []);

        return $data;
    }

    /**
     * Reconcile gatherings with the saved triggers.
     */
    private function afterChange(): void
    {
        (new TriggerSync())->syncAll();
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
     * Load a trigger by id.
     */
    private function loadTrigger(?string $id): Trigger
    {
        if ($id === null || !ctype_digit($id)) {
            throw new BadRequestException();
        }

        return $this->Triggers->get((int)$id);
    }

    /**
     * Designer URL on the "After gatherings" tab.
     */
    private function designerUrl(Form $form): string
    {
        return Router::url([
            'controller' => 'Forms',
            'action' => 'view',
            $form->id,
            '?' => ['tab' => 'triggers'],
        ]);
    }
}
