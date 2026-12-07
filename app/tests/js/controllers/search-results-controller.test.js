require('../../../assets/js/controllers/search-results-controller.js');
const SearchResultsController = window.Controllers['search-results'];

describe('SearchResultsController', () => {
    let controller;
    let resize;
    let observed;

    const connect = hash => {
        window.history.replaceState(null, '', '/search?q=Stargate' + hash);
        controller = new SearchResultsController();
        controller.element = document.getElementById('results');
        controller.connect();
    };

    beforeEach(() => {
        jest.useFakeTimers();
        document.body.innerHTML = `
            <div id="results">
                <section id="search-results-gatherings"><h2>Upcoming gatherings</h2></section>
            </div>
            <section id="search-results-elsewhere"></section>`;
        observed = null;
        window.ResizeObserver = jest.fn(callback => {
            resize = callback;
            return { observe: target => { observed = target; }, disconnect: jest.fn(() => { observed = null; }) };
        });
        Element.prototype.scrollIntoView = jest.fn();
    });

    afterEach(() => {
        controller?.disconnect();
        jest.useRealTimers();
    });

    test('keeps the linked section in place while the page lays out', () => {
        connect('#search-results-gatherings');
        const section = document.getElementById('search-results-gatherings');

        resize();
        resize();

        expect(observed).toBe(document.body);
        expect(section.scrollIntoView).toHaveBeenCalledTimes(2);
        expect(section.scrollIntoView).toHaveBeenCalledWith({ block: 'start' });
    });

    test('lets go once the member scrolls or presses a key', () => {
        connect('#search-results-gatherings');

        window.dispatchEvent(new Event('wheel'));

        expect(observed).toBeNull();
    });

    test('lets go after the page has settled', () => {
        connect('#search-results-gatherings');

        jest.advanceTimersByTime(2000);

        expect(observed).toBeNull();
    });

    test('ignores other addresses and sections outside the results', () => {
        connect('');
        connect('#main-content');
        connect('#search-results-elsewhere');
        connect('#%E0%A4%A');

        expect(window.ResizeObserver).not.toHaveBeenCalled();
    });
});
