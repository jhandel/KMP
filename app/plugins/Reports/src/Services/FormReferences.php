<?php
declare(strict_types=1);

namespace Reports\Services;

use Cake\ORM\Locator\LocatorAwareTrait;

/**
 * Swaps the record ids a shared form document holds for names, and back.
 *
 * Ids only mean something inside one kingdom, so an exported form names the offices, departments,
 * activities and other records it refers to, and importing finds each name among the kingdom's own records.
 * This class knows every place a form document keeps a reference: picker filters and data block filters in
 * the schema, catalog settings (filing rules, routing, extra recipients and the branch a recipient's
 * condition names), schedules and triggers. The document keeps each setting's key (`office_ids`,
 * `office_id`) and only swaps the values; maps keyed by a record (`group_map`, `office_map`) swap their keys
 * too.
 *
 * Some of those lists are limits: a picker offers only the offices of the listed departments, a data block
 * shows only the listed gathering types, a filing rule lets only warranted officers of the listed departments
 * file. An empty limit means "no limit", so leaving out every name of one would quietly widen the form, and
 * leaving out any name of an "all except" list would include what it kept out. `lostLimits()` finds those
 * before an import, so the designer matches the names or chooses the wider scope knowingly. A limit whose
 * records were all removed before the export is written as `REMOVED`, which matches nothing, so it is asked
 * about too instead of leaving as "no limit".
 */
class FormReferences
{
    use LocatorAwareTrait;

    /** Record kinds a document refers to: the table that holds them and how people call them. */
    public const KINDS = [
        'department' => ['table' => 'Officers.Departments', 'label' => 'Departments'],
        'office' => ['table' => 'Officers.Offices', 'label' => 'Offices'],
        'activity' => ['table' => 'Activities.Activities', 'label' => 'Authorization activities'],
        'activity_group' => ['table' => 'Activities.ActivityGroups', 'label' => 'Activity groups'],
        'gathering_type' => ['table' => 'GatheringTypes', 'label' => 'Gathering types'],
        'gathering_activity' => ['table' => 'GatheringActivities', 'label' => 'Gathering activities'],
        'award_domain' => ['table' => 'Awards.Domains', 'label' => 'Award domains'],
        'report_form' => ['table' => 'Reports.Forms', 'label' => 'Report forms'],
        'branch' => ['table' => 'Branches', 'label' => 'Branches'],
    ];

    /** What an exported limit holds when every record it named has been removed. */
    public const REMOVED = '(removed record)';

    /** Picker filter settings holding record lists, by picker type. */
    private const PICKER_FILTERS = [
        'office' => ['department_ids' => 'department'],
        'activity' => ['activity_group_ids' => 'activity_group'],
    ];

    /** Data block filter settings holding record lists. */
    private const BLOCK_FILTERS = [
        'gathering_type_ids' => 'gathering_type',
        'exclude_gathering_type_ids' => 'gathering_type',
        'activity_ids' => 'activity',
        'award_domain_ids' => 'award_domain',
        'office_ids' => 'office',
        'department_ids' => 'department',
        'form_ids' => 'report_form',
    ];

    /** Filing rule settings holding record lists. */
    private const RULE_LISTS = [
        'office_ids' => 'office',
        'department_ids' => 'department',
        'activity_ids' => 'activity',
        'gathering_activity_ids' => 'gathering_activity',
    ];

    /** A list that narrows something; empty means no limit. */
    public const LIMIT_ONLY = 'only';

    /** A list that keeps records out; every name left out lets its record back in. */
    public const LIMIT_EXCEPT = 'except';

    /** Data block filters that are limits. Every picker filter is a `LIMIT_ONLY`. */
    private const BLOCK_LIMITS = [
        'gathering_type_ids' => self::LIMIT_ONLY,
        'exclude_gathering_type_ids' => self::LIMIT_EXCEPT,
        'activity_ids' => self::LIMIT_ONLY,
        'award_domain_ids' => self::LIMIT_ONLY,
        'office_ids' => self::LIMIT_ONLY,
        'department_ids' => self::LIMIT_ONLY,
        'form_ids' => self::LIMIT_ONLY,
    ];

