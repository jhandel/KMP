<?php
declare(strict_types=1);

namespace Reports\Services;

use App\KMP\StaticHelpers;
use App\Mailer\QueuedMailerAwareTrait;
use App\Model\Entity\Member;
use Cake\I18n\DateTime;
use Cake\Log\Log;
use Cake\ORM\Locator\LocatorAwareTrait;
use Officers\Services\OfficeContactAddress;
use Officers\Services\ReportingChain;
use Reports\Model\Entity\Obligation;
use Reports\Model\Entity\Submission;
use Throwable;

/**
 * Report email (design section 10). Office notices go to the office's address; offices above the direct
 * upline hear about submitted reports in a daily digest unless the schedule says otherwise. Emails link to the
 * report and never carry answers. Each message is queued for one recipient; a missing or switched-off
 * template is logged and skipped.
 */
final class ReportNotifier
{
    use LocatorAwareTrait;
    use QueuedMailerAwareTrait;

    public const OPEN = 'report-open';
    public const REMINDER = 'report-reminder';
    public const OVERDUE = 'report-overdue';
    public const SUBMITTED = 'report-submitted';
    public const RETURNED = 'report-returned';
    public const DIGEST = 'report-digest';

    /** Kingdom-local hour after which the daily digest goes out. */
    public const DIGEST_HOUR = 7;

    private OfficeContactAddress $addresses;

    private ReportingChain $chain;

    private ReportLinks $links;

    private ReportPeriods $periods;

    /**
     * @var array<string, bool>
     */
    private array $templates = [];

    /**
     * @var list<array{template: string, to: string, vars: array<string, mixed>}>
     */
    private array $sent = [];

    /**
     * @var array<string, list<array{office_id: int, branch_id: int}>>
     */
    private array $chains = [];

    /**
     * @param \Reports\Services\ReportLinks|null $links Absolute links.
     * @param \Reports\Services\ReportPeriods|null $periods Kingdom dates.
     * @param bool $queue Whether to queue the mail; tests pass false and read `sent()`.
     */
    public function __construct(
        ?ReportLinks $links = null,
        ?ReportPeriods $periods = null,
        private bool $queue = true,
    ) {
        $this->links = $links ?? new ReportLinks();
        $this->periods = $periods ?? new ReportPeriods();
        $this->addresses = new OfficeContactAddress();
        $this->chain = new ReportingChain();
    }

    /**
     * Messages handed to the mail queue (or, with queueing off, recorded) by this notifier.
     *
     * @return list<array{template: string, to: string, vars: array<string, mixed>}>
     */
    public function sent(): array
    {
        return $this->sent;
    }

    /**
     * The report has opened: tell the office.
     */
    public function opened(Obligation $obligation): int
    {
        $address = $this->addresses->forSeat((int)$obligation->office_id, (int)$obligation->branch_id);

        return $address === null ? 0 : (int)$this->send(self::OPEN, $address, $this->obligationVars($obligation));
    }

    /**
     * A reminder day: tell the office.
     *
     * @param int $daysBefore Days before the due date (negative after it).
     */
    public function reminder(Obligation $obligation, int $daysBefore): int
    {
        $address = $this->addresses->forSeat((int)$obligation->office_id, (int)$obligation->branch_id);
        if ($address === null) {
            return 0;
        }
        $dueText = match (true) {
            $daysBefore > 1 => __('is due in {0} days', $daysBefore),
            $daysBefore === 1 => __('is due tomorrow'),
            $daysBefore === 0 => __('is due today'),
            $daysBefore === -1 => __('was due yesterday'),
            default => __('was due {0} days ago', -$daysBefore),
        };

        return (int)$this->send(self::REMINDER, $address, ['dueText' => $dueText] + $this->obligationVars($obligation));
    }

    /**
     * The report is overdue: tell the office, with a copy to the office directly above.
     */
    public function overdue(Obligation $obligation): int
    {
        $vars = $this->obligationVars($obligation);
        $addresses = [$this->addresses->forSeat((int)$obligation->office_id, (int)$obligation->branch_id)];
        $upline = $this->chainOf((int)$obligation->office_id, (int)$obligation->branch_id)[0] ?? null;
        if ($upline !== null) {
            $addresses[] = $this->addresses->forSeat($upline['office_id'], $upline['branch_id']);
        }
        $count = 0;
        foreach (array_unique(array_filter($addresses)) as $address) {
            $count += (int)$this->send(self::OVERDUE, $address, $vars);
        }

        return $count;
    }

