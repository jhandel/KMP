import {
    applyBlockEdit,
    newDataBlock,
    questionChoices,
    resetForSource,
} from '../../../plugins/Reports/assets/js/data-block-designer.js';

const catalogue = {
    sources: {
        'core.submitter': { label: 'Filer details', scoped: false, periodic: false },
        'core.gatherings': { label: 'Gatherings', scoped: true, periodic: true },
    },
};

const input = (prop, value, extra = {}) => {
    const el = document.createElement('input');
    el.dataset.blockProp = prop;
    el.value = value;
    Object.assign(el, extra);
    return el;
};

const boxes = (prop, values, checked, numeric = false) => {
    const container = document.createElement('div');
    values.forEach((value) => {
        const box = document.createElement('input');
        box.type = 'checkbox';
        box.dataset.blockProp = prop;
        if (numeric) box.dataset.numeric = 'true';
        box.value = String(value);
        box.checked = checked.includes(value);
        container.appendChild(box);
    });
    return container;
};

describe('data block designer', () => {
    test('a new block gets the defaults its source accepts', () => {
        expect(newDataBlock('core.gatherings', catalogue, 'gatherings')).toEqual({
            key: 'gatherings',
            type: 'data_block',
            label: 'Gatherings',
            source: 'core.gatherings',
            scope: 'branch',
            period: 'report_period',
        });
        expect(newDataBlock('core.submitter', catalogue, 'filer')).toEqual({
            key: 'filer', type: 'data_block', label: 'Filer details', source: 'core.submitter',
        });
    });

    test('changing the source drops settings the new source does not take', () => {
        const field = {
            key: 'b', type: 'data_block', source: 'core.submitter', scope: 'region', region_type: 'Region',
            period: 'rolling', rolling_days: 30, filters: { deputies_only: true }, with: ['x'], display: { mode: 'table' },
        };
        resetForSource(field, catalogue);
        expect(field).toEqual({ key: 'b', type: 'data_block', source: 'core.submitter', label: 'Filer details' });

        const result = applyBlockEdit(field, input('source', 'core.gatherings'), catalogue, document.createElement('div'));
        expect(result).toEqual({ rerender: true });
        expect(field).toMatchObject({ source: 'core.gatherings', scope: 'branch', period: 'report_period' });
    });

    test('scope and period edits add and remove their extra settings', () => {
        const field = newDataBlock('core.gatherings', catalogue, 'g');
        const none = document.createElement('div');

        applyBlockEdit(field, input('scope', 'region'), catalogue, none);
        expect(field.region_type).toBe('Region');
        applyBlockEdit(field, input('scope', 'kingdom'), catalogue, none);
        expect(field).not.toHaveProperty('region_type');

        applyBlockEdit(field, input('period', 'rolling'), catalogue, none);
        expect(field.rolling_days).toBe(90);
        applyBlockEdit(field, input('rolling_days', '45.7'), catalogue, none);
        expect(field.rolling_days).toBe(45);
        applyBlockEdit(field, input('period', 'report_period'), catalogue, none);
        expect(field).not.toHaveProperty('rolling_days');
    });

    test('list settings read every ticked box and disappear when none are ticked', () => {
        const field = newDataBlock('core.gatherings', catalogue, 'g');

        const types = boxes('filters.gathering_type_ids', [1, 2, 3], [1, 3], true);
        applyBlockEdit(field, types.firstChild, catalogue, types);
        expect(field.filters).toEqual({ gathering_type_ids: [1, 3] });

        const flag = input('filters.deputies_only', '1', { type: 'checkbox', checked: true });
        applyBlockEdit(field, flag, catalogue, document.createElement('div'));
        expect(field.filters).toEqual({ gathering_type_ids: [1, 3], deputies_only: true });

        const cleared = boxes('filters.gathering_type_ids', [1, 2, 3], [], true);
        applyBlockEdit(field, cleared.firstChild, catalogue, cleared);
        flag.checked = false;
        applyBlockEdit(field, flag, catalogue, document.createElement('div'));
        expect(field).not.toHaveProperty('filters');

        const columns = boxes('display.columns', ['name', 'start'], ['start']);
        applyBlockEdit(field, columns.firstChild, catalogue, columns);
        expect(field.display).toEqual({ columns: ['start'] });
        const noColumns = boxes('display.columns', ['name', 'start'], []);
        applyBlockEdit(field, noColumns.firstChild, catalogue, noColumns);
        expect(field).not.toHaveProperty('display');
    });

    test('the previous-report block offers the form\'s own questions and keeps their keys as text', () => {
        const schema = { sections: [{ key: 'health', fields: [
            { key: 'intro', type: 'heading', text: 'Intro' },
            { key: 'newcomers', type: 'number', label: 'Newcomers' },
            { key: 'concerns', type: 'textarea', label: 'Concerns', sensitive: true },
            { key: 'filer', type: 'data_block', source: 'core.submitter' },
            { key: 'summary', type: 'textarea' },
        ] }] };
        expect(questionChoices(schema)).toEqual([['newcomers', 'Newcomers'], ['summary', 'summary']]);

        const field = { key: 'last', type: 'data_block', source: 'reports.previous_submission' };
        const questions = boxes('filters.question_keys', ['newcomers', 'summary'], ['summary']);
        applyBlockEdit(field, questions.firstChild, catalogue, questions);
        expect(field.filters).toEqual({ question_keys: ['summary'] });
    });
});