    /**
     * Filing rule lists that are limits, by rule type. The other rules need their lists to allow anyone at
     * all (`holds_office`, `authorized_for_activity`), so losing names only narrows them.
     */
    private const RULE_LIMITS = [
        'warranted_officer' => ['department_ids' => self::LIMIT_ONLY],
        'responsible_staff' => ['gathering_activity_ids' => self::LIMIT_ONLY],
    ];

    /**
     * Names by id and ids by lower-case name, per kind, loaded on first use.
     *
     * @var array<string, array{names: array<int, string>, ids: array<string, int>}>
     */
    private array $records = [];

    /**
     * Replace the ids in a document with the names of the records they point to, leaving out ids that no
     * longer point to anything. A narrowing list left with no names keeps `REMOVED` in their place: it was a
     * limit, and an empty list would read as "no limit".
     *
     * @param array<string, mixed> $document
     * @return array<string, mixed>
     */
    public function toNames(array $document): array
    {
        return $this->walk($document, function (string $kind, array $values, array $place = []): array {
            $names = [];
            foreach ($values as $value) {
                $name = is_numeric($value) ? ($this->load($kind)['names'][(int)$value] ?? null) : null;
                if ($name !== null) {
                    $names[] = $name;
                }
            }
            if ($names === [] && $values !== [] && ($place['limit'] ?? null) === self::LIMIT_ONLY) {
                $names[] = self::REMOVED;
            }

            return $names;
        });
    }

    /**
     * Every name a document refers to, by kind, in the order first seen.
     *
     * @param array<string, mixed> $document A document holding names.
     * @return array<string, list<string>>
     */
    public function names(array $document): array
    {
        $found = [];
        $this->walk($document, function (string $kind, array $values) use (&$found): array {
            foreach ($values as $value) {
                $name = trim((string)$value);
                if ($name !== '' && !in_array($name, $found[$kind] ?? [], true)) {
                    $found[$kind][] = $name;
                }
            }

            return $values;
        });

        $ordered = [];
        foreach (array_keys(self::KINDS) as $kind) {
            if (isset($found[$kind])) {
                $ordered[$kind] = $found[$kind];
            }
        }

        return $ordered;
    }

    /**
     * The kingdom's record for each name, matched without regard to case, or null when it has none.
     *
     * @param array<string, list<string>> $names Names by kind, as `names()` returns them.
     * @return array<string, array<string, int|null>>
     */
    public function match(array $names): array
    {
        $matched = [];
        foreach ($names as $kind => $list) {
            foreach ($list as $name) {
                $matched[$kind][$name] = $this->idFor($kind, $name);
            }
        }

        return $matched;
    }

    /**
     * Replace the names in a document with ids through a mapping, leaving out names mapped to nothing.
     *
     * @param array<string, mixed> $document A document holding names.
     * @param array<string, array<string, int|null>> $mapping Record id by kind and name.
     * @return array{0: array<string, mixed>, 1: list<string>} The document with ids, and a note for each
     *     name left out.
     */
    public function toIds(array $document, array $mapping): array
    {
        $notes = [];
        $converted = $this->walk($document, function (string $kind, array $values) use ($mapping, &$notes): array {
            $ids = [];
            foreach ($values as $value) {
                $name = trim((string)$value);
                $id = $mapping[$kind][$name] ?? null;
                if ($id === null) {
                    $notes[] = __('This kingdom has no "{0}"; it was left out.', $name);
                    continue;
                }
                if (!in_array((int)$id, $ids, true)) {
                    $ids[] = (int)$id;
                }
            }

            return $ids;
        });

        return [$converted, array_values(array_unique($notes))];
    }

