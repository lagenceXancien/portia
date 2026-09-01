'use strict';

export function normalizeDatePickerTime(value, fallback = '09:00') {
    const match = String(value || '').match(/^([01]\d|2[0-3]):([0-5]\d)$/);

    return match ? `${match[1]}:${match[2]}` : fallback;
}

export function datePickerDateFromTimestamp(value, withTime = false) {
    const timestamp = Number(value);
    if (!Number.isFinite(timestamp)) {
        return null;
    }

    const instant = new Date(timestamp * 1000);
    if (Number.isNaN(instant.getTime())) {
        return null;
    }

    if (withTime) {
        return instant;
    }

    // Date-only values are stored at UTC midnight. Rebuild the same calendar
    // day locally so users west of UTC do not see the previous day selected.
    return new Date(
        instant.getUTCFullYear(),
        instant.getUTCMonth(),
        instant.getUTCDate()
    );
}

export function datePickerTimeFromDate(date, fallback = '09:00') {
    if (!(date instanceof Date) || Number.isNaN(date.getTime())) {
        return fallback;
    }

    return `${String(date.getHours()).padStart(2, '0')}:${String(date.getMinutes()).padStart(2, '0')}`;
}

export function datePickerTimestamp(date, withTime = false, time = '09:00') {
    if (!(date instanceof Date) || Number.isNaN(date.getTime())) {
        return null;
    }

    if (!withTime) {
        return Math.floor(Date.UTC(
            date.getFullYear(),
            date.getMonth(),
            date.getDate(),
            0,
            0,
            0,
            0
        ) / 1000);
    }

    const [hours, minutes] = normalizeDatePickerTime(time).split(':').map(Number);
    const localDateTime = new Date(
        date.getFullYear(),
        date.getMonth(),
        date.getDate(),
        hours,
        minutes,
        0,
        0
    );

    return Math.floor(localDateTime.getTime() / 1000);
}
