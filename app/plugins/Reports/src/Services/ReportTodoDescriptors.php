<?php
declare(strict_types=1);

namespace Reports\Services;

use App\KMP\KmpIdentityInterface;
use Cake\ORM\Locator\LocatorAwareTrait;

/**
 * How the To-Dos page names and links report to-dos: "Local Chatelaine Report, November 2026 — Shire of X",
 * linked to the report when the member can file it.
 */
final class ReportTodoDescriptors
{
    use LocatorAwareTrait;

    /**
     * Owner descriptors (`label`, `url`, `details`) by obligation id.
     *
     * @param list<int> $obligationIds Obligations shown on the page.
     * @return array<int, array<string, mixed>>
     */
    public function forIds(array $obligationIds, ?KmpIdentityInterface $user): array
    {
        if ($obligationIds === []) {
            return [];
        }
        $obligations = $this->fetchTable('Reports.Obligations')->find()
            ->contain(['Forms', 'Offices', 'Branches', 'Schedules'])
            ->where(['Obligations.id IN' => $obligationIds])
            ->all();
        $periods = new ReportPeriods();
        $eligibility = new ReportEligibilityService();
        $descriptors = [];
        foreach ($obligations as $obligation) {
            $period = ReportPeriods::label($obligation->period_start, $obligation->period_end);
            $canFile = $user !== null && $obligation->acceptsFiling()
                && $eligibility->capacityFor($user, $obligation) !== null;
            $descriptors[(int)$obligation->id] = [
                'label' => sprintf('%s, %s — %s', $obligation->form->name, $period, $obligation->branch->name),
                'url' => $canFile
                    ? ['plugin' => 'Reports', 'controller' => 'Submissions', 'action' => 'file', $obligation->id]
                    : null,
                'details' => [
                    ['label' => __('Office'), 'value' => (string)$obligation->office->name],
                    ['label' => __('Due'), 'value' => $periods->localDate($obligation->due_at)->format('j M Y')],
                ],
            ];
        }

        return $descriptors;
    }
}