    /**
     * The limits a mapping would remove from a document: a narrowing list with none of its names matched
     * (it would become "no limit"), and an "all except" list with any name unmatched.
     *
     * @param array<string, mixed> $document A document holding names.
     * @param array<string, array<string, int|null>> $mapping Record id by kind and name.
     * @return list<array{where: string, kind: string, limit: string, names: list<string>, message: string}>
     *   Where each limit is, the names behind it that have no match, and a sentence for the designer.
     */
    public function lostLimits(array $document, array $mapping): array
    {
        $lost = [];
        $this->walk($document, function (string $kind, array $values, array $place = []) use ($mapping, &$lost): array {
            $limit = $place['limit'] ?? null;
            $names = array_values(array_unique(array_filter(
                array_map(fn($value): string => trim((string)$value), $values),
                fn(string $name): bool => $name !== '',
            )));
            if ($limit === null || $names === []) {
                return $values;
            }
            $unmatched = array_values(array_filter(
                $names,
                fn(string $name): bool => ($mapping[$kind][$name] ?? null) === null,
            ));
            $gone = $limit === self::LIMIT_EXCEPT ? $unmatched !== [] : count($unmatched) === count($names);
            if (!$gone) {
                return $values;
            }
            $where = (string)($place['where'] ?? '');
            $label = mb_strtolower(__(self::KINDS[$kind]['label']));
            $lost[] = [
                'where' => $where,
                'kind' => $kind,
                'limit' => $limit,
                'names' => $unmatched,
                'message' => $limit === self::LIMIT_EXCEPT
                    ? __(
                        '{0} leaves out these {1}: {2}. Without a match they would be included.',
                        $where,
                        $label,
                        implode(', ', $unmatched),
                    )
                    : __(
                        '{0} is limited to these {1}: {2}. Without a match the limit would be dropped.',
                        $where,
                        $label,
                        implode(', ', $unmatched),
                    ),
            ];

            return $values;
        });

        return $lost;
    }

    /**
     * The kingdom's records of one kind, by id, sorted by name.
     *
     * @return array<int, string>
     */
    public function choices(string $kind): array
    {
        $names = $this->load($kind)['names'];
        asort($names, SORT_NATURAL | SORT_FLAG_CASE);

        return $names;
    }

    /**
     * Whether an id is one of the kingdom's records of a kind.
     */
    public function exists(string $kind, int $id): bool
    {
        return isset($this->load($kind)['names'][$id]);
    }

    /**
     * One record's id by name, without regard to case.
     */
    public function idFor(string $kind, string $name): ?int
    {
        return $this->load($kind)['ids'][mb_strtolower(trim($name))] ?? null;
    }

    /**
     * Apply a conversion to every reference in a document.
     *
     * @param array<string, mixed> $document
     * @param callable(string, list<mixed>, array{where?: string, limit?: string|null}=): list<mixed> $convert
     *   Converts one list of references of a kind. It is also told where the list is, in words, and whether
     *   the list is a limit (`LIMIT_ONLY`, `LIMIT_EXCEPT`).
     * @return array<string, mixed>
     */
    private function walk(array $document, callable $convert): array
    {
        if (is_array($document['schema']['sections'] ?? null)) {
            foreach ($document['schema']['sections'] as $s => $section) {
                foreach ((array)($section['fields'] ?? []) as $f => $field) {
                    if (is_array($field)) {
                        $document['schema']['sections'][$s]['fields'][$f] = $this->field($field, $convert);
                    }
                }
            }
        }
        if (is_array($document['catalog'] ?? null)) {
            $document['catalog'] = $this->catalog($document['catalog'], $convert);
        }
        $n = 0;
        foreach ((array)($document['schedules'] ?? []) as $i => $schedule) {
            $n++;
            if (is_array($schedule)) {
                $document['schedules'][$i] = $this->schedule($schedule, $convert, $n);
            }
        }
        $n = 0;
        foreach ((array)($document['triggers'] ?? []) as $i => $trigger) {
            $n++;
            if (is_array($trigger) && is_array($trigger['config'] ?? null)) {
                $document['triggers'][$i]['config'] = $this->triggerConfig($trigger['config'], $convert, $n);
            }
        }

        return $document;
    }

    /**
     * @param array<string, mixed> $field
     * @param callable(string, list<mixed>): list<mixed> $convert
     * @return array<string, mixed>
     */
    private function field(array $field, callable $convert): array
    {
        $type = (string)($field['type'] ?? '');
        $label = trim((string)($field['label'] ?? '')) ?: (string)($field['key'] ?? '');
        if (is_array($field['filter'] ?? null)) {
            $keys = self::PICKER_FILTERS[$type] ?? [];
            $field['filter'] = $this->lists(
                $field['filter'],
                $keys,
                $convert,
                __('The question "{0}"', $label),
                array_fill_keys(array_keys($keys), self::LIMIT_ONLY),
            );
        }
        if ($type === FormSchema::DATA_BLOCK && is_array($field['filters'] ?? null)) {
            $field['filters'] = $this->lists(
                $field['filters'],
                self::BLOCK_FILTERS,
                $convert,
                __('The data block "{0}"', $label),
                self::BLOCK_LIMITS,
            );
        }

        return $field;
    }

