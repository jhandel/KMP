// Controller registers on window.Controllers; markup mirrors plugins/Reports/templates/Forms/view.php.
import '../../../plugins/Reports/assets/js/controllers/reports-form-designer-controller.js';

const Designer = window.Controllers['reports-form-designer'];

const TYPE_LABELS = {
    text: 'Short text', number: 'Number', yes_no: 'Yes or no', select: 'Dropdown', checklist: 'Checklist',
    table: 'Table', office: 'Office', heading: 'Heading', display_text: 'Display text', attestation: 'Attestation',
};

function baseSchema() {
    return {
        sections: [
            {
                key: 'health', title: 'Group health', fields: [
                    { key: 'demo_soon', type: 'yes_no', label: 'Demo coming up' },
                    { key: 'ready', type: 'checklist', label: 'Readiness', options: ['Tent', 'Gear'], show_if: { field: 'demo_soon', equals: true } },
                ],
            },
            { key: 'numbers', title: 'Numbers', fields: [{ key: 'newcomers', type: 'number', label: 'Newcomers' }] },
        ],
    };
}

function mount({ schema = baseSchema(), lockedKeys = [], editable = true } = {}) {
    document.head.innerHTML = '<meta name="csrf-token" content="token-123">';
    document.body.innerHTML = `
<div data-controller="reports-form-designer">
    <button data-reports-form-designer-target="saveButton">Save draft</button>
    <span role="status" data-reports-form-designer-target="status"></span>
    <div role="alert" tabindex="-1" hidden data-reports-form-designer-target="errors"></div>
    <button id="nav-fields-tab" data-reports-form-designer-target="fieldsTab">Fields</button>
    <button id="nav-logic-tab" data-reports-form-designer-target="logicTab">Logic</button>
    <button id="nav-preview-tab" data-reports-form-designer-target="previewTab">Preview</button>
    <button id="nav-versions-tab" data-reports-form-designer-target="versionsTab">Versions</button>
    <div data-reports-form-designer-target="outline"></div>
    <div data-reports-form-designer-target="properties"></div>
    <div data-reports-form-designer-target="logic"></div>
    <div data-reports-form-designer-target="preview"></div>
    <textarea data-reports-form-designer-target="publishSummary"></textarea>
</div>`;
    const controller = new Designer();
    controller.element = document.querySelector('[data-controller="reports-form-designer"]');
    Designer.targets.forEach((name) => {
        const node = controller.element.querySelector(`[data-reports-form-designer-target="${name}"]`);
        controller[`${name}Target`] = node;
        controller[`has${name.charAt(0).toUpperCase()}${name.slice(1)}Target`] = Boolean(node);
    });
    Object.assign(controller, {
        schemaValue: schema,
        lockedKeysValue: lockedKeys,
        typeLabelsValue: TYPE_LABELS,
        choicesValue: { departments: [[1, 'Martial'], [2, 'Chatelaine']], branch_types: ['Kingdom', 'Barony'], activity_groups: [] },
        editableValue: editable,
        saveUrlValue: '/reports/forms/save-draft/7',
        publishUrlValue: '/reports/forms/publish/7',
        previewUrlValue: '/reports/forms/preview/7',
    });
    controller.connect();
    return controller;
}

/** Run a controller action as Stimulus would, with currentTarget set to the element. */
function act(controller, method, element) {
    const event = new Event('click', { bubbles: true });
    Object.defineProperty(event, 'currentTarget', { value: element });
    Object.defineProperty(event, 'target', { value: element });
    return controller[method](event);
}

function outlineButton(text) {
    return [...document.querySelectorAll('[data-reports-form-designer-target="outline"] button')]
        .find((button) => button.textContent.replace(/\s+/g, ' ').trim() === text);
}

