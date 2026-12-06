// Controller registers on window.Controllers; markup mirrors plugins/Reports/templates/element/form_renderer.php.
import '../../../plugins/Reports/assets/js/controllers/reports-form-controller.js';

const ReportForm = window.Controllers['reports-form'];

const rowTemplate = `
<tr data-reports-form-row>
    <th scope="row" data-reports-form-row-number>Row __NUMBER__</th>
    <td data-column-label="Date">
        <label class="visually-hidden" for="r-practices-__ROW__-date">Date, row __NUMBER__</label>
        <input type="date" id="r-practices-__ROW__-date" name="answers[practices][__ROW__][date]">
    </td>
    <td><button type="button" data-action="reports-form#removeRow" data-reports-form-remove-row>Remove row __NUMBER__</button></td>
</tr>`;

function markup() {
    return `
<div data-controller="reports-form">
    <section>
        <div data-reports-form-target="field" data-field-key="demo_soon" data-field-type="yes_no">
            <fieldset><legend>Demo coming up</legend>
                <input type="radio" id="r-demo-0" name="answers[demo_soon]" value="1" data-answer-for="demo_soon">
                <input type="radio" id="r-demo-1" name="answers[demo_soon]" value="0" data-answer-for="demo_soon">
            </fieldset>
        </div>
        <fieldset role="none" data-reports-form-target="conditional" data-show-if='{"field":"demo_soon","equals":true}'>
            <div data-reports-form-target="field" data-field-key="ready" data-field-type="checklist">
                <fieldset><legend>Readiness <span>(required)</span></legend>
                    <input type="checkbox" id="r-ready-0" name="answers[ready][]" value="Tent" data-answer-for="ready">
                    <input type="checkbox" id="r-ready-1" name="answers[ready][]" value="Gear" data-answer-for="ready">
                </fieldset>
            </div>
        </fieldset>
        <fieldset role="none" data-reports-form-target="conditional" data-show-if='{"all":[{"field":"demo_soon","equals":true},{"field":"ready","includes":"Tent"}]}'>
            <div data-reports-form-target="field" data-field-key="tent_size" data-field-type="text">
                <label for="r-tent">Tent size</label>
                <input type="text" id="r-tent" name="answers[tent_size]" data-answer-for="tent_size" required>
            </div>
        </fieldset>
    </section>
    <section>
        <div data-reports-form-target="field" data-field-key="practices" data-field-type="table"
            data-min-rows="1" data-max-rows="2" data-next-row="1"
            data-text-row="Row {n}" data-text-cell="{label}, row {n}" data-text-remove="Remove row {n}"
            data-text-added="Row {n} added to Practices." data-text-removed="Row {n} removed from Practices.">
            <fieldset><legend>Practices</legend>
                <table><tbody data-reports-form-rows>${rowTemplate.replaceAll('__ROW__', '0').replaceAll('__NUMBER__', '1')}</tbody></table>
                <template data-reports-form-row-template>${rowTemplate}</template>
                <p data-reports-form-empty hidden>No rows yet.</p>
                <button type="button" data-action="reports-form#addRow" data-reports-form-add-row>Add row to Practices</button>
            </fieldset>
        </div>
        <fieldset role="none" data-reports-form-target="conditional" data-show-if='{"field":"practices","not_empty":true}'>
            <div data-reports-form-target="field" data-field-key="practice_notes" data-field-type="textarea">
                <label for="r-notes">Practice notes</label>
                <textarea id="r-notes" name="answers[practice_notes]" data-answer-for="practice_notes"></textarea>
            </div>
        </fieldset>
    </section>
    <div role="status" data-reports-form-target="status"></div>
</div>`;
}

