// Controller registers on window.Controllers; markup mirrors plugins/Reports/templates/element/form_catalog.php.
import '../../../plugins/Reports/assets/js/controllers/reports-catalog-settings-controller.js';

const CatalogSettings = window.Controllers['reports-catalog-settings'];

const choices = {
    offices: [[1, 'Crown'], [3, 'Kingdom Rapier Marshal'], [4, 'Regional Rapier Marshal'], [5, 'Local Rapier Marshal']],
    departments: [[7, 'Marshallate']],
    activities: [[4, 'Rapier']],
    gathering_activities: [[3, 'Armored Combat'], [4, 'Steel Combat']],
    activity_groups: [[2, 'Rapier'], [1, 'Armored Combat']],
    branches: [[2, 'Ansteorra'], [29, 'Barony of Elfsea']],
    branch_types: ['Kingdom', 'Region', 'Local Group'],
    rules: [
        ['holds_office', 'Holds one of these offices'],
        ['responsible_staff', "Is responsible on a gathering's staff for one of these activities"],
        ['any_member', 'Any signed-in member'],
    ],
    anchors: [['office', 'An office the filer holds'], ['gathering', 'A gathering'], ['branch', 'A branch']],
    routes: [['office', 'Always the same office'], ['answer', 'Chosen by an answer'], ['picked_office', 'The office the filer picks']],
    branch_resolutions: [['same_branch', "At the report's branch"], ['kingdom', 'At the kingdom']],
    questions: [
        { key: 'activity', label: 'Martial activity', type: 'activity', options: [] },
        { key: 'event', label: 'Event', type: 'gathering', options: [] },
        { key: 'kind', label: 'Kind', type: 'radio', options: [['Practice', 'Practice'], ['Tournament', 'Tournament']] },
        { key: 'office', label: 'Office applied for', type: 'office', options: [] },
        { key: 'branch', label: 'Branch of the office', type: 'branch', options: [] },
    ],
};

function markup() {
    return `
<meta name="csrf-token" content="token-123">
<div data-controller="reports-catalog-settings">
    <div role="alert" tabindex="-1" hidden data-reports-catalog-settings-target="errors"></div>
    <div data-reports-catalog-settings-target="editor"></div>
    <span role="status" data-reports-catalog-settings-target="status"></span>
    <div data-reports-catalog-settings-target="tester"></div>
    <div aria-live="polite" data-reports-catalog-settings-target="testResult"></div>
</div>`;
}

