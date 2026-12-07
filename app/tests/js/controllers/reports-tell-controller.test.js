// Controller registers on window.Controllers; markup mirrors plugins/Reports/templates/element/filing_body.php.
import '../../../plugins/Reports/assets/js/controllers/reports-tell-controller.js';

const Tell = window.Controllers['reports-tell'];

function markup() {
    return `
<div data-controller="reports-tell">
    <ul data-reports-tell-target="list">
        <li data-reports-tell-target="item" data-member="aaa111">
            <span>Bryce of Stargate</span>
            <input type="hidden" name="tell[]" value="aaa111">
            <button type="button" data-action="reports-tell#remove" aria-label="Remove Bryce of Stargate">Remove</button>
        </li>
    </ul>
    <p data-reports-tell-target="empty" hidden>Nobody else yet.</p>
    <div data-controller="ac" id="search"><input type="text" data-ac-target="input"></div>
    <p role="status" data-reports-tell-target="status"></p>
</div>`;
}

describe('ReportsTellController', () => {
    let controller;
    let picker;
    const root = () => document.querySelector('[data-controller="reports-tell"]');
    const values = () => [...root().querySelectorAll('input[name="tell[]"]')].map((input) => input.value);
    const pick = (value, textValue) => controller.picked({
        detail: { value, textValue },
        target: document.getElementById('search'),
    });

    beforeEach(() => {
        jest.useFakeTimers();
        document.body.innerHTML = markup();
        controller = new Tell();
        Object.defineProperties(controller, {
            element: { get: root },
            listTarget: { get: () => root().querySelector('[data-reports-tell-target="list"]') },
            itemTargets: { get: () => [...root().querySelectorAll('[data-reports-tell-target="item"]')] },
            emptyTarget: { get: () => root().querySelector('[data-reports-tell-target="empty"]') },
            hasEmptyTarget: { value: true },
            statusTarget: { get: () => root().querySelector('[data-reports-tell-target="status"]') },
            hasStatusTarget: { value: true },
            maxValue: { value: 3, writable: true },
        });
        picker = { clear: jest.fn(), inputTarget: root().querySelector('[data-ac-target="input"]') };
        Object.defineProperty(controller, 'application', {
            value: { getControllerForElementAndIdentifier: jest.fn(() => picker) },
        });
    });

    afterEach(() => {
        jest.useRealTimers();
    });

    test('picking a member adds them with a labelled Remove button and empties the search', () => {
        pick('bbb222', 'Kal <b>of</b> Stargate');
        jest.runAllTimers();

        expect(values()).toEqual(['aaa111', 'bbb222']);
        const added = root().querySelector('[data-member="bbb222"]');
        // The name is text, never markup.
        expect(added.querySelector('span').textContent).toBe('Kal <b>of</b> Stargate');
        expect(added.querySelector('b')).toBeNull();
        expect(added.querySelector('button')).toHaveAccessibleName('Remove Kal <b>of</b> Stargate');
        expect(added.querySelector('button')).toHaveAttribute('type', 'button');
        expect(controller.statusTarget.textContent).toBe('Kal <b>of</b> Stargate added. 2 members will be told.');
        expect(controller.application.getControllerForElementAndIdentifier)
            .toHaveBeenCalledWith(document.getElementById('search'), 'ac');
        expect(picker.clear).toHaveBeenCalled();
        expect(document.activeElement).toBe(picker.inputTarget);
    });

    test('the same member is not added twice, and clearing the search adds nobody', () => {
        pick('aaa111', 'Bryce of Stargate');
        pick('', '');

        expect(values()).toEqual(['aaa111']);
        expect(controller.statusTarget.textContent).toBe('Bryce of Stargate is already on the list.');
    });

    test('the list stops at its limit and says why', () => {
        pick('bbb222', 'Kal');
        pick('ccc333', 'Eirik');
        pick('ddd444', 'Caroline');

        expect(values()).toEqual(['aaa111', 'bbb222', 'ccc333']);
        expect(controller.statusTarget.textContent)
            .toBe('You can tell at most 3 members. Remove one to add Caroline.');
    });

    test('Remove takes the member off the list, says so and moves focus to the search', () => {
        const button = root().querySelector('button[data-action="reports-tell#remove"]');
        controller.remove({ currentTarget: button });

        expect(values()).toEqual([]);
        expect(controller.emptyTarget.hidden).toBe(false);
        expect(controller.statusTarget.textContent).toBe('Bryce of Stargate removed. Nobody else will be told.');
        expect(document.activeElement).toBe(picker.inputTarget);
    });
});
