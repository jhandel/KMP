<?php
declare(strict_types=1);

namespace Reports\Services;

use App\KMP\StaticHelpers;
use Cake\ORM\Locator\LocatorAwareTrait;
use Reports\Model\Entity\Form;

/**
 * Checks and cleans a form's catalog settings (design section 12): who may file it from File a report, what
 * each report is about (its anchor), which office owns it (`route_to`), who else receives it, whether stewards
 * of its gathering can read it, and the confirmation message. The designer, the starter forms and the publish
 * check all go through here, so stored settings always have one shape.
 *
 * Office lists are tried in order: at the report's branch, and then at each branch above it, the first listed
 * office that can exist there owns the report. So "Local, Regional, Kingdom Rapier Marshal" finds the rapier
 * marshal at whatever level the report happens.
 */
final class CatalogSettings
{
    use LocatorAwareTrait;

    public const RULES = [
        'holds_office' => 'Holds one of these offices',
        'warranted_officer' => 'Holds any warranted office',
        'authorized_for_activity' => 'Is authorized for one of these activities',
        'responsible_staff' => 'Is responsible on a gathering\'s staff for one of these activities',
        'any_member' => 'Any signed-in member',
    ];

    /** Default and largest number of days after a gathering that `responsible_staff` still matches. */
    public const RESPONSIBLE_DAYS_DEFAULT = 30;
    public const RESPONSIBLE_DAYS_MAX = 120;

    public const ANCHORS = [
        'office' => 'An office the filer holds',
        'gathering' => 'A gathering',
        'branch' => 'A branch',
    ];

    public const ROUTES = [
        'office' => 'Always the same office',
        'answer' => 'Chosen by an answer',
        'picked_office' => 'The office the filer picks, or the office above it',
    ];

    public const BRANCH_RESOLUTIONS = [
        'same_branch' => 'At the report\'s branch',
        'nearest_filled_ancestor' => 'At the report\'s branch or the nearest one above where the office is filled',
        'ancestor_of_type' => 'At the report\'s branch or the nearest one above of a chosen type',
        'kingdom' => 'At the kingdom',
    ];

    /** Answer types an answer-based route can follow. */
    private const ROUTE_ANSWER_TYPES = ['select', 'radio', 'yes_no', 'activity'];

    private const MAX_RULES = 10;

    private const MAX_RECIPIENTS = 30;

    private const MAX_CONDITION_DEPTH = 3;

    private const MAX_MESSAGE = 5000;

    /**
     * Known ids by table, loaded on first use.
     *
     * @var array<string, array<int, true>>
     */
    private array $known = [];

    /**
     * The settings stored on a form, in the shape `fromInput()` returns.
     *
     * @return array<string, mixed>
     */
    public static function of(Form $form): array
    {
        return [
            'catalog_enabled' => (bool)$form->catalog_enabled,
            'filing_rules' => array_values((array)($form->filing_rules ?? [])),
            'anchor' => is_array($form->anchor) ? $form->anchor : null,
            'route_to' => is_array($form->route_to) ? $form->route_to : null,
            'extra_recipients' => array_values((array)($form->extra_recipients ?? [])),
            'steward_can_view' => (bool)$form->steward_can_view,
            'confirmation_message' => $form->confirmation_message,
        ];
    }

