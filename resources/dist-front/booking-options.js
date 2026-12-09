export const iso = date => date.toISOString().slice(0, 10);
export const shift = (date, days) => new Date(+date + days * 86400000);
export const monthDate = (month, step = 0) => {
	const date = new Date(month + '-01');
	date.setUTCMonth(date.getUTCMonth() + step);
	return date;
};
export function dateIn(timeZone) {
	const format = new Intl.DateTimeFormat('sv-SE', {
		timeZone, year: 'numeric', month: '2-digit', day: '2-digit',
	});
	return value => format.format(new Date(value));
}
export const element = (tag, text) => Object.assign(document.createElement(tag), { textContent: text });


export function timezones(form, onChange) {
    const field = form.elements.timezone;
    const host = field.value;
    const guest = Intl.DateTimeFormat().resolvedOptions().timeZone || host;
    const wrapper = form.querySelector('[data-guest-zone]');
    if (!wrapper) {
        field.value = guest;
        const label = form.querySelector('[data-zone]');
        if (label) label.textContent = guest;
        return field;
    }

    // ECMA-402 §8.3.2 https://tc39.es/ecma402/#sec-intl.supportedvaluesof
    const zones = [...new Set([guest, host, ...(Intl.supportedValuesOf?.('timeZone') ?? [])])];
    const select = wrapper.querySelector('select');
    select.replaceChildren(...zones.map(zone => new Option(zone, zone)));
    field.value = select.value = guest;
    const name = wrapper.querySelector('[data-zone-name]');
    const show = () => { if (name) name.textContent = select.value; };
    show();
    select.addEventListener('change', () => {
        field.value = select.value;
        show();
        onChange();
    });
    form.querySelector('[data-host-zone]').hidden = true;
    wrapper.hidden = false;
    return select;
}

export function durationChoice(id, form, load) {
    const select = document.getElementById(id + '-duration');
    if (!select) return null;

    const choiceForm = select.form;
    const field = form.elements.duration;
    choiceForm.querySelector('[data-apply-duration]').hidden = true;
    choiceForm.addEventListener('submit', event => event.preventDefault());
    select.addEventListener('change', async () => {
        const focused = document.activeElement === select;
        const previous = field.value;
        field.value = select.value;
        if (!await load()) field.value = select.value = previous;
        if (focused && document.activeElement === document.body) select.focus();
    });
    return select;
}

export function showFieldErrors(form, errors, messages, externalField) {
    for (const error of errors) {
        const message = messages?.[error.dataset.fieldError]?.[0];
        if (!message) continue;
        error.textContent = message;
        error.hidden = false;
        for (const field of form.querySelectorAll('[aria-describedby="' + error.id + '"]')) {
            field.setAttribute('aria-invalid', 'true');
        }
        if (externalField?.getAttribute('aria-describedby') === error.id) externalField.ariaInvalid = 'true';
    }

    return form.querySelector('[aria-invalid]') || (externalField?.ariaInvalid === 'true' ? externalField : null);
}

export function slotsUrl(url, form, from, to) {
    const query = new URLSearchParams({ from, to });
    if (form.elements.duration) query.set('duration', form.elements.duration.value);
    return `${url}?${query}`;
}

// A group appointment tells how many seats are left: a map of start to seats from the slots JSON (`seats_left`).
export function seatsOf(slots) {
    return new Map(slots.filter(slot => slot.seats_left != null).map(slot => [slot.start, +slot.seats_left]));
}

// The visible "3 spots left" text of one time, in the language the server rendered into the data attributes.
export function seatNote(data, count) {
    const note = document.createElement('small');
    note.dataset.seats = '';
    note.textContent = (count === 1 ? data.seatsOne : data.seatsMany).replace(':count', count);
    return note;
}

// Headings "morning / afternoon / evening" between the times, by the hour in the zone the guest sees (names: data-parts).
export function dayParts(list, names, zone) {
    let part, index = 0;
    for (const heading of list.querySelectorAll('[data-part]')) heading.remove();
    for (const label of list.querySelectorAll('label')) {
        label.style.setProperty('--i', index++); // stagger of the rise-in, see the CSS
        const hour = +new Intl.DateTimeFormat('en', { hour: 'numeric', hourCycle: 'h23', timeZone: zone }).format(new Date(label.firstElementChild.value));
        const next = hour < 12 ? 0 : hour < 18 ? 1 : 2;
        if (next === part) continue;
        const heading = document.createElement('span');
        heading.dataset.part = '';
        heading.textContent = names[part = next];
        label.before(heading);
    }
}

// The step row (`steps`): each step is ticked (`data-done`) while the form really is in that state, so a tick goes
// away again when its input turns invalid. Day: a day is selected. Time: a time is chosen. Details: every field valid.
export function progress(calendar, form) {
    const done = {
        day: () => calendar.querySelector('[aria-selected=true]'),
        time: () => form.querySelector('[name=start]:checked'),
        details: () => [...calendar.querySelectorAll('.booking-calendar__details :is(input, select, textarea)')].every(field => field.checkValidity()),
    };
    const update = event => {
        for (const step of calendar.querySelectorAll('[data-stage]')) step.toggleAttribute('data-done', !!done[step.dataset.stage]());
        // A marked field that is valid again loses its mark and its message at once; the status line goes with the last one.
        for (const field of form.querySelectorAll('[aria-invalid]')) {
            if (event?.target.name && event.target.name !== field.name) continue;
            if (field.name === 'start' ? !form.querySelector('[name=start]:checked') : !field.checkValidity()) continue;
            field.removeAttribute('aria-invalid');
            document.getElementById(field.getAttribute('aria-describedby')).hidden = true;
        }
        const status = calendar.querySelector('[data-status]');
        if (status.textContent === calendar.dataset.validation && !form.querySelector('[aria-invalid]')) status.textContent = '';
    };
    form.addEventListener('input', update);
    form.addEventListener('change', update);
    update();
    return update;
}

// Marks every invalid required field with its own message (the first problem of each), the way the server does.
export function checkForm(form, messages) {
    let first;
    for (const field of form.querySelectorAll(':invalid')) {
        const error = document.getElementById(field.getAttribute('aria-describedby'));
        if (!error?.hidden) continue;
        const key = field.type === 'checkbox' ? 'accepted' : field.name === 'start' || field.name === 'name' || field.name === 'email' ? field.name : 'required';
        error.textContent = messages[key];
        error.hidden = false;
        field.setAttribute('aria-invalid', 'true');
        first ??= field;
    }
    return first;
}

// A day was clicked and its times are still on the way: the old times can neither be chosen nor read as the new day's.
export function pending(list, heading) {
    list.setAttribute('aria-busy', 'true');
    for (const input of list.querySelectorAll('input')) input.disabled = true;
    list.querySelector('legend')?.replaceChildren(heading);
}

export function nextUrl(result) {
    return result.checkout_url || result.redirect_url || result.manage_url;
}

export function clearFieldErrors(form, errors, externalField) {
    for (const error of errors) error.hidden = true;
    for (const field of form.querySelectorAll('[aria-invalid]')) field.removeAttribute('aria-invalid');
    externalField?.removeAttribute('aria-invalid');
}