    /**
     * @param array<string, mixed> $catalog
     * @param callable(string, list<mixed>): list<mixed> $convert
     * @return array<string, mixed>
     */
    private function catalog(array $catalog, callable $convert): array
    {
        $n = 0;
        foreach ((array)($catalog['filing_rules'] ?? []) as $i => $rule) {
            $n++;
            if (is_array($rule)) {
                $catalog['filing_rules'][$i] = $this->lists(
                    $rule,
                    self::RULE_LISTS,
                    $convert,
                    __('Filing rule {0}', $n),
                    self::RULE_LIMITS[(string)($rule['type'] ?? '')] ?? [],
                );
            }
        }
        if (is_array($catalog['route_to'] ?? null)) {
            $route = $this->lists(
                $catalog['route_to'],
                ['office_ids' => 'office', 'fallback_office_ids' => 'office'],
                $convert,
            );
            if (is_array($route['map'] ?? null)) {
                foreach ($route['map'] as $answer => $offices) {
                    $route['map'][$answer] = $convert('office', array_values((array)$offices));
                }
            }
            if (is_array($route['group_map'] ?? null)) {
                $route['group_map'] = $this->keyedMap($route['group_map'], 'activity_group', $convert);
            }
            $catalog['route_to'] = $route;
        }
        if (is_array($catalog['extra_recipients'] ?? null)) {
            $catalog['extra_recipients'] = $this->recipients($catalog['extra_recipients'], $convert);
        }

        return $catalog;
    }

    /**
     * @param array<string, mixed> $schedule
     * @param callable(string, list<mixed>): list<mixed> $convert
     * @param int $n Its position among the document's schedules.
     * @return array<string, mixed>
     */
    private function schedule(array $schedule, callable $convert, int $n = 1): array
    {
        $schedule = $this->single($schedule, 'office_id', 'office', $convert);
        if (is_array($schedule['stand_in_config'] ?? null)) {
            // "Another officer of the branch" may be limited to departments; no list means any officer.
            $schedule['stand_in_config'] = $this->lists(
                $schedule['stand_in_config'],
                ['department_ids' => 'department', 'activity_ids' => 'activity'],
                $convert,
                __('Who else may file for schedule {0}', $n),
                ['department_ids' => self::LIMIT_ONLY],
            );
        }
        if (is_array($schedule['extra_recipients'] ?? null)) {
            $schedule['extra_recipients'] = $this->recipients($schedule['extra_recipients'], $convert);
        }

        return $schedule;
    }

    /**
     * @param array<string, mixed> $config
     * @param callable(string, list<mixed>): list<mixed> $convert
     * @param int $n Its position among the document's triggers.
     * @return array<string, mixed>
     */
    private function triggerConfig(array $config, callable $convert, int $n = 1): array
    {
        $config = $this->lists($config, [
            'activity_ids' => 'gathering_activity',
            'exclude_gathering_type_ids' => 'gathering_type',
            'default_office_ids' => 'office',
        ], $convert, __('Gathering trigger {0}', $n), ['exclude_gathering_type_ids' => self::LIMIT_EXCEPT]);
        if (is_array($config['office_map'] ?? null)) {
            $config['office_map'] = $this->keyedMap($config['office_map'], 'gathering_activity', $convert);
        }

        return $config;
    }

    /**
     * Extra recipients, each naming an office or a fixed address, and sometimes a condition for when they
     * get the report. A recipient whose office or whose condition's branch converts to nothing is left out:
     * without the condition it would get every report.
     *
     * @param array<mixed> $recipients
     * @param callable(string, list<mixed>): list<mixed> $convert
     * @return list<mixed>
     */
    private function recipients(array $recipients, callable $convert): array
    {
        $kept = [];
        foreach ($recipients as $recipient) {
            if (!is_array($recipient)) {
                continue;
            }
            if (array_key_exists('office_id', $recipient)) {
                $recipient = $this->single($recipient, 'office_id', 'office', $convert);
                if (!array_key_exists('office_id', $recipient)) {
                    continue;
                }
            }
            if (is_array($recipient['when'] ?? null)) {
                $recipient['when'] = $this->condition($recipient['when'], $convert);
                if ($recipient['when'] === null) {
                    continue;
                }
            }
            $kept[] = $recipient;
        }

        return $kept;
    }

