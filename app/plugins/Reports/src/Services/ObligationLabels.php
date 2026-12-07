<?php
declare(strict_types=1);

namespace Reports\Services;

use Cake\ORM\Locator\LocatorAwareTrait;
use Reports\Model\Entity\Obligation;
use Reports\Model\Entity\Trigger;

/**
 * What an obligation is for, in words: the period of a scheduled report ("March 2026"), or for a report after a
 * gathering what it covers and when ("Armored Combat at Gulf Wars, 12–15 Mar 2026"). Names are looked up once.
 */
final class ObligationLabels
{
    use LocatorAwareTrait;

    /**
     * @var array<string, array<int, string>>
     */
    private array $names = ['gathering' => [], 'activity' => [], 'entry' => []];

    /**
     * The label of one obligation.
     */
    public function label(Obligation $obligation): string
    {
        $period = ReportPeriods::label($obligation->period_start, $obligation->period_end);
        if (!$obligation->isTriggered()) {
            return $period;
        }
        $gathering = $this->name('gathering', (int)$obligation->gathering_id);
        $subject = match ($obligation->source_type) {
            Trigger::SOURCE_TYPES[Trigger::GATHERING_ACTIVITY] => $this->name('activity', (int)$obligation->source_id),
            Trigger::SOURCE_TYPES[Trigger::SCHEDULED_ACTIVITY] => $this->name('entry', (int)$obligation->source_id),
            default => '',
        };
        $about = $subject !== '' && $gathering !== ''
            ? __('{0} at {1}', $subject, $gathering)
            : ($gathering !== '' ? $gathering : $subject);

        return $about === '' ? $period : ($period === '' ? $about : $about . ', ' . $period);
    }

    /**
     * What the obligation covers without its dates: the activity or entry, or the gathering.
     */
    public function subject(Obligation $obligation): string
    {
        return match ($obligation->source_type) {
            Trigger::SOURCE_TYPES[Trigger::GATHERING_ACTIVITY] => $this->name('activity', (int)$obligation->source_id),
            Trigger::SOURCE_TYPES[Trigger::SCHEDULED_ACTIVITY] => $this->name('entry', (int)$obligation->source_id),
            default => $this->name('gathering', (int)$obligation->gathering_id),
        };
    }

    /**
     * A gathering's, activity's or scheduled entry's name, even when it was deleted.
     */
    private function name(string $kind, int $id): string
    {
        if ($id <= 0) {
            return '';
        }
        if (!array_key_exists($id, $this->names[$kind])) {
            [$table, $field] = match ($kind) {
                'gathering' => ['Gatherings', 'name'],
                'activity' => ['GatheringActivities', 'name'],
                default => ['GatheringScheduledActivities', 'display_title'],
            };
            $query = $this->fetchTable($table)->find();
            if ($this->fetchTable($table)->hasBehavior('Trash')) {
                $query = $this->fetchTable($table)->find('withTrashed');
            }
            $row = $query->select([$field])->where([$table . '.id' => $id])->enableHydration(false)->first();
            $this->names[$kind][$id] = trim((string)($row[$field] ?? ''));
        }

        return $this->names[$kind][$id];
    }
}
