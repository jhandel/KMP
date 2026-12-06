// Controller registers on window.Controllers (no default export)
import '../../../plugins/Officers/assets/js/controllers/emergency-replacement-controller.js';
const EmergencyReplacement = window.Controllers['officers-emergency-replacement'];

/** Build a controller over the given markup, wiring the targets it finds. */
function build(html) {
    document.body.innerHTML = html;
    const controller = new EmergencyReplacement();
    controller.element = document.querySelector('[data-controller="officers-emergency-replacement"]');
    const names = ['id', 'officeId', 'branchId', 'officeName', 'branchName', 'memberName', 'assignee', 'submitBtn'];
    for (const name of names) {
        const el = document.querySelector(`[data-officers-emergency-replacement-target="${name}"]`);
        const cap = name.charAt(0).toUpperCase() + name.slice(1);
        Object.defineProperty(controller, `has${cap}Target`, { value: el !== null });
        if (el) Object.defineProperty(controller, `${name}Target`, { value: el });
    }
    return controller;
}

describe('OfficersEmergencyReplacement', () => {
    test('registers on window.Controllers', () => {
        expect(EmergencyReplacement).toBeDefined();
    });

    describe('appoint form', () => {
        let controller;

        beforeEach(() => {
            controller = build(`
                <form data-controller="officers-emergency-replacement">
                    <input type="hidden" data-officers-emergency-replacement-target="officeId">
                    <input type="hidden" data-officers-emergency-replacement-target="branchId">
                    <span data-officers-emergency-replacement-target="officeName"></span>
                    <span data-officers-emergency-replacement-target="branchName"></span>
                    <div data-officers-emergency-replacement-target="assignee"
                        data-ac-url-value="/officers/officers/auto-complete/3"></div>
                    <button data-officers-emergency-replacement-target="submitBtn">Appoint</button>
                </form>
            `);
            controller.submitBtnTargetConnected();
        });

        test('starts with submit disabled', () => {
            expect(controller.submitBtnTarget.disabled).toBe(true);
        });

        test('fills the office, branch and names from the row, as text', () => {
            controller.fill({ detail: {
                office_id: 6, branch_id: 2, office_name: '<b>Chronicler</b>', branch_name: 'Ansteorra',
            } });

            expect(controller.officeIdTarget.value).toBe('6');
            expect(controller.branchIdTarget.value).toBe('2');
            expect(controller.officeNameTarget.textContent).toBe('<b>Chronicler</b>');
            expect(controller.officeNameTarget.querySelector('b')).toBeNull();
            expect(controller.branchNameTarget.textContent).toBe('Ansteorra');
        });

        test('points the member search at the clicked office', () => {
            controller.fill({ detail: { office_id: 6, branch_id: 2 } });

            expect(controller.assigneeTarget.getAttribute('data-ac-url-value'))
                .toBe('/officers/officers/auto-complete/6');
        });

        test('enables submit once a member is chosen', () => {
            controller.fill({ detail: { office_id: 6, branch_id: 2 } });
            expect(controller.submitBtnTarget.disabled).toBe(true);

            controller.assigneeTarget.value = '2872';
            controller.checkReadyToSubmit();
            expect(controller.submitBtnTarget.disabled).toBe(false);
        });
    });

    describe('promote form', () => {
        let controller;

        beforeEach(() => {
            controller = build(`
                <form data-controller="officers-emergency-replacement">
                    <input type="hidden" data-officers-emergency-replacement-target="id">
                    <span data-officers-emergency-replacement-target="memberName"></span>
                    <span data-officers-emergency-replacement-target="officeName"></span>
                    <button data-officers-emergency-replacement-target="submitBtn">Promote</button>
                </form>
            `);
            controller.submitBtnTargetConnected();
        });

        test('fills the ER row and enables submit', () => {
            controller.fill({ detail: { id: 42, member_name: 'Bryce', office_name: 'Chronicler' } });

            expect(controller.idTarget.value).toBe('42');
            expect(controller.memberNameTarget.textContent).toBe('Bryce');
            expect(controller.submitBtnTarget.disabled).toBe(false);
        });
    });

    test('listens to row buttons and stops when they leave', () => {
        const controller = build('<form data-controller="officers-emergency-replacement"></form>');
        const outlet = { addListener: jest.fn(), removeListener: jest.fn() };

        controller.outletBtnOutletConnected(outlet);
        controller.outletBtnOutletDisconnected(outlet);

        expect(outlet.addListener).toHaveBeenCalledWith(controller.fillListener);
        expect(outlet.removeListener).toHaveBeenCalledWith(controller.fillListener);
    });
});