    /**
     * A recipient's condition (`CatalogSettings::condition`): the branch of an `under_branch` test, at any
     * depth of `all` and `any`.
     *
     * @param array<mixed> $when
     * @param callable(string, list<mixed>): list<mixed> $convert
     * @return array<mixed>|null Null when a branch it names converts to nothing.
     */
    private function condition(array $when, callable $convert): ?array
    {
        foreach (['all', 'any'] as $join) {
            if (is_array($when[$join] ?? null)) {
                foreach ($when[$join] as $i => $member) {
                    if (!is_array($member)) {
                        continue;
                    }
                    $member = $this->condition($member, $convert);
                    if ($member === null) {
                        return null;
                    }
                    $when[$join][$i] = $member;
                }
            }
        }
        if (isset($when['under_branch'])) {
            $branch = $convert('branch', [$when['under_branch']]);
            if ($branch === []) {
                return null;
            }
            $when['under_branch'] = $branch[0];
        }

        return $when;
    }

    /**
     * Convert the listed keys of an entry, keeping other keys as they are.
     *
     * @param array<string, mixed> $entry
     * @param array<string, string> $keys Kind by key.
     * @param callable(string, list<mixed>): list<mixed> $convert
     * @param string $where Where the entry is, in words a designer reads.
     * @param array<string, string> $limits Which of the keys are limits, and of which sort.
     * @return array<string, mixed>
     */
    private function lists(array $entry, array $keys, callable $convert, string $where = '', array $limits = []): array
    {
        foreach ($keys as $key => $kind) {
            if (array_key_exists($key, $entry) && is_array($entry[$key])) {
                $entry[$key] = $convert(
                    $kind,
                    array_values($entry[$key]),
                    ['where' => $where, 'limit' => $limits[$key] ?? null],
                );
            }
        }

        return $entry;
    }

    /**
     * Convert one reference, removing the key when it converts to nothing.
     *
     * @param array<string, mixed> $entry
     * @param callable(string, list<mixed>): list<mixed> $convert
     * @return array<string, mixed>
     */
    private function single(array $entry, string $key, string $kind, callable $convert): array
    {
        if (!isset($entry[$key])) {
            return $entry;
        }
        $converted = $convert($kind, [$entry[$key]]);
        if ($converted === []) {
            unset($entry[$key]);
        } else {
            $entry[$key] = $converted[0];
        }

        return $entry;
    }

    /**
     * A map keyed by a record of one kind whose values are office lists.
     *
     * @param array<mixed> $map
     * @param callable(string, list<mixed>): list<mixed> $convert
     * @return array<string, list<mixed>>
     */
    private function keyedMap(array $map, string $kind, callable $convert): array
    {
        $converted = [];
        foreach ($map as $key => $offices) {
            $keys = $convert($kind, [$key]);
            $values = $convert('office', array_values((array)$offices));
            if ($keys !== [] && $values !== []) {
                $converted[(string)$keys[0]] = $values;
            }
        }

        return $converted;
    }

    /**
     * @return array{names: array<int, string>, ids: array<string, int>}
     */
    private function load(string $kind): array
    {
        if (!isset($this->records[$kind])) {
            $rows = $this->fetchTable(self::KINDS[$kind]['table'])->find()
                ->select(['id', 'name'])
                ->orderBy(['id' => 'ASC'])
                ->enableHydration(false)
                ->all();
            $records = ['names' => [], 'ids' => []];
            foreach ($rows as $row) {
                $name = trim((string)$row['name']);
                $records['names'][(int)$row['id']] = $name;
                $records['ids'][mb_strtolower($name)] ??= (int)$row['id'];
            }
            $this->records[$kind] = $records;
        }

        return $this->records[$kind];
    }
}
