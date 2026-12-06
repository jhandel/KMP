// Controller registers on window.Controllers; markup mirrors plugins/Reports/templates/element/filing_body.php.
import '../../../plugins/Reports/assets/js/controllers/reports-recipients-controller.js';

const Recipients = window.Controllers['reports-recipients'];

function markup() {
    return `
<form data-controller="reports-recipients">
    <input type="hidden" name="_csrfToken" value="t">
    <input type="text" name="answers[kind]" value="Practice">
    <div aria-live="polite" data-reports-recipients-target="list"><ul><li id="first">Kingdom Earl Marshal</li></ul></div>
    <button type="submit" name="intent" value="submit">Submit</button>
</form>`;
}

describe('ReportsRecipientsController', () => {
    let controller;
    const list = () => document.querySelector('[data-reports-recipients-target="list"]');

    beforeEach(() => {
        jest.useFakeTimers();
        document.body.innerHTML = markup();
        controller = new Recipients();
        controller.element = document.querySelector('form');
        controller.listTarget = list();
        controller.hasListTarget = true;
        controller.urlValue = '/reports/submissions/recipients/5';
    });

    afterEach(() => {
        controller.disconnect();
        jest.useRealTimers();
        delete global.fetch;
    });

    test('sends the answers once the filer pauses, without the submit intent', async () => {
        global.fetch = jest.fn().mockResolvedValue({ ok: true, text: () => Promise.resolve('<ul><li>Local Rapier Marshal</li></ul>') });
        controller.connect();
        controller.refresh();
        controller.refresh();
        expect(global.fetch).not.toHaveBeenCalled();

        await jest.advanceTimersByTimeAsync(400);

        expect(global.fetch).toHaveBeenCalledTimes(1);
        const [url, options] = global.fetch.mock.calls[0];
        expect(url).toBe('/reports/submissions/recipients/5');
        expect(options.body.get('answers[kind]')).toBe('Practice');
        expect(options.body.has('intent')).toBe(false);
        expect(list().textContent).toContain('Local Rapier Marshal');
        expect(list().getAttribute('aria-busy')).toBe('false');
    });

    test('leaves the list alone when nothing changed, so it is not announced again', async () => {
        const same = list().innerHTML;
        global.fetch = jest.fn().mockResolvedValue({ ok: true, text: () => Promise.resolve(`  ${same}  `) });
        const before = document.getElementById('first');
        controller.connect();

        await jest.advanceTimersByTimeAsync(400);

        expect(document.getElementById('first')).toBe(before);
    });

    test('says when the list cannot be worked out', async () => {
        global.fetch = jest.fn().mockResolvedValue({ ok: false, status: 500, text: () => Promise.resolve('') });
        controller.connect();

        await jest.advanceTimersByTimeAsync(400);

        expect(list().textContent).toContain("can't be shown right now");
        expect(list().getAttribute('aria-busy')).toBe('false');
    });
});
