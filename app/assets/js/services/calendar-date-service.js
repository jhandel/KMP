/** Date-only API fields use the calendar on the device, without a UTC conversion. */
export function localCalendarDay(date = new Date()) {
    const pad = value => String(value).padStart(2, '0');
    return [date.getFullYear(), pad(date.getMonth() + 1), pad(date.getDate())].join('-');
}

/** Membership and background checks remain current through their stated day. */
export function cardExpiry(value, prefix = ' - ') {
    const day = value?.slice(0, 10);
    if (!day || !/^\d{4}-\d{2}-\d{2}$/.test(day)) return 'Expiry unknown';
    if (day < localCalendarDay()) return 'Expired';
    return prefix + new Date(day + 'T00:00:00Z').toLocaleDateString(undefined, { timeZone: 'UTC' });
}
