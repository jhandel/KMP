<?php
declare(strict_types=1);

namespace Awards\View\Cell;

use App\Model\Entity\Gathering;
use Awards\Services\BestowalDelegationAccessService;
use Awards\Services\BestowalFormService;
use Cake\Log\Log;
use Cake\ORM\TableRegistry;
use Cake\View\Cell;
use Exception;

/**
 * Gathering Bestowals View Cell
 *
 * Displays award bestowals associated with a gathering in the gathering detail view.
 */
class GatheringBestowalsCell extends Cell
{
    /**
     * Display gathering bestowals grid for a gathering detail tab.
     *
     * @param int $gatheringId Gathering integer ID
     * @param string|null $model Optional model name (unused)
     * @return void
     */
    public function display(int $gatheringId, ?string $model = null, ?Gathering $host = null): void
    {
        $currentUser = $this->request->getAttribute('identity');

        // Use the gathering the host page loaded; only query when the cell is rendered on its own.
        try {
            $gathering = $host ?? TableRegistry::getTableLocator()->get('Gatherings')->get($gatheringId);
        } catch (Exception $e) {
            Log::error('GatheringBestowalsCell: Gathering not found: ' . $e->getMessage());

            return;
        }

        $canView = $currentUser->can('ViewGatheringBestowals', 'Awards.Bestowals', $gathering);
        if (!$canView) {
            return;
        }

        $bestowalsTable = TableRegistry::getTableLocator()->get('Awards.Bestowals');
        $isEmpty = $bestowalsTable->find()
            ->where(['gathering_id' => $gathering->id])
            ->count() === 0;

        $emptyBestowal = $bestowalsTable->newEmptyEntity();
        $emptyBestowal->gathering_id = $gathering->id;
        $emptyBestowal->gathering = $gathering;
        $canManage = $currentUser->can('edit', $emptyBestowal);
        $canEditBestowalRecords = $canManage
            || (new BestowalDelegationAccessService())->allowsContext(
                $currentUser,
                'canEdit',
                (int)$gathering->id,
            );

        $statusList = [];
        $rules = [];
        $gatheringList = [];
        $adHocFormData = (new BestowalFormService())->prepareAdHocFormData($currentUser);

        $this->set('gatheringId', $gathering->id);
        $this->set('isEmpty', $isEmpty);
        $this->set(compact(
            'rules',
            'statusList',
            'gatheringList',
            'canManage',
            'canEditBestowalRecords',
            'adHocFormData',
        ));
    }
}
