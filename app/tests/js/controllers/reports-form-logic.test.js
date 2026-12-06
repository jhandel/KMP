import {
    describeCondition,
    describeRule,
    earlierInputFields,
    evaluateCondition,
    fieldsByKey,
    isEmptyValue,
    keyFromLabel,
    moveField,
    newField,
    ruleProblems,
    testsForType,
} from '../../../plugins/Reports/assets/js/form-logic.js';

const schema = () => ({
    sections: [
        {
            key: 'health', title: 'Group health', fields: [
                { key: 'demo_soon', type: 'yes_no', label: 'Demo coming up' },
                { key: 'kind', type: 'select', label: 'Kind of demo', options: ['School', 'Fair'] },
                { key: 'ready', type: 'checklist', label: 'Readiness', options: ['Tent', 'Loaner gear'] },
                { key: 'note', type: 'display_text', text: 'Thanks' },
            ],
        },
        { key: 'numbers', title: 'Numbers', fields: [{ key: 'newcomers', type: 'number', label: 'Newcomers' }] },
    ],
});

describe('evaluateCondition', () => {
    const answers = { demo_soon: true, kind: 'Fair', ready: ['Tent'], newcomers: 3, empty: null };
    const valueOf = (key) => answers[key] ?? null;

    test('a missing rule always shows', () => {
        expect(evaluateCondition(undefined, valueOf)).toBe(true);
    });

    test.each([
        [{ field: 'demo_soon', equals: true }, true],
        [{ field: 'demo_soon', equals: false }, false],
        [{ field: 'kind', in: ['School', 'Fair'] }, true],
        [{ field: 'kind', equals: 'School' }, false],
        [{ field: 'ready', includes: 'Tent' }, true],
        [{ field: 'ready', includes: 'Loaner gear' }, false],
        [{ field: 'newcomers', equals: 3 }, true],
        [{ field: 'empty', not_empty: true }, false],
        [{ field: 'newcomers', not_empty: true }, true],
    ])('%j → %s', (condition, expected) => {
        expect(evaluateCondition(condition, valueOf)).toBe(expected);
    });

    test('all and any groups combine conditions, including nested groups', () => {
        expect(evaluateCondition({ all: [{ field: 'demo_soon', equals: true }, { field: 'kind', equals: 'Fair' }] }, valueOf)).toBe(true);
        expect(evaluateCondition({ all: [{ field: 'demo_soon', equals: true }, { field: 'kind', equals: 'School' }] }, valueOf)).toBe(false);
        expect(evaluateCondition({ any: [{ field: 'kind', equals: 'School' }, { all: [{ field: 'ready', includes: 'Tent' }] }] }, valueOf)).toBe(true);
    });

    test('"No" counts as answered but an unticked box does not', () => {
        expect(isEmptyValue(false)).toBe(true);
        expect(evaluateCondition({ field: 'x', not_empty: true }, () => false)).toBe(false);
        expect(isEmptyValue('  ')).toBe(true);
        expect(isEmptyValue([])).toBe(true);
        expect(isEmptyValue(0)).toBe(false);
    });
});

describe('plain-words rules', () => {
    test('describes a single condition and groups', () => {
        const fields = fieldsByKey(schema());
        expect(describeRule('Readiness', { field: 'demo_soon', equals: true }, fields))
            .toBe('Show “Readiness” when “Demo coming up” is Yes');
        expect(describeCondition({ any: [{ field: 'kind', in: ['School', 'Fair'] }, { field: 'newcomers', not_empty: true }] }, fields))
            .toBe('“Kind of demo” is “School” or “Fair” or “Newcomers” is answered');
        expect(describeCondition({ all: [{ field: 'ready', includes: 'Tent' }, { any: [{ field: 'demo_soon', equals: false }, { field: 'kind', equals: 'Fair' }] }] }, fields))
            .toBe('“Readiness” includes “Tent” and (“Demo coming up” is No or “Kind of demo” is “Fair”)');
    });

    test('names a missing question instead of failing', () => {
        expect(describeCondition({ field: 'gone', equals: true }, {})).toBe('“gone” (missing question) is Yes');
    });
});

describe('ruleProblems', () => {
    test('flags missing, later, display-only and self references', () => {
        const s = schema();
        s.sections[0].fields[1].show_if = { field: 'gone', equals: 'x' };
        s.sections[0].fields[2].show_if = { field: 'newcomers', not_empty: true };
        s.sections[1].show_if = { field: 'note', not_empty: true };
        s.sections[1].fields[0].show_if = { field: 'newcomers', not_empty: true };
        const problems = ruleProblems(s);
        expect(problems.kind[0]).toMatch(/no longer exists/);
        expect(problems.ready[0]).toMatch(/comes later/);
        expect(problems.numbers[0]).toMatch(/display text/);
        expect(problems.newcomers[0]).toMatch(/its own question/);
        expect(problems.demo_soon).toBeUndefined();
    });
});

describe('schema helpers', () => {
    test('keys come from labels and stay unique', () => {
        expect(keyFromLabel('Newcomers this month')).toBe('newcomers_this_month');
        expect(keyFromLabel('Newcomers this month', ['newcomers_this_month'])).toBe('newcomers_this_month_2');
        expect(keyFromLabel('3 practices')).toBe('q_3_practices');
        expect(keyFromLabel('Équipe & Co.')).toBe('equipe_co');
        expect(keyFromLabel('')).toBe('question');
    });

    test('rules may only use earlier questions that have answers', () => {
        const s = schema();
        expect(earlierInputFields(s, 0, 2).map((f) => f.key)).toEqual(['demo_soon', 'kind']);
        expect(earlierInputFields(s, 1, null).map((f) => f.key)).toEqual(['demo_soon', 'kind', 'ready']);
        expect(earlierInputFields(s, 0, 0)).toEqual([]);
    });

    test('moving past the edge of a section moves into the neighbouring section', () => {
        const s = schema();
        expect(moveField(s, 1, 0, -1)).toEqual({ section: 0, field: 4 });
        expect(s.sections[0].fields[4].key).toBe('newcomers');
        expect(s.sections[1].fields).toHaveLength(0);
        expect(moveField(s, 0, 0, -1)).toBeNull();
        expect(moveField(s, 0, 0, 1)).toEqual({ section: 0, field: 1 });
        expect(s.sections[0].fields[1].key).toBe('demo_soon');
    });

    test('tests offered depend on the question type', () => {
        expect(testsForType('yes_no')).toEqual(['equals', 'not_empty']);
        expect(testsForType('checklist')).toEqual(['includes', 'not_empty']);
        expect(testsForType('member')).toEqual(['not_empty']);
        expect(testsForType('heading')).toEqual([]);
    });

    test('new fields carry the settings their type needs', () => {
        expect(newField('select', [], 'Dropdown').options).toHaveLength(2);
        expect(newField('table', [], 'Table').columns[0].key).toBe('column_1');
        expect(newField('attestation', []).statement).toMatch(/confirm/);
        expect(newField('text', ['new_short_text_question'], 'Short text').key).toBe('new_short_text_question_2');
    });
});
