import { cardExpiry, localCalendarDay } from '../../../assets/js/services/calendar-date-service.js';
import timezone from '../../../assets/js/timezone-utils.js';

describe('calendar dates', () => {
    afterEach(() => jest.useRealTimers());

    test('calendar values stay fixed while real timestamps use the requested zone', () => {
        for (const zone of ['America/Chicago', 'Pacific/Auckland', 'UTC']) {
            expect(timezone.formatDate('2027-01-07', zone)).toBe('January 7, 2027');
        }
        expect(timezone.formatDate('2027-01-07T00:00:00Z', 'America/Chicago')).toBe('January 6, 2027');
    });

    test('the entire local expiration day remains valid', () => {
        jest.useFakeTimers().setSystemTime(new Date(2027, 0, 7, 23, 59, 59));
        expect(localCalendarDay()).toBe('2027-01-07');
        expect(cardExpiry('2027-01-07')).toBe(' - ' + new Date(2027, 0, 7).toLocaleDateString());
        expect(cardExpiry(null)).toBe('Expiry unknown');
        jest.advanceTimersByTime(1000);
        expect(cardExpiry('2027-01-07')).toBe('Expired');
    });
});
