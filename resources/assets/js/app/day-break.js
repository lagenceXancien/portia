// The cleaner thread (18/12): the quiet date line shown where the day changes between two messages.
// Nothing above a thread that starts today: the date would say what the person already knows.
const asDate = value => {
    const date = new Date(typeof value === 'number' ? value * 1000 : value);

    return value && !Number.isNaN(date.getTime()) ? date : null;
};

const midnight = date => new Date(date.getFullYear(), date.getMonth(), date.getDate()).getTime();

/** '' when no line is due, else « Aujourd'hui », « Hier » or the day written out. */
export function dayBreakLabel(previous, current, now = new Date(), locale = undefined) {
    const day = asDate(current);
    const before = asDate(previous);
    if (!day || (previous != null && !before)) return '';
    if (midnight(before || now) === midnight(day)) return '';

    const days = Math.round((midnight(day) - midnight(now)) / 86400000);
    const label = days === 0 || days === -1
        ? new Intl.RelativeTimeFormat(locale, { numeric: 'auto' }).format(days, 'day')
        : day.toLocaleDateString(locale, {
            weekday: 'long',
            day: 'numeric',
            month: 'long',
            ...(day.getFullYear() === now.getFullYear() ? {} : { year: 'numeric' }),
        });

    return label.charAt(0).toUpperCase() + label.slice(1);
}