    /**
     * Clean posted settings. Problems are keyed by the setting they belong to; with any problem, nothing
     * should be saved.
     *
     * @param array<string, mixed> $data Decoded settings, in the stored shape.
     * @param array<string, mixed>|null $schema The form's newest schema, to check the questions settings name.
     * @return array{0: array<string, mixed>, 1: array<string, list<string>>}
     */
    public function fromInput(array $data, ?array $schema): array
    {
        $errors = [];
        $types = $schema === null ? null : FormSchema::typesByKey($schema);

        $rules = [];
        $postedRules = is_array($data['filing_rules'] ?? null) ? array_values($data['filing_rules']) : [];
        if (count($postedRules) > self::MAX_RULES) {
            $errors['filing_rules'][] = __('Use at most {0} filing rules.', self::MAX_RULES);
            $postedRules = array_slice($postedRules, 0, self::MAX_RULES);
        }
        foreach ($postedRules as $i => $rule) {
            $clean = $this->rule($rule, $errors, $i + 1);
            if ($clean !== null) {
                $rules[] = $clean;
            }
        }

        $anchor = $this->anchor($data['anchor'] ?? null, $types, $errors);
        $route = $this->route($data['route_to'] ?? null, $types, $errors);

        $recipients = [];
        $postedRecipients = is_array($data['extra_recipients'] ?? null) ? array_values($data['extra_recipients']) : [];
        if (count($postedRecipients) > self::MAX_RECIPIENTS) {
            $errors['extra_recipients'][] = __('Use at most {0} extra recipients.', self::MAX_RECIPIENTS);
            $postedRecipients = array_slice($postedRecipients, 0, self::MAX_RECIPIENTS);
        }
        foreach ($postedRecipients as $i => $recipient) {
            $clean = $this->recipient($recipient, $types, $errors, $i + 1);
            if ($clean !== null) {
                $recipients[] = $clean;
            }
        }

        $message = trim((string)($data['confirmation_message'] ?? ''));
        if (mb_strlen($message) > self::MAX_MESSAGE) {
            $errors['confirmation_message'][] = __('Use at most {0} characters.', self::MAX_MESSAGE);
        }

        $enabled = !empty($data['catalog_enabled']);
        if ($enabled) {
            if ($rules === []) {
                $errors['filing_rules'][] = __('Add at least one filing rule, so someone can file the report.');
            }
            if ($anchor === null) {
                $errors['anchor'][] = __('Choose what each report is about.');
            } elseif ($route === null && $anchor['type'] !== 'office') {
                $errors['route_to'][] = __('Choose which office owns these reports.');
            }
        }

        return [[
            'catalog_enabled' => $enabled,
            'filing_rules' => $rules,
            'anchor' => $anchor,
            'route_to' => $route,
            'extra_recipients' => $recipients,
            'steward_can_view' => !empty($data['steward_can_view']),
            'confirmation_message' => $message === '' ? null : $message,
        ], $errors];
    }

    /**
     * Problems that stop a version being published: catalog settings that name questions the version lacks.
     *
     * @param array<string, mixed> $schema The version about to be published.
     * @return list<string>
     */
    public function publishProblems(Form $form, array $schema): array
    {
        [, $errors] = $this->fromInput(self::of($form), $schema);
        $problems = [];
        foreach ($errors as $messages) {
            foreach ($messages as $message) {
                $problems[] = $message;
            }
        }

        return array_values(array_unique($problems));
    }

    /**
     * Branch types the kingdom uses.
     *
     * @return list<string>
     */
    public static function branchTypes(): array
    {
        $types = StaticHelpers::getAppSetting('Branches.Types');

        return array_values(array_map('strval', is_array($types) ? $types : []));
    }

    /**
     * One filing rule.
     *
     * @param array<string, list<string>> $errors
     * @return array<string, mixed>|null
     */
    private function rule(mixed $rule, array &$errors, int $n): ?array
    {
        $type = is_array($rule) ? (string)($rule['type'] ?? '') : '';
        if (!isset(self::RULES[$type])) {
            $errors['filing_rules'][] = __('Filing rule {0}: choose who it allows.', $n);

            return null;
        }
        switch ($type) {
            case 'holds_office':
                $offices = $this->ids($rule['office_ids'] ?? [], 'Officers.Offices');
                $departments = $this->ids($rule['department_ids'] ?? [], 'Officers.Departments');
                if ($offices === [] && $departments === []) {
                    $errors['filing_rules'][] = __('Filing rule {0}: choose at least one office or department.', $n);

                    return null;
                }
                $branchTypes = $this->branchTypeList($rule['branch_types'] ?? []);

                return array_filter([
                    'type' => $type,
                    'office_ids' => $offices,
                    'department_ids' => $departments,
                    'include_deputies' => !empty($rule['include_deputies']),
                    'branch_types' => $branchTypes,
                ], fn($value) => $value !== []);
            case 'warranted_officer':
                return array_filter([
                    'type' => $type,
                    'department_ids' => $this->ids($rule['department_ids'] ?? [], 'Officers.Departments'),
                ], fn($value) => $value !== []);
            case 'authorized_for_activity':
                $activities = $this->ids($rule['activity_ids'] ?? [], 'Activities.Activities');
                if ($activities === []) {
                    $errors['filing_rules'][] = __('Filing rule {0}: choose at least one activity.', $n);

                    return null;
                }

                return ['type' => $type, 'activity_ids' => $activities];
            case 'responsible_staff':
                $days = $rule['days_after'] ?? self::RESPONSIBLE_DAYS_DEFAULT;
                if (
                    !(is_int($days) || (is_string($days) && ctype_digit($days)))
                    || (int)$days > self::RESPONSIBLE_DAYS_MAX
                ) {
                    $errors['filing_rules'][] = __(
                        'Filing rule {0}: use 0 to {1} days after the gathering.',
                        $n,
                        self::RESPONSIBLE_DAYS_MAX,
                    );

                    return null;
                }

                return array_filter([
                    'type' => $type,
                    'gathering_activity_ids' => $this->ids(
                        $rule['gathering_activity_ids'] ?? [],
                        'GatheringActivities',
                    ),
                    'days_after' => (int)$days,
                ], fn($value) => $value !== []);
            default:
                return ['type' => $type, 'require_membership' => !empty($rule['require_membership'])];
        }
    }

