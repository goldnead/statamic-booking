// UTC is only a coordinate system for date-only values. The server supplies
// the host offset on each instant, so these calculations never use browser time.
const civil = (date) => new Date(date + 'T00:00:00Z');
const dateKey = (date) => date.toISOString().slice(0, 10);

export function addDays(date, count) {
    const result = civil(date);
    result.setUTCDate(result.getUTCDate() + count);
    return dateKey(result);
}

function monday(date) {
    return addDays(date, -((civil(date).getUTCDay() + 6) % 7));
}

export function move(date, view, step) {
    if (view === 'week') return addDays(date, step * 7);

    const result = civil(date.slice(0, 7) + '-01');
    result.setUTCMonth(result.getUTCMonth() + step);
    return dateKey(result);
}

export function visibleDays(date, view) {
    const first = monday(view === 'month' ? date.slice(0, 7) + '-01' : date);
    const last = view === 'month' ? addDays(monday(addDays(move(date, view, 1), -1)), 6) : addDays(first, 6);
    const days = [];
    for (let day = first; day <= last; day = addDays(day, 1)) days.push(day);
    return days;
}

export function formatDay(date, locale, options) {
    return new Intl.DateTimeFormat(locale, { ...options, timeZone: 'UTC' }).format(civil(date));
}

export function hostDate(instant, timezone) {
    const parts = new Intl.DateTimeFormat('en', { timeZone: timezone, year: 'numeric', month: '2-digit', day: '2-digit' })
        .formatToParts(instant);
    return ['year', 'month', 'day'].map((type) => parts.find((part) => part.type === type).value).join('-');
}

export function formatInstant(instant, locale, timezone, options) {
    return new Intl.DateTimeFormat(locale, { ...options, timeZone: timezone }).format(new Date(instant));
}

export function formatTime(instant, locale, timezone) {
    return formatInstant(instant, locale, timezone, { timeStyle: 'short' });
}

// Every status gets its own colour AND a second cue that survives without colour vision:
// a symbol in front of the text plus a border or strike-through. The symbols are decorative
// (aria-hidden in the templates); the status name stays part of the visible text and the label.
const statusLook = {
    booked: { color: 'green', symbol: '✓', classes: '' },
    rescheduled: { color: 'blue', symbol: '↻', classes: '' },
    requested: { color: 'amber', symbol: '?', classes: 'outline outline-1 outline-solid outline-offset-1 outline-current' },
    held: { color: 'violet', symbol: '◔', classes: 'outline outline-1 outline-dashed outline-offset-1 outline-current' },
    expired: { color: 'default', symbol: '–', classes: 'opacity-70' },
    cancelled: { color: 'red', symbol: '⊘', classes: 'line-through' },
    rejected: { color: 'rose', symbol: '✕', classes: 'outline outline-2 outline-dotted outline-offset-1 outline-current' },
};
// Outlines, not borders: the Badge drops its border in dark mode (`dark:border-none`), an outline stays.

export const statusColor = (status) => statusLook[status]?.color ?? 'default';
export const statusSymbol = (status) => statusLook[status]?.symbol ?? '•';
export const statusClasses = (status) => statusLook[status]?.classes ?? '';

export const statusKey = (status) => 'statamic-booking::messages.status_' + status;
export const agendaKey = (key) => 'statamic-booking::cp.agenda.' + key;

export async function fetchJson(url, signal) {
    const response = await fetch(url, { signal, headers: { Accept: 'application/json' } });
    if (!response.ok) throw new Error(String(response.status));
    return response.json();
}

function clockMinute(instant) {
    return Number(instant.slice(11, 13)) * 60 + Number(instant.slice(14, 16)) + Number(instant.slice(17, 19)) / 60;
}

export function segments(events, day) {
    return events.flatMap((event) => {
        const startDay = event.start.slice(0, 10);
        const endDay = event.end.slice(0, 10);
        const start = startDay < day ? 0 : clockMinute(event.start);
        let end = endDay > day ? 1440 : clockMinute(event.end);
        if (startDay === day && endDay === day) {
            // Across a clock change the wall-clock difference lies; the real duration does not.
            const real = (Date.parse(event.end) - Date.parse(event.start)) / 60000;
            if (real > 0) end = Math.min(1440, start + real);
        }
        if (startDay > day || endDay < day || (startDay < day && end === 0)) return [];

        // Keep short or zero-duration records reachable with the keyboard.
        const top = Math.min(start, 1435);
        return [{ event, start: top, end: Math.max(top + 5, end) }];
    });
}

/** What a badge shows as the title: a group session without its seat count (that has its own chip, see `seatCount`). */
export const eventTitle = (event) => (event.capacity != null && event.event_type ? event.event_type : event.name);

/** "3/8" for a group session, nothing for a single appointment. */
export const seatCount = (event) => (event.capacity != null ? `${event.seats_taken ?? 0}/${event.capacity}` : null);

export function bookingLabel(event, locale, timezone, name, status) {
    return [
        formatInstant(event.start, locale, timezone, { weekday: 'long', month: 'long', day: 'numeric', hour: 'numeric', minute: 'numeric' }),
        name,
        status,
    ].join(', ');
}

export function placeBookings(items) {
    const sorted = [...items].sort((a, b) => a.start - b.start || b.end - a.end);
    let columns = [];
    let group = [];
    const finishGroup = () => {
        for (const member of group) member.width = columns.length;
    };

    for (const item of sorted) {
        if (columns.every((end) => end <= item.start)) {
            finishGroup();
            group = [];
            columns = [];
        }

        const available = columns.findIndex((end) => end <= item.start);
        item.column = available === -1 ? columns.length : available;
        columns[item.column] = item.end;
        group.push(item);
    }

    finishGroup();
    return sorted;
}
