<?php
declare(strict_types=1);

namespace Reports\Services;

use App\KMP\KmpIdentityInterface;
use Cake\I18n\DateTime;
use Cake\ORM\Locator\LocatorAwareTrait;
use Reports\Model\Entity\Obligation;
use Reports\Model\Entity\Submission;
use Reports\Policy\SubmissionPolicy;

/**
 * Reports about one gathering, for its Reports tab (design section 12, "Linked reports on gatherings"): reports
 * expected after it, and catalog reports filed about it. Each viewer sees only rows they may see under section 11:
 * a report they can file, or one they can read. An expected report not filed yet also shows to whoever holds its
 * office and to officers above it.
 */
final class GatheringReports
{
    use LocatorAwareTrait;

    /**
     * Rows already worked out this request, by gathering and viewer.
     *
     * @var array<string, list<array<string, mixed>>>
     */
    private static array $memo = [];

    private ReportEligibilityService $eligibility;

    private SubmissionPolicy $policy;

    private OversightScope $oversight;

    private OfficeReach $reach;

    private ObligationLabels $labels;

    /**
     * Set up the rules each row is checked against.
     */
    public function __construct()
    {
        $this->reach = new OfficeReach();
        $this->eligibility = new ReportEligibilityService(null, $this->reach);
        $this->policy = new SubmissionPolicy();
        $this->oversight = new OversightScope($this->reach);
        $this->labels = new ObligationLabels();
    }

    /**
     * Forget rows worked out earlier in this process (tests change data between requests).
     */
    public static function reset(): void
    {
        self::$memo = [];
    }

    /**
     * Rows the viewer may see, soonest due first, then catalog reports newest first.
     *
     * @return list<array{form: string, subject: string, office: string, status: string, badge: string, due: \Cake\I18n\DateTime|null, filed: \Cake\I18n\DateTime|null, filed_by: string, file_url: string|null, view_url: string|null}>
     */
    public function forViewer(int $gatheringId, KmpIdentityInterface $viewer, ?DateTime $now = null): array
    {
        $key = $gatheringId . ':' . (int)$viewer->getIdentifier();
        if (isset(self::$memo[$key])) {
            return self::$memo[$key];
        }
        $now ??= DateTime::now();
        $rows = [];
        $obligations = $this->fetchTable('Reports.Obligations')->find()
            ->contain(['Forms', 'Offices', 'Branches', 'Submissions' => ['SubmittedBy'], 'Triggers'])
            ->where([
                'Obligations.gathering_id' => $gatheringId,
                'Obligations.status !=' => Obligation::STATUS_CANCELLED,
            ])
            ->orderBy(['Obligations.due_at' => 'ASC', 'Obligations.id' => 'ASC'])
            ->all();
        foreach ($obligations as $obligation) {
            $row = $this->obligationRow($obligation, $viewer, $now);
            if ($row !== null) {
                $rows[] = $row;
            }
        }
        $submissions = $this->fetchTable('Reports.Submissions')->find()
            ->contain(['Forms', 'Offices', 'Branches', 'SubmittedBy'])
            ->where([
                'Submissions.gathering_id' => $gatheringId,
                'Submissions.obligation_id IS' => null,
                'Submissions.status !=' => Submission::STATUS_DRAFT,
            ])
            ->orderBy(['Submissions.submitted_at' => 'DESC', 'Submissions.id' => 'DESC'])
            ->all();
        foreach ($submissions as $submission) {
            if (!$this->policy->canView($viewer, $submission)) {
                continue;
            }
            $rows[] = [
                'form' => (string)$submission->form->name,
                'subject' => '',
                'office' => $this->seat($submission->office->name ?? null, $submission->branch->name ?? null),
                'status' => $submission->status === Submission::STATUS_RETURNED ? __('Returned') : __('Filed'),
                'badge' => $submission->status === Submission::STATUS_RETURNED
                    ? 'text-bg-warning' : 'text-bg-success',
                'due' => null,
                'filed' => $submission->submitted_at,
                'filed_by' => (string)($submission->submitted_by->sca_name ?? ''),
                'file_url' => null,
                'view_url' => '/reports/submissions/view/' . $submission->id,
            ];
        }

        return self::$memo[$key] = $rows;
    }

    /**
     * One expected report's row, or null when the viewer may not see it.
     *
     * @return array<string, mixed>|null
     */
    private function obligationRow(Obligation $obligation, KmpIdentityInterface $viewer, DateTime $now): ?array
    {
        $submission = $obligation->submission;
        // Someone who will file it sees it from the start; the link to file it waits for its opening time.
        $canFile = $obligation->acceptsFiling() && $this->eligibility->capacityFor($viewer, $obligation, $now) !== null;
        $canRead = $submission !== null && $submission->status !== Submission::STATUS_DRAFT
            && $this->policy->canView($viewer, $submission);
        $oversees = $this->oversight->holds($viewer, (int)$obligation->office_id, (int)$obligation->branch_id)
            || $this->reach->reaches($viewer, (int)$obligation->office_id, (int)$obligation->branch_id);
        if (!$canFile && !$canRead && !$oversees) {
            return null;
        }
        $status = Compliance::status($obligation, $submission?->submitted_at, $now);
        $label = $obligation->status === Obligation::STATUS_UPCOMING && $obligation->opens_at > $now
            ? __('After the gathering')
            : __(Compliance::LABELS[$status]);

        return [
            'form' => (string)$obligation->form->name,
            'subject' => $this->labels->subject($obligation),
            'office' => $this->seat($obligation->office->name ?? null, $obligation->branch->name ?? null),
            'status' => $label,
            'badge' => Compliance::BADGES[$status],
            'due' => $obligation->due_at,
            'filed' => $submission?->submitted_at,
            'filed_by' => (string)($submission->submitted_by->sca_name ?? ''),
            'file_url' => $canFile && $obligation->hasOpened($now)
                ? '/reports/submissions/file/' . $obligation->id : null,
            'view_url' => $canRead ? '/reports/submissions/view/' . $submission->id : null,
        ];
    }

    /**
     * "Office, Branch".
     */
    private function seat(?string $office, ?string $branch): string
    {
        return implode(', ', array_filter([(string)$office, (string)$branch]));
    }
}