describe('ReportsFormDesignerController', () => {
    let controller;

    afterEach(() => {
        controller?.disconnect();
        document.body.innerHTML = '';
        jest.restoreAllMocks();
        delete global.fetch;
    });

    test('registers with the targets and values the template uses', () => {
        expect(Designer).toBeDefined();
        expect(Designer.targets).toEqual(expect.arrayContaining(['outline', 'properties', 'logic', 'preview', 'errors', 'status']));
        expect(Object.keys(Designer.values)).toEqual(expect.arrayContaining(['schema', 'lockedKeys', 'editable', 'saveUrl', 'publishUrl', 'previewUrl', 'state']));
    });

    test('renders the outline with labelled Move up, Move down and Remove buttons', () => {
        controller = mount();
        expect(outlineButton('Section: Group health')).toBeDefined();
        const up = outlineButton('Move up Demo coming up');
        expect(up).toBeDefined();
        expect(up.disabled).toBe(true);
        expect(outlineButton('Move down Newcomers').disabled).toBe(true);
        expect(outlineButton('Remove Readiness')).toBeDefined();
        expect(document.querySelector('label[for^="reports-add-type"]').textContent).toBe('Type of question to add to Group health');
    });

    test('moving a question updates the schema, announces the move and keeps focus on the moved item', () => {
        controller = mount();
        act(controller, 'moveField', outlineButton('Move down Readiness'));
        expect(controller.schema.sections[1].fields.map((f) => f.key)).toEqual(['ready', 'newcomers']);
        expect(document.querySelector('[role="status"]').textContent).toBe('Readiness moved down, now question 1 of 2 in Numbers. Unsaved changes.');
        expect(document.activeElement.textContent.replace(/\s+/g, ' ').trim()).toBe('Move down Readiness');
        expect(document.activeElement.dataset.section).toBe('1');
    });

    test('focus falls back to Move up when the moved item reaches the end', () => {
        controller = mount();
        act(controller, 'moveField', outlineButton('Move down Readiness'));
        act(controller, 'moveField', outlineButton('Move down Readiness'));
        expect(controller.schema.sections[1].fields.map((f) => f.key)).toEqual(['newcomers', 'ready']);
        expect(document.activeElement.textContent.replace(/\s+/g, ' ').trim()).toBe('Move up Readiness');
    });

    test('adding a question selects it, generates its key from the label and focuses the label', () => {
        controller = mount();
        const select = document.querySelector('[data-add-type-for="1"]');
        select.value = 'select';
        act(controller, 'addField', outlineButton('Add question to Numbers'));
        const added = controller.schema.sections[1].fields[1];
        expect(added.type).toBe('select');
        expect(added.options).toEqual(['Option 1', 'Option 2']);
        const label = document.activeElement;
        expect(label.dataset.prop).toBe('label');

        label.value = 'Kind of demo';
        act(controller, 'updateText', label);
        expect(added.key).toBe('kind_of_demo');
        expect(document.querySelector('[data-reports-form-designer-target="properties"] [data-prop="key"]').value).toBe('kind_of_demo');
    });

    test('published keys and types are locked', () => {
        controller = mount({ lockedKeys: ['demo_soon'] });
        act(controller, 'select', outlineButton('Demo coming up, Yes or no'));
        const key = document.querySelector('[data-reports-form-designer-target="properties"] [data-prop="key"]');
        expect(key.readOnly).toBe(true);
        expect(document.getElementById(key.getAttribute('aria-describedby')).textContent).toMatch(/Locked/);
        expect(document.querySelector('[data-reports-form-designer-target="properties"] [data-prop="type"]').disabled).toBe(true);
    });

    test('options are edited one per line and the sensitive flag is stored', () => {
        controller = mount();
        act(controller, 'select', outlineButton('Readiness, Checklist, has a show rule'));
        const options = document.querySelector('[data-prop="options"]');
        options.value = 'Tent\n\n Loaner gear \nSignage';
        act(controller, 'updateOptions', options);
        expect(controller.schema.sections[0].fields[1].options).toEqual(['Tent', 'Loaner gear', 'Signage']);

        const sensitive = document.querySelector('[data-prop="sensitive"]');
        sensitive.checked = true;
        act(controller, 'updateCheck', sensitive);
        expect(controller.schema.sections[0].fields[1].sensitive).toBe(true);
    });

    test('office pickers can be limited to departments', () => {
        controller = mount({
            schema: { sections: [{ key: 's', title: 'S', fields: [{ key: 'office', type: 'office', label: 'Office' }] }] },
        });
        act(controller, 'select', outlineButton('Office, Office'));
        const martial = [...document.querySelectorAll('[data-filter-key="department_ids"]')].find((box) => box.value === '1');
        martial.checked = true;
        act(controller, 'updateFilterList', martial);
        expect(controller.schema.sections[0].fields[0].filter).toEqual({ department_ids: [1] });
        martial.checked = false;
        act(controller, 'updateFilterList', martial);
        expect(controller.schema.sections[0].fields[0].filter).toBeUndefined();
    });

    test('the Logic tab lists rules in plain words', () => {
        controller = mount();
        const text = document.querySelector('[data-reports-form-designer-target="logic"]').textContent;
        expect(text).toContain('Show “Readiness” when “Demo coming up” is Yes');
        expect(text).toContain('Always shown.');
    });

    test('building a rule with two conditions makes an "all" group, and switching to "any" changes it', () => {
        controller = mount();
        const editButton = [...document.querySelectorAll('[data-action="reports-form-designer#editRule"]')]
            .find((b) => b.textContent.includes('for Newcomers'));
        act(controller, 'editRule', editButton);
        expect(document.activeElement.matches('[data-rule-mode]')).toBe(true);

        act(controller, 'addCondition', document.querySelector('[data-action="reports-form-designer#addCondition"]'));
        expect(controller.schema.sections[1].fields[0].show_if).toEqual({ field: 'ready', includes: 'Tent' });

        act(controller, 'addCondition', document.querySelector('[data-action="reports-form-designer#addCondition"]'));
        const field = document.querySelector('[data-condition="1"][data-part="field"]');
        field.value = 'demo_soon';
        act(controller, 'updateCondition', field);
        expect(controller.schema.sections[1].fields[0].show_if).toEqual({
            all: [{ field: 'ready', includes: 'Tent' }, { field: 'demo_soon', equals: true }],
        });

        const value = document.querySelector('[data-condition="1"][data-part="value"]');
        value.value = 'false';
        act(controller, 'updateCondition', value);
        const mode = document.querySelector('[data-rule-mode]');
        mode.value = 'any';
        act(controller, 'updateRuleMode', mode);
        expect(controller.schema.sections[1].fields[0].show_if).toEqual({
            any: [{ field: 'ready', includes: 'Tent' }, { field: 'demo_soon', equals: false }],
        });

        act(controller, 'closeRule', document.querySelector('[data-action="reports-form-designer#closeRule"]'));
        expect(document.querySelector('[data-reports-form-designer-target="logic"]').textContent)
            .toContain('Show “Newcomers” when “Readiness” includes “Tent” or “Demo coming up” is No');
        expect(document.activeElement.textContent).toContain('Edit rule');
    });

    test('a rule that refers to a removed question is flagged', async () => {
        controller = mount();
        await act(controller, 'removeField', outlineButton('Remove Demo coming up'));
        expect(window.KMP_accessibility.confirm).toHaveBeenCalledWith(expect.stringContaining('1 rule uses it'));
        expect(document.querySelector('[data-reports-form-designer-target="logic"]').textContent)
            .toMatch(/Problem: The rule uses a question that no longer exists/);
    });

    test('saving posts the schema with the CSRF token and clears the unsaved state', async () => {
        controller = mount();
        global.fetch = jest.fn().mockResolvedValue({ ok: true, status: 200, json: () => Promise.resolve({ saved: true, message: 'Draft saved.' }) });
        act(controller, 'moveSection', outlineButton('Move down Group health'));
        expect(controller.dirty).toBe(true);
        await controller.save();
        const [url, options] = global.fetch.mock.calls[0];
        expect(url).toBe('/reports/forms/save-draft/7');
        expect(options.headers['X-CSRF-Token']).toBe('token-123');
        expect(JSON.parse(options.body).schema.sections[0].key).toBe('numbers');
        expect(controller.dirty).toBe(false);
        expect(document.querySelector('[role="status"]').textContent).toBe('Draft saved.');
    });

    test('saves and publishes carry the state the page was opened with, and keep the one the server sends back', async () => {
        controller = mount();
        controller.stateValue = 'state-1';
        controller.element.insertAdjacentHTML('beforeend',
            '<div id="nav-versions"><input type="hidden" name="state" value="state-1"></div>');
        const discard = controller.element.querySelector('#nav-versions input[name="state"]');
        global.fetch = jest.fn().mockResolvedValue({
            ok: true, status: 200, json: () => Promise.resolve({ saved: true, message: 'Draft saved.', state: 'state-2' }),
        });
        await controller.save();
        expect(JSON.parse(global.fetch.mock.calls[0][1].body).state).toBe('state-1');
        expect(controller.stateValue).toBe('state-2');

        // A publish that saved the draft and then failed its checks still moves the state on.
        global.fetch.mockResolvedValue({
            ok: false, status: 422,
            json: () => Promise.resolve({ state: 'state-3', errors: [{ path: 'sections', key: null, message: 'Add a question.' }] }),
        });
        await controller.publish();
        expect(JSON.parse(global.fetch.mock.calls[1][1].body).state).toBe('state-2');
        expect(controller.stateValue).toBe('state-3');
        expect(discard.value).toBe('state-3');
    });

    test('a page opened without a state sends none', async () => {
        controller = mount();
        global.fetch = jest.fn().mockResolvedValue({ ok: true, status: 200, json: () => Promise.resolve({ saved: true }) });
        await controller.save();
        expect(JSON.parse(global.fetch.mock.calls[0][1].body)).not.toHaveProperty('state');
    });

    test('a save refused because the form changed asks before saving over it, and keeps the work on the page', async () => {
        controller = mount();
        controller.stateValue = 'opened';
        const conflict = {
            ok: false, status: 409,
            json: () => Promise.resolve({ conflict: true, message: 'Someone else saved or published this form after you opened it. Nothing of yours was saved.', published: 4, state: 'current' }),
        };
        const saved = { ok: true, status: 200, json: () => Promise.resolve({ saved: true, message: 'Draft saved.', state: 'after' }) };
        act(controller, 'moveSection', outlineButton('Move down Group health'));

        // Declined: nothing more is sent, the work stays unsaved on the page and the old state is kept.
        global.fetch = jest.fn().mockResolvedValue(conflict);
        const confirm = window.KMP_accessibility.confirm;
        confirm.mockClear();
        confirm.mockResolvedValue(false);
        await controller.save();
        expect(global.fetch).toHaveBeenCalledTimes(1);
        expect(confirm.mock.calls[0][0]).toMatch(/^Someone else saved or published this form after you opened it\. Nothing of yours was saved\. Your work is still on this page\./);
        expect(controller.dirty).toBe(true);
        expect(controller.stateValue).toBe('opened');
        expect(controller.schema.sections[0].key).toBe('numbers');
        expect(document.querySelector('[role="status"]').textContent).toBe('Not saved: someone else changed this form after you opened it.');
        expect(controller.saveButtonTarget.disabled).toBe(false);

        // Accepted: the same work is sent once more against the form as it is now.
        global.fetch = jest.fn().mockResolvedValueOnce(conflict).mockResolvedValueOnce(saved);
        confirm.mockResolvedValue(true);
        await controller.save();
        expect(global.fetch).toHaveBeenCalledTimes(2);
        const retry = JSON.parse(global.fetch.mock.calls[1][1].body);
        expect(retry.state).toBe('current');
        expect(retry.schema.sections[0].key).toBe('numbers');
        expect(controller.dirty).toBe(false);
        expect(controller.stateValue).toBe('after');
        expect(document.querySelector('[role="status"]').textContent).toBe('Draft saved.');
    });

    test('a conflict with no state to save against tells the designer to reload and sends nothing more', async () => {
        controller = mount();
        controller.stateValue = 'opened';
        global.fetch = jest.fn().mockResolvedValue({ ok: false, status: 409, json: () => Promise.resolve({ conflict: true }) });
        const { alert, confirm } = window.KMP_accessibility;
        alert.mockClear();
        confirm.mockClear();
        await controller.save();
        expect(global.fetch).toHaveBeenCalledTimes(1);
        expect(confirm).not.toHaveBeenCalled();
        expect(alert.mock.calls[0][0]).toMatch(/Reload the page/);
    });

    test('a publish refused because the form changed publishes nothing and never retries by itself', async () => {
        controller = mount();
        controller.stateValue = 'opened';
        global.fetch = jest.fn().mockResolvedValue({
            ok: false, status: 409,
            json: () => Promise.resolve({ conflict: true, message: 'Someone else saved or published this form after you opened it. Nothing of yours was saved.', state: 'current' }),
        });
        const { alert, confirm } = window.KMP_accessibility;
        alert.mockClear();
        confirm.mockClear();
        act(controller, 'moveSection', outlineButton('Move down Group health'));
        await controller.publish();
        expect(global.fetch).toHaveBeenCalledTimes(1);
        expect(confirm).not.toHaveBeenCalled();
        expect(controller.dirty).toBe(true);
        expect(alert.mock.calls[0][0]).toMatch(/Nothing was published and your work is still on this page\. Use Save draft/);
        expect(controller.stateValue).toBe('opened');
        expect(document.querySelector('[role="status"]').textContent).toBe('Not published: someone else changed this form after you opened it.');
    });

    test('server problems appear in a focused summary whose links open the property concerned', async () => {
        controller = mount();
        global.fetch = jest.fn().mockResolvedValue({
            ok: false, status: 422,
            json: () => Promise.resolve({ errors: [{ path: 'sections.0.fields.1.options', key: 'ready', message: 'Add at least one option.' }] }),
        });
        await controller.publish();
        const summary = document.querySelector('[data-reports-form-designer-target="errors"]');
        expect(summary.hidden).toBe(false);
        expect(document.activeElement).toBe(summary);
        const link = summary.querySelector('a');
        expect(link.textContent).toBe('Readiness: Add at least one option.');
        expect(JSON.parse(global.fetch.mock.calls[0][1].body).change_summary).toBe('');

        const event = new Event('click', { cancelable: true });
        Object.defineProperty(event, 'currentTarget', { value: link });
        controller.goToError(event);
        expect(event.defaultPrevented).toBe(true);
        expect(document.activeElement.dataset.prop).toBe('options');
    });

    test('a show-rule problem link opens the rule editor on the Logic tab', async () => {
        controller = mount();
        const link = document.createElement('a');
        link.dataset.path = 'sections.0.fields.1.show_if.field';
        const event = new Event('click', { cancelable: true });
        Object.defineProperty(event, 'currentTarget', { value: link });
        controller.goToError(event);
        expect(document.querySelector('[data-rule-editor]')).not.toBeNull();
        expect(document.activeElement.matches('[data-rule-mode]')).toBe(true);
    });

    test('read-only viewers get no editing controls', () => {
        controller = mount({ editable: false });
        expect(outlineButton('Move up Readiness')).toBeUndefined();
        expect(document.querySelector('[data-action="reports-form-designer#editRule"]')).toBeNull();
        expect(document.querySelector('.reports-properties').disabled).toBe(true);
    });

    test('the preview posts the unsaved schema and shows the returned form', async () => {
        controller = mount();
        global.fetch = jest.fn().mockResolvedValue({ ok: true, status: 200, text: () => Promise.resolve('<form data-reports-preview-form><p>Preview body</p></form>') });
        await controller.loadPreview();
        expect(JSON.parse(global.fetch.mock.calls[0][1].body).schema.sections).toHaveLength(2);
        const preview = document.querySelector('[data-reports-form-designer-target="preview"]');
        expect(preview.textContent).toContain('Preview body');
        expect(preview.getAttribute('aria-busy')).toBe('false');

        const submit = new Event('submit', { bubbles: true, cancelable: true });
        preview.querySelector('form').dispatchEvent(submit);
        expect(submit.defaultPrevented).toBe(true);
        expect(document.querySelector('[role="status"]').textContent).toMatch(/nothing was submitted/);
    });

    test('warns before leaving with unsaved changes and removes the listener on disconnect', () => {
        const add = jest.spyOn(window, 'addEventListener');
        const remove = jest.spyOn(window, 'removeEventListener');
        controller = mount();
        expect(add).toHaveBeenCalledWith('beforeunload', expect.any(Function));
        controller.disconnect();
        expect(remove).toHaveBeenCalledWith('beforeunload', expect.any(Function));
        controller = null;
    });
});
