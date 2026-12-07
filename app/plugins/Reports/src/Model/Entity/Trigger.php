<?php
declare(strict_types=1);

namespace Reports\Model\Entity;

use App\Model\Entity\BaseEntity;

/**
 * Expects a report after gatherings that have chosen activities (design section 12, `gathering_with_activity`).
 * The generator and the gathering hooks keep one obligation per gathering, activity or scheduled entry.
 *
 * `config` holds:
 * - `activity_ids`: gathering activities that fire it;
 * - `activity_types`: gathering activity types that fire it (for example Martial);
 * - `exclude_gathering_type_ids`: gathering types that never fire it (practices);
 * - `office_map`: gathering activity id => offices that own its report, tried in order at each branch going up;
 * - `default_office_ids`: offices for matching activities without their own, and for one report per gathering.
 *
 * @property int $id
 * @property int $form_id
 * @property string $trigger_type
 * @property string $granularity
 * @property array<string, mixed>|null $config
 * @property int $due_offset_days
 * @property bool $active
 * @property \Cake\I18n\DateTime $created
 * @property \Reports\Model\Entity\Form $form
 */
class Trigger extends BaseEntity
{
    public const TYPE_GATHERING_WITH_ACTIVITY = 'gathering_with_activity';

    public const GATHERING = 'gathering';
    public const GATHERING_ACTIVITY = 'gathering_activity';
    public const SCHEDULED_ACTIVITY = 'scheduled_activity';

    public const GRANULARITIES = [
        self::GATHERING_ACTIVITY => 'One report for each matching activity',
        self::SCHEDULED_ACTIVITY => 'One report for each scheduled entry of a matching activity',
        self::GATHERING => 'One report for the whole gathering',
    ];

    /** Obligation `source_type` for each granularity. */
    public const SOURCE_TYPES = [
        self::GATHERING => 'Gatherings',
        self::GATHERING_ACTIVITY => 'GatheringActivities',
        self::SCHEDULED_ACTIVITY => 'GatheringScheduledActivities',
    ];

    /**
     * Designer-editable settings; `form_id` is set by the controller.
     *
     * @var array<string, bool>
     */
    protected array $_accessible = [
        'granularity' => true,
        'config' => true,
        'due_offset_days' => true,
        'active' => true,
    ];

    /**
     * Gathering activities chosen one by one.
     *
     * @return list<int>
     */
    public function activityIds(): array
    {
        return self::ids($this->config['activity_ids'] ?? []);
    }

    /**
     * Gathering activity types chosen.
     *
     * @return list<string>
     */
    public function activityTypes(): array
    {
        return array_values(array_filter(
            array_map('strval', (array)($this->config['activity_types'] ?? [])),
            fn(string $type): bool => $type !== '',
        ));
    }

    /**
     * Gathering types that never fire the trigger.
     *
     * @return list<int>
     */
    public function excludedGatheringTypeIds(): array
    {
        return self::ids($this->config['exclude_gathering_type_ids'] ?? []);
    }

    /**
     * Offices that own the report for one activity, in order: its own, then the defaults.
     *
     * @return list<int>
     */
    public function officesFor(?int $activityId): array
    {
        $own = $activityId === null ? [] : self::ids($this->config['office_map'][(string)$activityId] ?? []);

        return $own !== [] ? $own : $this->defaultOfficeIds();
    }

    /**
     * Offices for activities without their own, and for one report per gathering.
     *
     * @return list<int>
     */
    public function defaultOfficeIds(): array
    {
        return self::ids($this->config['default_office_ids'] ?? []);
    }

    /**
     * Whether an activity of this id and type fires the trigger.
     */
    public function matches(int $activityId, ?string $activityType): bool
    {
        return in_array($activityId, $this->activityIds(), true)
            || ($activityType !== null && in_array($activityType, $this->activityTypes(), true));
    }

    /**
     * Positive whole numbers from a stored list, without repeats, in order.
     *
     * @return list<int>
     */
    public static function ids(mixed $values): array
    {
        $ids = [];
        foreach ((array)$values as $value) {
            if ((is_int($value) || (is_string($value) && ctype_digit($value))) && (int)$value > 0) {
                $ids[(int)$value] = (int)$value;
            }
        }

        return array_values($ids);
    }
}