describe('ReportFormController', () => {
    let controller;
    const status = () => document.querySelector('[data-reports-form-target="status"]').textContent;
    const conditional = (key) => document.querySelector(`[data-field-key="${key}"]`).closest('[data-reports-form-target="conditional"]');
    const click = (element) => {
        const event = new MouseEvent('click', { bubbles: true });
        Object.defineProperty(event, 'currentTarget', { value: element });
        return event;
    };

    beforeEach(() => {
        document.body.innerHTML = markup();
        controller = new ReportForm();
        controller.element = document.querySelector('[data-controller="reports-form"]');
        controller.statusTarget = document.querySelector('[data-reports-form-target="status"]');
        controller.hasStatusTarget = true;
        controller.connect();
    });

    afterEach(() => {
        document.body.innerHTML = '';
    });

    test('registers on window.Controllers with a status target', () => {
        expect(ReportForm).toBeDefined();
        expect(ReportForm.targets).toEqual(['status']);
    });

    test('hides and disables questions whose rule is not met when it connects, without announcing', () => {
        expect(conditional('ready').hidden).toBe(true);
        expect(conditional('ready').disabled).toBe(true);
        expect(conditional('tent_size').hidden).toBe(true);
        expect(conditional('practice_notes').hidden).toBe(false);
        expect(status()).toBe('');
    });

    test('shows a question when its condition is met and announces it', () => {
        document.getElementById('r-demo-0').checked = true;
        controller.refresh();
        expect(conditional('ready').hidden).toBe(false);
        expect(conditional('ready').disabled).toBe(false);
        expect(status()).toBe('Now showing: Readiness.');
    });

    test('an all-group needs every condition; hiding a question empties it for later rules', () => {
        document.getElementById('r-demo-0').checked = true;
        document.getElementById('r-ready-0').checked = true;
        controller.refresh();
        expect(conditional('tent_size').hidden).toBe(false);

        document.getElementById('r-demo-1').checked = true;
        controller.refresh();
        expect(conditional('ready').hidden).toBe(true);
        expect(conditional('tent_size').hidden).toBe(true);
        expect(status()).toBe('Now hidden: Readiness, Tent size.');
    });

    test('a hidden required question no longer blocks submitting', () => {
        const input = document.getElementById('r-tent');
        expect(input.closest('fieldset[disabled]')).not.toBeNull();
        expect(input.matches(':disabled')).toBe(true);
    });

    test('adds a row from the template, renumbers labels, focuses it and respects the maximum', () => {
        const add = document.querySelector('[data-reports-form-add-row]');
        controller.addRow(click(add));
        const rows = document.querySelectorAll('[data-reports-form-rows] > tr');
        expect(rows).toHaveLength(2);
        expect(rows[1].querySelector('input').name).toBe('answers[practices][1][date]');
        expect(rows[1].querySelector('label').textContent).toBe('Date, row 2');
        expect(document.activeElement).toBe(rows[1].querySelector('input'));
        expect(status()).toBe('Row 2 added to Practices.');
        expect(add.disabled).toBe(true);

        controller.addRow(click(add));
        expect(document.querySelectorAll('[data-reports-form-rows] > tr')).toHaveLength(2);
    });

    test('removing a row renumbers the rest, moves focus and keeps the minimum', () => {
        const add = document.querySelector('[data-reports-form-add-row]');
        const firstRemove = document.querySelector('[data-reports-form-remove-row]');
        expect(firstRemove.disabled).toBe(true);

        controller.addRow(click(add));
        let rows = document.querySelectorAll('[data-reports-form-rows] > tr');
        controller.removeRow(click(rows[0].querySelector('[data-reports-form-remove-row]')));
        rows = document.querySelectorAll('[data-reports-form-rows] > tr');
        expect(rows).toHaveLength(1);
        expect(rows[0].querySelector('[data-reports-form-row-number]').textContent).toBe('Row 1');
        expect(rows[0].querySelector('label').textContent).toBe('Date, row 1');
        expect(rows[0].querySelector('input').name).toBe('answers[practices][1][date]');
        expect(rows[0].querySelector('[data-reports-form-remove-row]').textContent).toBe('Remove row 1');
        expect(document.activeElement).toBe(rows[0].querySelector('input'));
        expect(status()).toBe('Row 1 removed from Practices.');
        expect(add.disabled).toBe(false);

        controller.removeRow(click(rows[0].querySelector('[data-reports-form-remove-row]')));
        expect(document.querySelectorAll('[data-reports-form-rows] > tr')).toHaveLength(1);
    });

    test('table rows feed "is answered" rules', () => {
        const table = document.querySelector('[data-field-type="table"]');
        table.dataset.minRows = '0';
        controller.updateTable(table);
        controller.removeRow(click(document.querySelector('[data-reports-form-remove-row]')));
        expect(conditional('practice_notes').hidden).toBe(true);
        expect(document.querySelector('[data-reports-form-empty]').hidden).toBe(false);
        expect(document.activeElement).toBe(document.querySelector('[data-reports-form-add-row]'));
    });
});