describe('ReportsCatalogSettingsController', () => {
    let controller;
    const root = () => document.querySelector('[data-controller="reports-catalog-settings"]');
    const status = () => document.querySelector('[data-reports-catalog-settings-target="status"]').textContent;
    const button = (text) => [...root().querySelectorAll('button')].find((b) => (b.getAttribute('aria-label') || b.textContent) === text);
    const labelled = (text) => {
        const label = [...root().querySelectorAll('label')].find((l) => l.textContent === text);
        return label ? document.getElementById(label.htmlFor) : null;
    };
    const choose = (select, value) => {
        select.value = String(value);
        select.dispatchEvent(new Event('change'));
    };

    function start(settings, editable = true) {
        document.body.innerHTML = markup();
        controller = new CatalogSettings();
        controller.element = root();
        const target = (name) => root().querySelector(`[data-reports-catalog-settings-target="${name}"]`);
        controller.editorTarget = target('editor');
        controller.errorsTarget = target('errors');
        controller.statusTarget = target('status');
        controller.hasStatusTarget = true;
        controller.testerTarget = target('tester');
        controller.hasTesterTarget = true;
        controller.testResultTarget = target('testResult');
        controller.settingsValue = settings;
        controller.choicesValue = choices;
        controller.editableValue = editable;
        controller.saveUrlValue = '/reports/forms/catalog-settings/9';
        controller.testUrlValue = '/reports/forms/routing-test/9';
        controller.connect();
    }

    beforeAll(() => {
        if (!global.CSS) global.CSS = {};
        if (!global.CSS.escape) global.CSS.escape = (value) => String(value).replace(/[^a-zA-Z0-9_-]/g, (c) => `\\${c}`);
    });

    afterEach(() => {
        delete global.fetch;
    });

    test('builds labelled sections from the saved settings', () => {
        start({ catalog_enabled: true, filing_rules: [{ type: 'any_member', require_membership: true }], anchor: { type: 'gathering', field: 'event' } });

        const legends = [...root().querySelectorAll('legend')].map((l) => l.textContent);
        expect(legends).toEqual(expect.arrayContaining([
            'Listing', 'Who can file it', 'Rule 1: Any signed-in member', 'What each report is about',
            'Office that owns each report', 'Who else receives it',
        ]));
        expect(labelled('List this form under File a report').checked).toBe(true);
        expect(labelled('Only members with a current membership').checked).toBe(true);
        expect(labelled('Gathering question').value).toBe('event');
        root().querySelectorAll('input, select').forEach((control) => {
            expect(root().querySelector(`label[for="${control.id}"]`)).not.toBeNull();
        });
    });

    test('ids stay unique when questions are keyed like the tester\'s own controls', () => {
        start({
            anchor: { type: 'office' },
            route_to: { by: 'picked_office', field: 'office', target: 'reports_to', branch_field: 'branch' },
        });

        const ids = [...root().querySelectorAll('[id]')].map((el) => el.id);
        expect(ids.length).toBe(new Set(ids).size);
        expect(labelled('Branch the report is about').id).toBe('catalog-test-branch');
        expect(labelled('Branch of the office').id).toBe('catalog-test-answer-branch');
    });

    test('a read-only viewer gets a disabled editor', () => {
        start({}, false);
        expect(root().querySelector('[data-reports-catalog-settings-target="editor"] > fieldset').disabled).toBe(true);
    });

    test('adding and removing filing rules is announced and keeps focus', () => {
        start({});
        button('Add a filing rule').focus();
        button('Add a filing rule').click();

        expect(status()).toBe('Filing rule 1 added.');
        expect(document.activeElement.id).toBe('catalog-add-rule');
        expect(controller.payload().filing_rules).toEqual([{ type: 'any_member' }]);

        button('Remove filing rule 1').click();
        expect(status()).toBe('Filing rule 1 removed.');
        expect(controller.payload().filing_rules).toEqual([]);
    });

    test('a responsible staff rule picks gathering activities and days after the gathering', () => {
        start({ filing_rules: [{ type: 'responsible_staff', gathering_activity_ids: [4], days_after: 30 }] });

        const activities = labelled('Gathering activities (none means any)');
        expect([...activities.selectedOptions].map((o) => o.textContent)).toEqual(['Steel Combat']);
        const days = labelled('Days after the gathering ends');
        expect(days.value).toBe('30');
        expect(document.getElementById(days.getAttribute('aria-describedby')).textContent).toContain('this many days');

        [...activities.options].forEach((option) => { option.selected = true; });
        activities.dispatchEvent(new Event('change'));
        days.value = '14';
        days.dispatchEvent(new Event('change'));

        expect(controller.payload().filing_rules).toEqual([
            { type: 'responsible_staff', gathering_activity_ids: [3, 4], days_after: 14 },
        ]);
    });

    test('routing by an activity lists offices per activity group, in order', () => {
        start({ anchor: { type: 'gathering', field: 'event' }, route_to: { by: 'answer', field: 'activity', group_map: { 2: [5] } } });

        expect(root().textContent).toContain('1. Local Rapier Marshal');
        choose(document.getElementById('catalog-offices-group-2-add'), 3);
        button('Add the chosen office to Activities in Rapier').click();
        expect(status()).toBe('Kingdom Rapier Marshal added.');
        expect(controller.payload().route_to.group_map[2]).toEqual([5, 3]);
        expect(document.activeElement.id).toBe('catalog-offices-group-2-add');

        button('Move Kingdom Rapier Marshal up').click();
        expect(controller.payload().route_to.group_map[2]).toEqual([3, 5]);
        expect(status()).toBe('Kingdom Rapier Marshal moved up.');
        expect(document.activeElement.id).toBe('catalog-offices-group-2-remove-0');

        button('Add the chosen office to Activities in Armored Combat').click();
        expect(status()).toBe('Choose an office to add first.');
    });

    test('routing by a radio answer lists offices per option', () => {
        start({ anchor: { type: 'branch' }, route_to: { by: 'answer', field: 'kind', map: {} } });

        choose(document.getElementById('catalog-offices-answer-1-add'), 1);
        button('Add the chosen office to When the answer is "Tournament"').click();
        expect(controller.payload().route_to.map).toEqual({ Tournament: [1] });
    });

    test('a recipient can be a mailbox with a condition on an answer', () => {
        start({ anchor: { type: 'branch' } });
        button('Add a recipient').click();
        root().querySelector('input[type="radio"][value="address"]').click();
        root().querySelector('input[type="radio"][value="address"]').dispatchEvent(new Event('change'));
        const email = labelled('Email address');
        email.value = ' safety@example.test ';
        email.dispatchEvent(new Event('change'));
        const name = labelled('Name filers see');
        name.value = 'Safety officer';
        name.dispatchEvent(new Event('change'));
        choose(labelled('When'), 'answer');
        choose(labelled('Question'), 'kind');
        choose(labelled('Answer'), 'Tournament');

        expect(controller.payload().extra_recipients).toEqual([
            { address: 'safety@example.test', label: 'Safety officer', when: { field: 'kind', equals: 'Tournament' } },
        ]);
    });

    test('saving sends the settings as JSON and shows the saved state', async () => {
        start({ filing_rules: [{ type: 'any_member' }], anchor: { type: 'office' } });
        global.fetch = jest.fn().mockResolvedValue({
            ok: true,
            json: () => Promise.resolve({ saved: true, message: 'Saved.', settings: { catalog_enabled: true, filing_rules: [{ type: 'any_member' }], anchor: { type: 'office' } } }),
        });

        await controller.save();

        const [url, options] = global.fetch.mock.calls[0];
        expect(url).toBe('/reports/forms/catalog-settings/9');
        expect(options.headers['X-CSRF-Token']).toBe('token-123');
        expect(JSON.parse(options.body).settings).toMatchObject({ filing_rules: [{ type: 'any_member' }], anchor: { type: 'office' } });
        expect(status()).toBe('Saved.');
        expect(labelled('List this form under File a report').checked).toBe(true);
    });

    test('a refused save lists the problems and moves focus to them', async () => {
        start({});
        global.fetch = jest.fn().mockResolvedValue({
            ok: false,
            json: () => Promise.resolve({ errors: [{ message: 'Add at least one filing rule.' }] }),
        });

        await controller.save();

        const errors = root().querySelector('[data-reports-catalog-settings-target="errors"]');
        expect(errors.hidden).toBe(false);
        expect(errors.textContent).toContain('Add at least one filing rule.');
        expect(document.activeElement).toBe(errors);
        expect(status()).toBe('Not saved.');
    });

    test('the tester asks for a branch, then posts the unsaved settings with sample answers', async () => {
        start({ anchor: { type: 'branch' }, route_to: { by: 'answer', field: 'kind', map: { Practice: [5] } } });
        const result = () => root().querySelector('[data-reports-catalog-settings-target="testResult"]');

        await controller.test();
        expect(result().textContent).toBe('Choose a branch first.');

        global.fetch = jest.fn().mockResolvedValue({ ok: true, text: () => Promise.resolve('<p>Local Rapier Marshal, Barony of Elfsea</p>') });
        choose(document.getElementById('catalog-test-branch'), 29);
        choose(document.getElementById('catalog-test-answer-kind'), 'Practice');
        await controller.test();

        const body = JSON.parse(global.fetch.mock.calls[0][1].body);
        expect(body).toMatchObject({ branch_id: '29', answers: { kind: 'Practice' }, settings: { route_to: { by: 'answer' } } });
        expect(result().textContent).toContain('Local Rapier Marshal');
        expect(result().getAttribute('aria-busy')).toBe('false');
    });
});