    /**
     * What each report is about.
     *
     * @param array<string, string>|null $types Field types by key.
     * @param array<string, list<string>> $errors
     * @return array<string, mixed>|null
     */
    private function anchor(mixed $anchor, ?array $types, array &$errors): ?array
    {
        if (!is_array($anchor) || ($anchor['type'] ?? '') === '') {
            return null;
        }
        $type = (string)$anchor['type'];
        if (!isset(self::ANCHORS[$type])) {
            $errors['anchor'][] = __('Choose what each report is about.');

            return null;
        }
        $clean = ['type' => $type];
        if ($type === 'gathering' || $type === 'branch') {
            $field = $this->fieldKey($anchor['field'] ?? null, $type, $types, $errors, 'anchor');
            if ($field !== null) {
                $clean['field'] = $field;
            }
        }
        if ($type === 'gathering') {
            $branchField = $this->fieldKey($anchor['branch_field'] ?? null, 'branch', $types, $errors, 'anchor');
            if ($branchField !== null) {
                $clean['branch_field'] = $branchField;
            }
        }

        return $clean;
    }

    /**
     * Which office owns each report.
     *
     * @param array<string, string>|null $types Field types by key.
     * @param array<string, list<string>> $errors
     * @return array<string, mixed>|null
     */
    private function route(mixed $route, ?array $types, array &$errors): ?array
    {
        if (!is_array($route) || ($route['by'] ?? '') === '') {
            return null;
        }
        $by = (string)$route['by'];
        if (!isset(self::ROUTES[$by])) {
            $errors['route_to'][] = __('Choose how the owning office is found.');

            return null;
        }
        $clean = ['by' => $by];
        switch ($by) {
            case 'office':
                $clean['office_ids'] = $this->ids($route['office_ids'] ?? [], 'Officers.Offices');
                if ($clean['office_ids'] === []) {
                    $errors['route_to'][] = __('Choose the office that owns these reports.');
                }
                break;
            case 'answer':
                $field = trim((string)($route['field'] ?? ''));
                $fieldType = $types[$field] ?? null;
                if ($field === '' || ($types !== null && !in_array($fieldType, self::ROUTE_ANSWER_TYPES, true))) {
                    $errors['route_to'][] = __('Choose a question with options, or an activity picker.');
                }
                $clean['field'] = $field;
                $map = [];
                foreach ((array)($route['map'] ?? []) as $value => $offices) {
                    $value = trim((string)$value);
                    $offices = $this->ids($offices, 'Officers.Offices');
                    if ($value !== '' && $offices !== []) {
                        $map[$value] = $offices;
                    }
                }
                $groups = [];
                foreach ((array)($route['group_map'] ?? []) as $group => $offices) {
                    $offices = $this->ids($offices, 'Officers.Offices');
                    if ($this->ids([$group], 'Activities.ActivityGroups') !== [] && $offices !== []) {
                        $groups[(string)(int)$group] = $offices;
                    }
                }
                if ($groups !== [] && $types !== null && $fieldType !== 'activity') {
                    $errors['route_to'][] = __('Activity groups only apply to an activity picker.');
                }
                if ($map === [] && $groups === []) {
                    $errors['route_to'][] = __('Say which office each answer sends the report to.');
                }
                if ($map !== []) {
                    $clean['map'] = $map;
                }
                if ($groups !== []) {
                    $clean['group_map'] = $groups;
                }
                break;
            default:
                $field = $this->fieldKey($route['field'] ?? null, 'office', $types, $errors, 'route_to');
                if ($field === null) {
                    $errors['route_to'][] = __('Choose the office picker the filer answers.');
                }
                $clean['field'] = (string)$field;
                $clean['target'] = ($route['target'] ?? '') === 'reports_to' ? 'reports_to' : 'office';
                $branchField = $this->fieldKey($route['branch_field'] ?? null, 'branch', $types, $errors, 'route_to');
                if ($branchField !== null) {
                    $clean['branch_field'] = $branchField;
                }
        }
        $fallback = $this->ids($route['fallback_office_ids'] ?? [], 'Officers.Offices');
        if ($fallback !== []) {
            $clean['fallback_office_ids'] = $fallback;
        }

        return $clean;
    }

