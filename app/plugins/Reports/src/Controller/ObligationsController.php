<?php
declare(strict_types=1);

namespace Reports\Controller;

use App\Controller\DataverseGridTrait;
use App\Services\CsvExportService;
use Cake\Http\Exception\BadRequestException;
use Cake\Http\Response;
use Reports\KMP\GridColumns\ObligationsGridColumns;
use Reports\Model\Entity\Obligation;
use Reports\Services\Compliance;
use Reports\Services\ObligationService;
use Reports\Services\ReportPeriods;

/**
 * The compliance view (design section 10): expected reports of the offices a member oversees, whether they
 * came in on time, and excusing a report that isn't needed.
 *
 * @property \Reports\Model\Table\ObligationsTable $Obligations
 */
class ObligationsController extends AppController
{
    use DataverseGridTrait;

    private const GRID_KEY = 'Reports.Obligations.index.main';

    /**
     * Counts by status and the compliance grid.
     */
    public function index(): void
    {
        $this->authorizeCurrentUrl();
        $compliance = new Compliance();
        $query = $this->Authorization->applyScope($compliance->baseQuery(), 'index');
        $this->set('counts', $compliance->counts($query));
    }

    /**
     * Compliance grid rows.
     *
     * @param \App\Services\CsvExportService $csvExportService CSV export.
     * @return \Cake\Http\Response|null|void
     */
    public function gridData(CsvExportService $csvExportService)
    {
        $this->authorizeCurrentUrl();
        $query = $this->Authorization->applyScope((new Compliance())->baseQuery(), 'gridData');
        $result = $this->processDataverseGrid([
            'gridKey' => self::GRID_KEY,
            'gridColumnsClass' => ObligationsGridColumns::class,
            'baseQuery' => $query,
            'tableName' => 'Obligations',
            'defaultSort' => ['Obligations.due_at' => 'desc'],
            'defaultPageSize' => 25,
            'systemViews' => ObligationsGridColumns::getSystemViews(),
            'defaultSystemView' => 'sys-compliance-overdue',
            'showAllTab' => false,
            'canAddViews' => false,
            'canFilter' => true,
            'canExportCsv' => true,
        ]);
        if (!empty($result['isCsvExport'])) {
            return $this->handleCsvExport(
                $result,
                $csvExportService,
                'report-compliance',
                'Reports.Obligations',
                $result['query']->all(),
            );
        }
        $this->renderDataverseGridResponse($result, 'report-compliance-grid');
    }

    /**
     * Excuse a missing report, with a reason.
     *
     * @param string|null $id Obligation id.
     * @return \Cake\Http\Response|null|void
     */
    public function excuse(?string $id = null)
    {
        $obligation = $this->loadObligation($id);
        $this->Authorization->authorize($obligation, 'excuse');
        if (!$obligation->acceptsFiling()) {
            $this->Flash->error(__('Only a report that is still expected can be excused.'));

            return $this->redirect(['action' => 'index']);
        }
        if ($this->request->is('post')) {
            $reason = trim((string)$this->request->getData('reason'));
            if ($reason === '') {
                $this->set('error', __('Say why this report isn\'t needed.'));
            } else {
                $actorId = (int)$this->identity()->getIdentifier();
                if ((new ObligationService())->excuse($obligation, $actorId, $reason)) {
                    $this->Flash->success(__('The report is excused. Its to-do was cancelled.'));
                } else {
                    // Filed, excused or cancelled since this page was opened.
                    $this->Flash->error(__('Only a report that is still expected can be excused.'));
                }

                return $this->redirect(['action' => 'index']);
            }
        }
        $this->set([
            'obligation' => $obligation,
            'periodLabel' => ReportPeriods::label($obligation->period_start, $obligation->period_end),
            'dueOn' => (new ReportPeriods())->localDate($obligation->due_at),
        ]);
    }

    /**
     * Undo an excuse.
     *
     * @param string|null $id Obligation id.
     */
    public function reinstate(?string $id = null): ?Response
    {
        $this->request->allowMethod(['post']);
        $obligation = $this->loadObligation($id);
        $this->Authorization->authorize($obligation, 'excuse');
        if (!(new ObligationService())->reinstate($obligation, (int)$this->identity()->getIdentifier())) {
            $this->Flash->error(__('Only an excused report can be expected again.'));
        } elseif ($obligation->status === Obligation::STATUS_REPORT_REMOVED) {
            $this->Flash->success(__(
                'The excuse was undone. The report filed for it was removed while it was returned to its filer, '
                . 'so nothing more can be filed and it is listed as "Removed while returned".',
            ));
        } else {
            $this->Flash->success(__('The report is expected again.'));
        }

        return $this->redirect(['action' => 'index']);
    }

    /**
     * An obligation with its form, office and branch.
     */
    private function loadObligation(?string $id): Obligation
    {
        if ($id === null || !ctype_digit($id)) {
            throw new BadRequestException();
        }

        /** @var \Reports\Model\Entity\Obligation */
        return $this->Obligations->get((int)$id, contain: ['Forms', 'Offices', 'Branches']);
    }

    /**
     * The signed-in member.
     */
    private function identity(): mixed
    {
        return $this->request->getAttribute('identity');
    }
}