    /**
     * A report was submitted: tell the filer, the office, the office directly above and, when the schedule
     * asks for it, every office above that. Who was told is recorded.
     */
    public function submitted(Submission $submission, Obligation $obligation, Member $filer): int
    {
        $vars = $this->obligationVars($obligation) + [
            'submitterName' => (string)$filer->sca_name,
            'submittedOn' => $submission->submitted_at !== null
                ? $this->periods->localDate($submission->submitted_at)->format('j M Y') : '',
            'reportUrl' => $this->links->view((int)$submission->id),
        ];
        $recipients = [$this->filerRecipient($filer)];
        $recipients[] = $this->seatRecipient('owning', (int)$obligation->office_id, (int)$obligation->branch_id);
        $chain = $this->chainOf((int)$obligation->office_id, (int)$obligation->branch_id);
        $notice = $obligation->schedule->upline_notice ?? 'digest';
        foreach ($chain as $i => $seat) {
            if ($i > 0 && $notice !== 'immediate') {
                break;
            }
            $recipients[] = $this->seatRecipient('upline', $seat['office_id'], $seat['branch_id']);
        }

        return $this->deliver('submitted', self::SUBMITTED, $submission, $recipients, $vars);
    }

    /**
     * A report was returned: tell the filer and the office.
     */
    public function returned(Submission $submission, Obligation $obligation, Member $returnedBy, string $comment): int
    {
        $vars = $this->obligationVars($obligation) + [
            'returnedBy' => (string)$returnedBy->sca_name,
            'comment' => $comment,
        ];
        $recipients = [];
        if ($submission->submitted_by_member_id !== null) {
            /** @var \App\Model\Entity\Member|null $filer */
            $filer = $this->fetchTable('Members')->find()
                ->select(['id', 'email_address'])
                ->where(['id' => $submission->submitted_by_member_id])
                ->first();
            if ($filer !== null) {
                $recipients[] = $this->filerRecipient($filer);
            }
        }
        $recipients[] = $this->seatRecipient('owning', (int)$obligation->office_id, (int)$obligation->branch_id);

        return $this->deliver('returned', self::RETURNED, $submission, $recipients, $vars);
    }