    /**
     * One extra recipient.
     *
     * @param array<string, string>|null $types Field types by key.
     * @param array<string, list<string>> $errors
     * @return array<string, mixed>|null
     */
    private function recipient(mixed $recipient, ?array $types, array &$errors, int $n): ?array
    {
        if (!is_array($recipient)) {
            return null;
        }
        $clean = [];
        $address = trim((string)($recipient['address'] ?? ''));
        if ($address !== '' || isset($recipient['label'])) {
            $label = trim((string)($recipient['label'] ?? ''));
            if (filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
                $errors['extra_recipients'][] = __('Recipient {0}: enter an email address.', $n);

                return null;
            }
            if ($label === '' || mb_strlen($label) > 100) {
                $errors['extra_recipients'][] = __(
                    'Recipient {0}: name the mailbox in up to 100 characters, as filers will see it.',
                    $n,
                );

                return null;
            }
            $clean = ['address' => $address, 'label' => $label];
        } else {
            $office = $this->ids([$recipient['office_id'] ?? null], 'Officers.Offices');
            if ($office === []) {
                $errors['extra_recipients'][] = __('Recipient {0}: choose an office or enter an email address.', $n);

                return null;
            }
            $branch = (string)($recipient['branch'] ?? 'same_branch');
            if (!isset(self::BRANCH_RESOLUTIONS[$branch])) {
                $branch = 'same_branch';
            }
            $clean = ['office_id' => $office[0], 'branch' => $branch];
            if ($branch === 'ancestor_of_type') {
                $type = trim((string)($recipient['branch_type'] ?? ''));
                if (!in_array($type, self::branchTypes(), true)) {
                    $errors['extra_recipients'][] = __('Recipient {0}: choose the branch type to look for.', $n);

                    return null;
                }
                $clean['branch_type'] = $type;
            }
            $field = $this->fieldKey($recipient['field'] ?? null, 'branch', $types, $errors, 'extra_recipients');
            if ($field !== null && $branch !== 'kingdom') {
                $clean['field'] = $field;
            }
        }
        if (isset($recipient['when']) && $recipient['when'] !== null && $recipient['when'] !== []) {
            $when = $this->condition($recipient['when'], $types, $errors, $n, 0);
            if ($when === null) {
                return null;
            }
            $clean['when'] = $when;
        }

        return $clean;
    }

