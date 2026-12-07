<?php
declare(strict_types=1);

namespace Reports\Services;

use Cake\I18n\Date;
use Cake\ORM\Locator\LocatorAwareTrait;
use InvalidArgumentException;
use Reports\Model\Entity\Form;
use Reports\Model\Entity\FormVersion;

/**
 * Exports one version of a form as a document another kingdom can import (design section 6).
 *
 * The document has the shape of a starter form file plus a `format` marker: the form's name, department,
 * category, description and schema, and optionally its catalog settings, active schedules and active
 * triggers. Records are named instead of numbered (`FormReferences`), and fixed email addresses are left out:
 * each such recipient keeps its label with a null address, so the importing kingdom is told to add its own.
 */
class FormExport
{
    use LocatorAwareTrait;

    public const FORMAT = 'kmp-report-form';

    public const FORMAT_VERSION = 1;

    /** Schedule settings that travel; dates and whether it is on stay with the kingdom. */
    private const SCHEDULE_FIELDS = [
        'office_id', 'cadence', 'period_anchor_month', 'due_offset_days', 'todo_lead_days', 'reminder_days',
        'allow_deputies', 'stand_in_policy', 'stand_in_config', 'vacancy_grace_months', 'upline_notice',
        'extra_recipients',
    ];

    /**
     * @param \Reports\Services\FormReferences $references Swaps ids for names.
     */
    public function __construct(private FormReferences $references = new FormReferences())
    {
    }

    /**
     * The export document for one version of a form.
     *
     * @param \Reports\Model\Entity\Form $form The form.
     * @param int|null $version A version number; the current published version, or the draft when nothing is
     *     published, when null.
     * @param bool $withSettings Whether to include catalog settings, schedules and triggers.
     * @return array<string, mixed>
     */
    public function export(Form $form, ?int $version = null, bool $withSettings = true): array
    {
        $chosen = $this->version($form, $version);
        $department = $form->department_id === null ? null : $this->fetchTable('Officers.Departments')
            ->find()
            ->select(['name'])
            ->where(['id' => $form->department_id])
            ->first()?->get('name');

        $document = [
            'format' => self::FORMAT,
            'format_version' => self::FORMAT_VERSION,
            'name' => (string)$form->name,
            'department' => $department === null ? null : (string)$department,
            'category' => $form->category,
            'description' => $form->description,
            'version' => $chosen->isDraft() ? null : (int)$chosen->version,
            'change_summary' => $chosen->change_summary,
            'exported_on' => Date::today()->format('Y-m-d'),
            'schema' => (array)$chosen->schema,
        ];
        if ($withSettings) {
            $catalog = CatalogSettings::of($form);
            $catalog['extra_recipients'] = $this->withoutAddresses($catalog['extra_recipients']);
            $document['catalog'] = $catalog;
            $document['schedules'] = $this->schedules($form);
            $document['triggers'] = $this->triggers($form);
        }

        return $this->references->toNames($document);
    }

    /**
     * A file name for the export download.
     */
    public static function fileName(Form $form, ?int $version): string
    {
        $slug = strtolower(trim((string)preg_replace('/[^A-Za-z0-9]+/', '-', (string)$form->name), '-'));

        return ($slug === '' ? 'report-form' : $slug) . ($version === null ? '-draft' : '-v' . $version) . '.json';
    }

    /**
     * The version to export.
     */
    private function version(Form $form, ?int $number): FormVersion
    {
        $versions = $this->fetchTable('Reports.FormVersions');
        $query = $versions->find()->where(['FormVersions.form_id' => $form->id]);
        if ($number !== null) {
            $query->where(['FormVersions.version' => $number]);
        } elseif ($form->current_version_id !== null) {
            $query->where(['FormVersions.id' => $form->current_version_id]);
        } else {
            $query->where(['FormVersions.published_at IS' => null]);
        }
        $chosen = $query->first();
        if (!$chosen instanceof FormVersion) {
            throw new InvalidArgumentException(__('This form has no version {0}.', (string)$number));
        }

        return $chosen;
    }

    /**
     * Active schedules' settings.
     *
     * @return list<array<string, mixed>>
     */
    private function schedules(Form $form): array
    {
        $rows = [];
        $schedules = $this->fetchTable('Reports.Schedules')->find()
            ->where(['Schedules.form_id' => $form->id, 'Schedules.active' => true])
            ->orderBy(['Schedules.id' => 'ASC'])
            ->all();
        foreach ($schedules as $schedule) {
            $row = [];
            foreach (self::SCHEDULE_FIELDS as $field) {
                $row[$field] = $schedule->get($field);
            }
            $row['extra_recipients'] = $this->withoutAddresses((array)($row['extra_recipients'] ?? []));
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Active triggers' settings.
     *
     * @return list<array<string, mixed>>
     */
    private function triggers(Form $form): array
    {
        $rows = [];
        $triggers = $this->fetchTable('Reports.Triggers')->find()
            ->where(['Triggers.form_id' => $form->id, 'Triggers.active' => true])
            ->orderBy(['Triggers.id' => 'ASC'])
            ->all();
        foreach ($triggers as $trigger) {
            $rows[] = [
                'trigger_type' => $trigger->trigger_type,
                'granularity' => $trigger->granularity,
                'due_offset_days' => (int)$trigger->due_offset_days,
                'config' => (array)($trigger->config ?? []),
            ];
        }

        return $rows;
    }

    /**
     * Recipients with each fixed address replaced by null, keeping its label.
     *
     * @param array<mixed> $recipients
     * @return list<mixed>
     */
    private function withoutAddresses(array $recipients): array
    {
        $kept = [];
        foreach ($recipients as $recipient) {
            if (is_array($recipient) && array_key_exists('address', $recipient)) {
                $recipient['address'] = null;
            }
            $kept[] = $recipient;
        }

        return $kept;
    }
}