    /**
     * Send each office above the direct upline its daily summary of reports submitted and reports that
     * became overdue since its last one. Runs once per kingdom-local day, after `DIGEST_HOUR`.
     *
     * @return int Digests sent.
     */
    public function digests(?DateTime $now = null): int
    {
        $now ??= DateTime::now();
        $local = $now->setTimezone($this->periods->timezone());
        if ((int)$local->format('G') < self::DIGEST_HOUR) {
            return 0;
        }
        $today = $this->periods->localDate($now);
        $horizon = $now->subDays(2);

        // Events in the last two days, then each seat keeps those after its own last digest.
        $events = [];
        $submissions = $this->fetchTable('Reports.Submissions')->find()
            ->contain(['Obligations' => ['Schedules'], 'Forms', 'Branches', 'Offices'])
            ->where([
                'Submissions.status' => Submission::STATUS_SUBMITTED,
                'Submissions.submitted_at >' => $horizon,
                'Submissions.submitted_at <=' => $now,
            ])
            ->all();
        foreach ($submissions as $submission) {
            if (($submission->obligation->schedule->upline_notice ?? 'digest') !== 'digest') {
                continue;
            }
            $events[] = [
                'kind' => 'submitted',
                'at' => $submission->submitted_at,
                'office_id' => (int)$submission->office_id,
                'branch_id' => (int)$submission->branch_id,
                'text' => sprintf(
                    '%s, %s — %s',
                    $submission->form->name,
                    ReportPeriods::label($submission->period_start, $submission->period_end),
                    $submission->branch->name,
                ),
                'url' => $this->links->view((int)$submission->id),
            ];
        }
        $overdue = $this->fetchTable('Reports.Obligations')->find()
            ->contain(['Schedules', 'Forms', 'Branches'])
            ->where([
                'Obligations.status' => Obligation::STATUS_OPEN,
                'Obligations.due_at >' => $horizon,
                'Obligations.due_at <=' => $now,
            ])
            ->all();
        foreach ($overdue as $obligation) {
            if (($obligation->schedule->upline_notice ?? 'digest') === 'none') {
                continue;
            }
            $events[] = [
                'kind' => 'overdue',
                'at' => $obligation->due_at,
                'office_id' => (int)$obligation->office_id,
                'branch_id' => (int)$obligation->branch_id,
                'text' => sprintf(
                    '%s, %s — %s',
                    $obligation->form->name,
                    ReportPeriods::label($obligation->period_start, $obligation->period_end),
                    $obligation->branch->name,
                ),
                'url' => null,
            ];
        }

        // Offices above the direct upline, with their events.
        $bySeat = [];
        foreach ($events as $event) {
            foreach (array_slice($this->chainOf($event['office_id'], $event['branch_id']), 1) as $seat) {
                $bySeat[$seat['office_id'] . ':' . $seat['branch_id']][] = $event;
            }
        }

        $digests = $this->fetchTable('Reports.Digests');
        $sent = 0;
        foreach ($bySeat as $key => $seatEvents) {
            [$officeId, $branchId] = array_map('intval', explode(':', $key));
            $last = $digests->find()
                ->where(['office_id' => $officeId, 'branch_id' => $branchId])
                ->orderBy(['sent_on' => 'DESC'])
                ->first();
            if ($last !== null && $last->sent_on->format('Y-m-d') === $today->format('Y-m-d')) {
                continue;
            }
            $since = $last?->covered_until ?? $now->subDays(1);
            $seatEvents = array_values(array_filter($seatEvents, fn($e) => $e['at'] > $since));
            $submittedItems = array_values(array_filter($seatEvents, fn($e) => $e['kind'] === 'submitted'));
            $overdueItems = array_values(array_filter($seatEvents, fn($e) => $e['kind'] === 'overdue'));
            if ($submittedItems === [] && $overdueItems === []) {
                continue;
            }
            $address = $this->addresses->forSeat($officeId, $branchId);
            if ($address !== null) {
                $names = $this->seatNames($officeId, $branchId);
                $this->send(self::DIGEST, $address, [
                    'officeName' => $names[0],
                    'branchName' => $names[1],
                    'submittedCount' => count($submittedItems),
                    'overdueCount' => count($overdueItems),
                    'hasSubmitted' => $submittedItems !== [],
                    'hasOverdue' => $overdueItems !== [],
                    'submittedList' => $this->markdownList($submittedItems),
                    'overdueList' => $this->markdownList($overdueItems),
                    'submittedText' => $this->textList($submittedItems),
                    'overdueText' => $this->textList($overdueItems),
                    'reportsUrl' => $this->links->reports(),
                ]);
                $sent++;
            }
            $digest = $digests->newEmptyEntity();
            $digest->patch([
                'office_id' => $officeId,
                'branch_id' => $branchId,
                'sent_on' => $today,
                'covered_until' => $now,
                'submitted_count' => count($submittedItems),
                'overdue_count' => count($overdueItems),
            ], ['guard' => false]);
            $digests->saveOrFail($digest);
        }

        return $sent;
    }

    /**
     * Template variables shared by obligation notices.
     *
     * @return array<string, mixed>
     */
    private function obligationVars(Obligation $obligation): array
    {
        if ($obligation->form === null || $obligation->office === null || $obligation->branch === null) {
            $obligation = $this->fetchTable('Reports.Obligations')
                ->get($obligation->id, contain: ['Forms', 'Offices', 'Branches', 'Schedules']);
        }

        return [
            'formName' => (string)$obligation->form->name,
            'periodLabel' => ReportPeriods::label($obligation->period_start, $obligation->period_end),
            'officeName' => (string)$obligation->office->name,
            'branchName' => (string)$obligation->branch->name,
            'dueDate' => $this->periods->localDate($obligation->due_at)->format('j M Y'),
            'reportUrl' => $this->links->file((int)$obligation->id),
        ];
    }

    /**
     * An office seat as a recipient.
     *
     * @return array{reason: string, office_id: int, branch_id: int, address: string|null}
     */
    private function seatRecipient(string $reason, int $officeId, int $branchId): array
    {
        return [
            'reason' => $reason,
            'office_id' => $officeId,
            'branch_id' => $branchId,
            'address' => $this->addresses->forSeat($officeId, $branchId),
        ];
    }