    /**
     * A recipient's condition: answer tests in the form-logic shape, the owning branch's type
     * (`branch_type_in`), or whether the owning branch is under a branch (`under_branch`), combined with
     * `all` or `any`. Branch tests may look at a branch picker's answer instead (`field`).
     *
     * @param array<string, string>|null $types Field types by key.
     * @param array<string, list<string>> $errors
     * @return array<string, mixed>|null
     */
    private function condition(mixed $when, ?array $types, array &$errors, int $n, int $depth): ?array
    {
        $invalid = function () use (&$errors, $n): null {
            $errors['extra_recipients'][] = __('Recipient {0}: the condition is incomplete.', $n);

            return null;
        };
        if (!is_array($when) || array_is_list($when) || $depth > self::MAX_CONDITION_DEPTH) {
            return $invalid();
        }
        foreach (['all', 'any'] as $join) {
            if (isset($when[$join])) {
                $members = [];
                foreach (array_values((array)$when[$join]) as $member) {
                    $clean = $this->condition($member, $types, $errors, $n, $depth + 1);
                    if ($clean === null) {
                        return null;
                    }
                    $members[] = $clean;
                }

                return $members === [] ? $invalid() : [$join => $members];
            }
        }
        if (isset($when['branch_type_in']) || isset($when['under_branch'])) {
            $clean = [];
            if (isset($when['branch_type_in'])) {
                $clean['branch_type_in'] = $this->branchTypeList($when['branch_type_in']);
                if ($clean['branch_type_in'] === []) {
                    return $invalid();
                }
            } else {
                $branch = $this->ids([$when['under_branch']], 'Branches');
                if ($branch === []) {
                    return $invalid();
                }
                $clean['under_branch'] = $branch[0];
            }
            $field = $this->fieldKey($when['field'] ?? null, 'branch', $types, $errors, 'extra_recipients');
            if ($field !== null) {
                $clean['field'] = $field;
            }

            return $clean;
        }
        $field = trim((string)($when['field'] ?? ''));
        if ($field === '' || ($types !== null && !isset($types[$field]))) {
            $errors['extra_recipients'][] = __(
                'Recipient {0}: the condition names a question the form doesn\'t have.',
                $n,
            );

            return null;
        }
        foreach (['equals', 'in', 'includes', 'not_empty'] as $test) {
            if (array_key_exists($test, $when)) {
                $value = $when[$test];
                if ($test === 'in') {
                    $value = array_values(array_filter((array)$value, 'is_scalar'));
                } elseif ($test === 'not_empty') {
                    $value = true;
                } elseif (!is_scalar($value)) {
                    return $invalid();
                }

                return ['field' => $field, $test => $value];
            }
        }

        return $invalid();
    }

    /**
     * A picker question's key, checked against the schema. Empty means none.
     *
     * @param array<string, string>|null $types Field types by key.
     * @param array<string, list<string>> $errors
     */
    private function fieldKey(mixed $key, string $type, ?array $types, array &$errors, string $setting): ?string
    {
        $key = trim((string)$key);
        if ($key === '') {
            return null;
        }
        if ($types !== null && ($types[$key] ?? null) !== $type) {
            $errors[$setting][] = __(
                'The form has no {0} picker with the key "{1}".',
                mb_strtolower(__(FormSchema::TYPE_LABELS[$type] ?? $type)),
                $key,
            );

            return null;
        }

        return $key;
    }

    /**
     * Branch types from a posted list, keeping only types the kingdom uses.
     *
     * @return list<string>
     */
    private function branchTypeList(mixed $posted): array
    {
        $types = array_values(array_unique(array_map(
            fn($type) => trim((string)$type),
            array_filter((array)$posted, 'is_scalar'),
        )));

        return array_values(array_intersect($types, self::branchTypes()));
    }

    /**
     * Ids from a posted list (or a single id) that exist in a table, in the order given.
     *
     * @return list<int>
     */
    private function ids(mixed $posted, string $table): array
    {
        $posted = is_array($posted) ? $posted : [$posted];
        $ids = [];
        foreach ($posted as $id) {
            if ((is_int($id) || (is_string($id) && ctype_digit($id))) && (int)$id > 0) {
                $ids[(int)$id] = (int)$id;
            }
        }
        if ($ids === []) {
            return [];
        }
        if (!isset($this->known[$table])) {
            $this->known[$table] = [];
        }
        $missing = array_diff_key($ids, $this->known[$table]);
        if ($missing !== []) {
            $found = $this->fetchTable($table)->find()
                ->select(['id'])
                ->where(['id IN' => array_values($missing)])
                ->enableHydration(false)
                ->all();
            foreach ($found as $row) {
                $this->known[$table][(int)$row['id']] = true;
            }
        }

        return array_values(array_filter($ids, fn($id) => isset($this->known[$table][$id])));
    }
}
