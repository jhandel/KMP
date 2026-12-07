require('../../../assets/js/controllers/global-search-controller.js');
const GlobalSearchController = window.Controllers['global-search'];

const RESULTS = `
    <div data-global-search-results data-message="3 results. Use the up and down arrow keys to review.">
        <div role="group" aria-labelledby="global-search-group-members">
            <div id="global-search-group-members" role="presentation">Members</div>
            <a role="option" aria-selected="false" id="global-search-option-members-0" href="/members/view/1">Ada</a>
            <div role="option" aria-disabled="true" aria-selected="false" id="global-search-option-members-1">Hidden</div>
            <a role="option" aria-selected="false" id="global-search-option-members-2" href="/members/view/3">Adam</a>
        </div>
        <a role="option" aria-selected="false" id="global-search-option-all" href="/search?q=ad">See all</a>
    </div>`;
const NO_RESULTS = '<div data-global-search-results data-message="No results for &quot;zz&quot;."></div>';

describe('GlobalSearchController', () => {
    let controller;

    const respond = (html, status = 200) => Promise.resolve({
        ok: status >= 200 && status < 300, status, text: () => Promise.resolve(html),
    });
    const type = value => {
        controller.inputTarget.value = value;
        controller.queue();
    };
    const settle = async () => {
        jest.runOnlyPendingTimers();
        for (let i = 0; i < 6; i++) await Promise.resolve();
    };
    const press = (key, extra = {}) => {
        const event = { key, preventDefault: jest.fn(), ...extra };
        controller.navigate(event);
        return event;
    };

    beforeEach(() => {
        jest.useFakeTimers();
        document.body.innerHTML = `
            <form data-controller="global-search">
                <input type="search" id="global-search-input" aria-expanded="false">
                <div class="dropdown-menu" id="panel">
                    <div role="listbox" id="global-search-listbox"></div>
                    <div id="empty" hidden></div>
                </div>
                <div role="status" id="status"></div>
            </form>
            <button id="outside">Outside</button>`;
        window.fetch = jest.fn(() => respond(RESULTS));

        controller = new GlobalSearchController();
        // The Jest Stimulus mock has none of the real base class getters. Recreate the reserved
        // ones so assigning to them fails here the way it does in the browser.
        ['scope', 'application', 'context', 'identifier', 'targets', 'outlets', 'classes', 'data'].forEach(name => {
            Object.defineProperty(controller, name, { get: () => ({}), configurable: true });
        });
        controller.element = document.querySelector('form');
        controller.inputTarget = document.getElementById('global-search-input');
        controller.panelTarget = document.getElementById('panel');
        controller.listboxTarget = document.getElementById('global-search-listbox');
        controller.emptyTarget = document.getElementById('empty');
        controller.statusTarget = document.getElementById('status');
        controller.urlValue = '/search/suggest';
        controller.minLengthValue = 2;
        controller.delayValue = 250;
        controller.errorMessageValue = 'Search is not available right now. Try again.';
        controller.connect();
    });

    afterEach(() => {
        controller.disconnect();
        document.body.innerHTML = '';
        jest.useRealTimers();
        jest.restoreAllMocks();
        delete window.fetch;
    });

    test('registers on window.Controllers with its targets', () => {
        expect(window.Controllers['global-search']).toBe(GlobalSearchController);
        expect(GlobalSearchController.targets).toEqual(['input', 'panel', 'listbox', 'empty', 'status', 'kind']);
    });

    test('does not search until the minimum length is typed', async () => {
        type('a');
        await settle();

        expect(window.fetch).not.toHaveBeenCalled();
        expect(controller.panelTarget.classList.contains('show')).toBe(false);
    });

    test('waits for typing to stop, then loads suggestions as a background read', async () => {
        type('a');
        type('ad');
        expect(window.fetch).not.toHaveBeenCalled();
        await settle();

        expect(window.fetch).toHaveBeenCalledTimes(1);
        const [url, options] = window.fetch.mock.calls[0];
        expect(url.pathname).toBe('/search/suggest');
        expect(url.searchParams.get('q')).toBe('ad');
        expect(options.headers['X-Requested-With']).toBe('XMLHttpRequest');
        expect(controller.listboxTarget.querySelectorAll('[role="option"]')).toHaveLength(4);
        expect(controller.panelTarget.classList.contains('show')).toBe(true);
        expect(controller.inputTarget.getAttribute('aria-expanded')).toBe('true');
        expect(controller.statusTarget.textContent).toBe('3 results. Use the up and down arrow keys to review.');
        expect(controller.emptyTarget.hidden).toBe(true);
    });

    test('arrow keys move the active option and skip ones that cannot be opened', async () => {
        type('ad');
        await settle();

        press('ArrowDown');
        expect(controller.inputTarget.getAttribute('aria-activedescendant')).toBe('global-search-option-members-0');
        expect(document.getElementById('global-search-option-members-0').getAttribute('aria-selected')).toBe('true');

        press('ArrowDown');
        expect(controller.inputTarget.getAttribute('aria-activedescendant')).toBe('global-search-option-members-2');
        expect(document.getElementById('global-search-option-members-0').getAttribute('aria-selected')).toBe('false');

        press('ArrowDown');
        press('ArrowDown');
        expect(controller.inputTarget.getAttribute('aria-activedescendant')).toBe('global-search-option-members-0');

        press('ArrowUp');
        expect(controller.inputTarget.getAttribute('aria-activedescendant')).toBe('global-search-option-all');
    });

    test('Enter opens the active option and otherwise leaves the form to submit', async () => {
        type('ad');
        await settle();

        const untouched = press('Enter');
        expect(untouched.preventDefault).not.toHaveBeenCalled();

        press('ArrowDown');
        const option = document.getElementById('global-search-option-members-0');
        const click = jest.fn(event => event.preventDefault());
        option.addEventListener('click', click);
        const opened = press('Enter');

        expect(opened.preventDefault).toHaveBeenCalled();
        expect(click).toHaveBeenCalledTimes(1);
    });

    test('Escape and an outside click close the suggestions, and focus reopens them', async () => {
        type('ad');
        await settle();
        press('ArrowDown');

        const escape = press('Escape');
        expect(escape.preventDefault).toHaveBeenCalled();
        expect(controller.panelTarget.classList.contains('show')).toBe(false);
        expect(controller.inputTarget.getAttribute('aria-expanded')).toBe('false');
        expect(controller.inputTarget.hasAttribute('aria-activedescendant')).toBe(false);

        controller.reopen();
        expect(controller.panelTarget.classList.contains('show')).toBe(true);

        document.getElementById('outside').click();
        expect(controller.panelTarget.classList.contains('show')).toBe(false);
    });

    test('no results shows and announces the message without expanding the listbox', async () => {
        window.fetch = jest.fn(() => respond(NO_RESULTS));
        type('zz');
        await settle();

        expect(controller.emptyTarget.hidden).toBe(false);
        expect(controller.emptyTarget.textContent).toBe('No results for "zz".');
        expect(controller.statusTarget.textContent).toBe('No results for "zz".');
        expect(controller.inputTarget.getAttribute('aria-expanded')).toBe('false');
    });

    test('a rate-limited answer shows the message the server sent', async () => {
        window.fetch = jest.fn(() => respond(
            '<div data-global-search-results data-message="Too many searches. Wait a moment and try again."></div>',
            429,
        ));
        type('ad');
        await settle();

        expect(controller.emptyTarget.textContent).toBe('Too many searches. Wait a moment and try again.');
    });

    test('a failed or unexpected answer shows the error message', async () => {
        window.fetch = jest.fn(() => respond('<html><body>Sign in</body></html>'));
        type('ad');
        await settle();
        expect(controller.emptyTarget.textContent).toBe('Search is not available right now. Try again.');

        window.fetch = jest.fn(() => Promise.reject(new Error('offline')));
        type('ada');
        await settle();
        expect(controller.statusTarget.textContent).toBe('Search is not available right now. Try again.');
        expect(controller.listboxTarget.children).toHaveLength(0);
    });

    test('an answer for text that has since changed is discarded', async () => {
        let finish;
        window.fetch = jest.fn(() => new Promise(resolve => { finish = resolve; }));
        type('ad');
        jest.runOnlyPendingTimers();
        controller.inputTarget.value = 'adam';
        finish({ ok: true, status: 200, text: () => Promise.resolve(RESULTS) });
        for (let i = 0; i < 6; i++) await Promise.resolve();

        expect(controller.listboxTarget.children).toHaveLength(0);
        expect(controller.panelTarget.classList.contains('show')).toBe(false);
    });

    test('clearing the field forgets the suggestions', async () => {
        type('ad');
        await settle();
        type('');

        expect(controller.listboxTarget.children).toHaveLength(0);
        expect(controller.statusTarget.textContent).toBe('');
        expect(controller.panelTarget.classList.contains('show')).toBe(false);
    });

    test('text searched a moment ago is shown again without asking the server', async () => {
        type('ad');
        await settle();
        type('adx');
        await settle();
        expect(window.fetch).toHaveBeenCalledTimes(2);

        type('ad');

        expect(window.fetch).toHaveBeenCalledTimes(2);
        expect(controller.options()).toHaveLength(3);
        expect(controller.statusTarget.textContent).toBe('3 results. Use the up and down arrow keys to review.');
        expect(controller.inputTarget.hasAttribute('aria-busy')).toBe(false);
    });

    test('kept answers expire after a minute', async () => {
        type('ad');
        await settle();
        jest.setSystemTime(Date.now() + 61000);

        type('ad');
        await settle();

        expect(window.fetch).toHaveBeenCalledTimes(2);
    });

    test('a rate-limited answer is not kept', async () => {
        window.fetch.mockImplementationOnce(() => respond(NO_RESULTS, 429));
        type('ad');
        await settle();
        type('a');

        type('ad');
        await settle();

        expect(window.fetch).toHaveBeenCalledTimes(2);
        expect(controller.options()).toHaveLength(3);
    });

    test('Ctrl+K focuses the field until the controller disconnects', () => {
        const shortcut = () => {
            const event = new KeyboardEvent('keydown', { key: 'k', ctrlKey: true, bubbles: true, cancelable: true });
            document.dispatchEvent(event);
            return event;
        };

        expect(shortcut().defaultPrevented).toBe(true);
        expect(document.activeElement).toBe(controller.inputTarget);

        controller.inputTarget.blur();
        controller.disconnect();
        expect(shortcut().defaultPrevented).toBe(false);
        expect(document.activeElement).not.toBe(controller.inputTarget);
    });

    describe('type list', () => {
        const KINDS = { kinds: [{ key: 'gatherings', label: 'Upcoming gatherings' }, { key: 'branches', label: 'Branches' }] };
        let select;

        beforeEach(() => {
            select = document.createElement('select');
            select.innerHTML = '<option value="">Any</option>';
            controller.element.prepend(select);
            controller.hasKindTarget = true;
            controller.kindTarget = select;
            controller.kindsUrlValue = '/search/kinds';
            controller.kindsLoadedValue = false;
        });

        const choose = key => {
            if (![...select.options].some(option => option.value === key)) select.add(new Option(key, key));
            select.value = key;
        };

        test('sends the picked kind and keeps answers apart per kind', async () => {
            type('ad');
            await settle();
            choose('branches');
            controller.changeKind();
            await settle();

            expect(window.fetch).toHaveBeenCalledTimes(2);
            expect(window.fetch.mock.calls[0][0].searchParams.has('type')).toBe(false);
            expect(window.fetch.mock.calls[1][0].searchParams.get('type')).toBe('branches');

            choose('');
            controller.changeKind();
            await settle();
            expect(window.fetch).toHaveBeenCalledTimes(2);
        });

        test('an answer for a kind no longer picked is discarded', async () => {
            let finish;
            window.fetch.mockImplementationOnce(() => new Promise(resolve => { finish = resolve; }));
            choose('branches');
            type('ad');
            jest.runOnlyPendingTimers();
            choose('');
            finish({ ok: true, status: 200, text: () => Promise.resolve(RESULTS) });
            for (let i = 0; i < 6; i++) await Promise.resolve();

            expect(controller.options()).toHaveLength(0);
        });

        test('focusing the field after changing kind searches again', async () => {
            type('ad');
            await settle();
            select.value = 'branches';
            choose('branches');

            controller.reopen();
            await settle();

            expect(window.fetch).toHaveBeenCalledTimes(2);
        });

        test('loads the kinds once, keeping the current choice', async () => {
            choose('branches');
            window.fetch = jest.fn(() => Promise.resolve({ ok: true, json: () => Promise.resolve(KINDS) }));

            await controller.loadKinds();
            await controller.loadKinds();

            expect(window.fetch).toHaveBeenCalledTimes(1);
            expect(window.fetch.mock.calls[0][0].pathname).toBe('/search/kinds');
            expect([...select.options].map(option => option.value)).toEqual(['', 'gatherings', 'branches']);
            expect(select.value).toBe('branches');
            expect(select.options[1].textContent).toBe('Upcoming gatherings');
        });

        test('does not ask for kinds the page already rendered', async () => {
            controller.kindsLoadedValue = true;

            await controller.loadKinds();

            expect(window.fetch).not.toHaveBeenCalled();
        });

        test('a failed kinds request leaves the list at Any and tries again later', async () => {
            window.fetch = jest.fn()
                .mockImplementationOnce(() => Promise.resolve({ ok: false, json: () => Promise.resolve({}) }))
                .mockImplementationOnce(() => Promise.resolve({ ok: true, json: () => Promise.resolve(KINDS) }));

            await controller.loadKinds();
            expect(select.options).toHaveLength(1);

            await controller.loadKinds();
            expect(select.options).toHaveLength(3);
        });
    });
});