    /**
     * The member who filed, as a recipient.
     *
     * @return array{reason: string, member_id: int, address: string}
     */
    private function filerRecipient(Member $filer): array
    {
        return ['reason' => 'submitter', 'member_id' => (int)$filer->id, 'address' => (string)$filer->email_address];
    }

    /**
     * Send one message per distinct address and record every recipient that has one.
     *
     * @param list<array<string, mixed>> $recipients
     * @param array<string, mixed> $vars
     */
    private function deliver(
        string $event,
        string $template,
        Submission $submission,
        array $recipients,
        array $vars,
    ): int {
        $table = $this->fetchTable('Reports.SubmissionRecipients');
        $addressed = [];
        $count = 0;
        foreach ($recipients as $recipient) {
            $address = trim((string)($recipient['address'] ?? ''));
            if ($address === '' || filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
                continue;
            }
            $row = $table->newEmptyEntity();
            $row->patch([
                'submission_id' => $submission->id,
                'event' => $event,
                'reason' => $recipient['reason'],
                'office_id' => $recipient['office_id'] ?? null,
                'branch_id' => $recipient['branch_id'] ?? null,
                'member_id' => $recipient['member_id'] ?? null,
            ], ['guard' => false]);
            $table->saveOrFail($row);
            if (isset($addressed[strtolower($address)])) {
                continue;
            }
            $addressed[strtolower($address)] = true;
            $count += (int)$this->send($template, $address, $vars);
        }

        return $count;
    }

    /**
     * Queue one templated message. Skips (and logs) a missing or switched-off template.
     *
     * @param array<string, mixed> $vars
     */
    private function send(string $template, string $to, array $vars): bool
    {
        if (!$this->templateActive($template)) {
            Log::warning(sprintf('Reports: email template "%s" is missing or switched off; not sent.', $template));

            return false;
        }
        $vars = ['siteTitle' => (string)StaticHelpers::getAppSetting('KMP.ShortSiteTitle', 'KMP')] + $vars;
        $this->sent[] = ['template' => $template, 'to' => $to, 'vars' => $vars];
        if (!$this->queue) {
            return true;
        }
        try {
            $this->queueMail('KMP', 'sendFromTemplate', $to, ['_templateId' => $template] + $vars);
        } catch (Throwable $e) {
            Log::error(sprintf('Reports: could not queue "%s" to %s: %s', $template, $to, $e->getMessage()));

            return false;
        }

        return true;
    }

    /**
     * Whether a template exists and is switched on.
     */
    private function templateActive(string $slug): bool
    {
        if (!isset($this->templates[$slug])) {
            /** @var \App\Model\Table\EmailTemplatesTable $templates */
            $templates = $this->fetchTable('EmailTemplates');
            $this->templates[$slug] = $templates->findForSlug($slug) !== null;
        }

        return $this->templates[$slug];
    }

    /**
     * Offices above a seat, nearest first.
     *
     * @return list<array{office_id: int, branch_id: int}>
     */
    private function chainOf(int $officeId, int $branchId): array
    {
        return $this->chains[$officeId . ':' . $branchId] ??= $this->chain->above($officeId, $branchId);
    }

    /**
     * Office and branch names of a seat.
     *
     * @return array{0: string, 1: string}
     */
    private function seatNames(int $officeId, int $branchId): array
    {
        $office = $this->fetchTable('Officers.Offices')->find()->select(['name'])->where(['id' => $officeId])
            ->enableHydration(false)->first();
        $branch = $this->fetchTable('Branches')->find()->select(['name'])->where(['id' => $branchId])
            ->enableHydration(false)->first();

        return [(string)($office['name'] ?? ''), (string)($branch['name'] ?? '')];
    }

    /**
     * Digest items as a Markdown list. Item text is escaped by the template renderer.
     *
     * @param list<array<string, mixed>> $items
     */
    private function markdownList(array $items): string
    {
        return implode("\n", array_map(fn($item) => '- ' . str_replace(["\n", '[', ']'], ' ', $item['text']), $items));
    }

    /**
     * Digest items as plain text, with links.
     *
     * @param list<array<string, mixed>> $items
     */
    private function textList(array $items): string
    {
        return implode("\n", array_map(
            fn($item) => '- ' . $item['text'] . ($item['url'] !== null ? ' (' . $item['url'] . ')' : ''),
            $items,
        ));
    }
}
