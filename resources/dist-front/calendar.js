import { checkForm, clearFieldErrors, dayParts, durationChoice, nextUrl, progress, seatNote, seatsOf, showFieldErrors, slotsUrl, timezones } from './booking-options.js';

const iso = date => date.toISOString().slice(0, 10);
const shift = (date, days) => new Date(+date + days * 86400000);
const monthDate = (month, step = 0) => {
	const date = new Date(month + '-01');
	date.setUTCMonth(date.getUTCMonth() + step);
	return date;
};
function dateIn(timeZone) {
	const format = new Intl.DateTimeFormat('sv-SE', {
		timeZone, year: 'numeric', month: '2-digit', day: '2-digit',
	});
	return value => format.format(new Date(value));
}
const element = (tag, text) => Object.assign(document.createElement(tag), { textContent: text });

for (const calendar of document.querySelectorAll('[data-booking-calendar]')) {
	const data = calendar.dataset;
	const find = selector => calendar.querySelector(selector);
	const form = find('[data-booking-form]') || find('form'), grid = find('tbody');
	const list = find('[data-slot-list]');
	const status = find('[data-status]');
	const submit = form.querySelector('[type=submit]');
	const errors = form.querySelectorAll('[data-field-error]');
	const format = (options, timeZone = 'UTC') => new Intl.DateTimeFormat(calendar.lang, { ...options, timeZone }).format;
	const dateLabel = format({ dateStyle: 'full' });
	const monthLabel = format({ month: 'long', year: 'numeric' });
	let { month, selected } = data;
	let unavailable, groups, busy, booked;
	let seats = new Map();

	function link(target, day) {
		const url = new URL(location.href);
		url.searchParams.set('booking_month', target);
		url.searchParams.delete('booking_day');
		if (form.elements.duration) {
			url.searchParams.set('booking_type', form.elements._booking_type.value);
			url.searchParams.set('booking_duration', form.elements.duration.value);
		}
		if (day) url.searchParams.set('booking_day', day);
		url.hash = calendar.id;
		return url;
	}
	const inRange = target => target >= data.today.slice(0, 7) && target <= data.limit;
	function navigation() {
		const arrows = [...find('nav').children];
		for (const control of arrows) {
			const target = iso(monthDate(month, +control.dataset.step)).slice(0, 7);
			control.dataset.target = target;
			if (inRange(target)) control.href = link(target);
			else control.removeAttribute('href');
			control.ariaDisabled = String(!control.href);
			control.ariaHidden = control.href ? null : 'true';
		}
		const focused = document.activeElement;
		if (arrows.includes(focused) && !focused.href) arrows.find(control => control.href)?.focus();
	}
	const days = () => [...grid.querySelectorAll('[data-day]')];
	function rove(day, focus = false) {
		for (const cell of days()) cell.tabIndex = cell === day ? 0 : -1;
		if (focus) day?.focus();
	}
	function selection() {
		for (const day of days()) day.parentElement.ariaSelected = String(day.dataset.day === selected);
	}
	function showLocalTimes() {
		const zone = form.elements.timezone.value;
		const guestDate = dateIn(zone);
		const time = format({ timeStyle: 'short' }, zone);
		const datedTime = format({ dateStyle: 'medium', timeStyle: 'short' }, zone);
		for (const input of list.querySelectorAll('input')) {
			input.nextSibling.textContent = (guestDate(input.value) === selected ? time : datedTime)(new Date(input.value));
		}
		dayParts(list, data.parts.split('|'), zone);
	}
	function times() {
		const starts = groups.get(selected);
		if (!starts) return list.replaceChildren(element('p', unavailable ? data.unavailable : groups.size ? data.chooseDay : data.empty));
		const fieldset = element('fieldset');
		const box = element('div');
		box.className = 'booking-calendar__times';
		fieldset.append(element('legend', dateLabel(new Date(selected))), box);
		for (const start of starts) {
			const label = find('[data-time]').content.firstElementChild.cloneNode(true);
			label.firstElementChild.value = start;
			label.append(document.createTextNode(''));
			if (seats.has(start)) label.append(seatNote(data, seats.get(start)));
			box.append(label);
		}
		list.replaceChildren(fieldset);
		showLocalTimes();
	}
	function bounds(target) {
		const first = monthDate(target);
		const last = shift(monthDate(target, 1), -1);
		return [shift(first, -((first.getUTCDay() - data.weekStart + 7) % 7)),
			shift(last, (+data.weekStart + 13 - last.getUTCDay()) % 7)];
	}
	function render(first, last) {
		find('caption').textContent = monthLabel(monthDate(month));
		grid.replaceChildren();
		for (let week = first; week <= last; week = shift(week, 7)) {
			const row = grid.insertRow();
			for (let column = 0; column < 7; column++) {
				const date = shift(week, column);
				const key = iso(date);
				const cell = row.insertCell();
				if (!key.startsWith(month)) continue;
				const count = groups.get(key)?.length || 0;
				const day = element(count ? 'a' : 'span', date.getUTCDate());
				day.dataset.day = key;
				if (count) {
					day.href = link(month, key);
					day.append(element('small', count));
				} else {
					day.role = 'button';
					day.ariaDisabled = 'true';
				}
				if (key === data.today) day.ariaCurrent = 'date';
				const label = count === 1 ? data.oneTime : count ? data.manyTimes : data.noTimes;
				day.ariaLabel = dateLabel(date) + ', ' + label.replace(':count', count);
				cell.append(day);
			}
		}
	}
	function controls(working) {
		busy = working;
		submit.disabled = busy || booked || !list.querySelector('input');
		if (duration) duration.disabled = busy || booked;
		zone.disabled = busy || booked;
	}
	async function load(target, day, focus, message = '', refresh = false) {
		const [first, last] = bounds(target);
		controls(true);
		status.textContent = message || data.loading;
		try {
			const redraw = !groups || month !== target || message || refresh;
			if (redraw) {
				const response = await fetch(slotsUrl(data.slots, form, iso(first), iso(last)), { cache: 'no-store' });
				if (!response.ok) throw Error();
				const { timezone, slots, unavailable: blocked } = await response.json();
				const scheduleDay = dateIn(timezone);
				groups = new Map();
				seats = seatsOf(slots);
				for (const { start } of slots) {
					const key = scheduleDay(start);
					if (!key.startsWith(target)) continue;
					groups.set(key, [...(groups.get(key) || []), start]);
				}
				unavailable = blocked;
			}
			month = target;
			selected = groups.has(day) ? day : '';
			if (!day && month === data.today.slice(0, 7)) selected = groups.keys().next().value || '';
			if (redraw) render(first, last);
			selection();
			navigation();
			times();
			steps();
			rove(days().find(cell => cell.dataset.day === (focus || selected)) || days()[0], !!focus);
			history.replaceState(history.state, '', link(month, selected));
			// What the guest sees (date, times) is announced by the times list itself (aria-live); no count here.
			status.textContent = message || (unavailable ? data.unavailable : '');
			return true;
		} catch {
			status.textContent = data.error;
			return false;
		} finally {
			controls(false);
		}
	}

	const steps = progress(calendar, form);
	const zone = timezones(form, showLocalTimes);
	const duration = durationChoice(calendar.id, form, () => load(month, selected, null, '', true));
	showLocalTimes();
	navigation();
	rove(days().find(day => day.dataset.day === selected) || days()[0]);

	calendar.addEventListener('click', event => {
		const anchor = event.composedPath().find(node => node.matches?.('a[data-day], a[data-step]'));
		if (!anchor || event.ctrlKey || event.metaKey || event.shiftKey) return;
		event.preventDefault();
		if (busy || booked || !anchor.href) return;
		load(anchor.dataset.target || month, anchor.dataset.day, anchor.dataset.day).then(ok => ok || location.assign(anchor.href));
	});
	grid.addEventListener('keydown', event => {
		const cell = event.target;
		if (!cell.dataset.day) return;
		const cells = days();
		const col = cell.parentElement.cellIndex;
		const movement = { ArrowLeft: -1, ArrowRight: 1, ArrowUp: -7, ArrowDown: 7, Home: -col, End: 6 - col }[event.key];
		if (movement !== undefined) {
			event.preventDefault();
			rove(cells[Math.max(0, Math.min(cells.length - 1, cells.indexOf(cell) + movement))], true);
		}
		if (['PageUp', 'PageDown'].includes(event.key)) {
			event.preventDefault();
			const next = monthDate(month, event.key === 'PageUp' ? -1 : 1);
			const target = iso(next).slice(0, 7);
			const day = Math.min(+cell.dataset.day.slice(8), shift(monthDate(target, 1), -1).getUTCDate());
			if (!busy && !booked && inRange(target)) load(target, null, iso(shift(next, day - 1)));
		}
	});

	form.noValidate = true; // server messages, not the browser's bubble
	form.addEventListener('submit', async event => {
		event.preventDefault();
		if (submit.disabled) return;
		clearFieldErrors(form, errors, duration);
		const invalid = checkForm(form, JSON.parse(data.messages));
		if (invalid) {
			status.textContent = data.validation;
			return invalid.focus();
		}
		const body = { answers: {} };
		for (const [key, value] of new FormData(form)) {
			if (key.startsWith('answers[')) body.answers[key.slice(8, -1)] = value;
			else body[key] = value;
		}
		controls(true);
		status.textContent = data.loading;
		try {
			const response = await fetch(form.action, {
				method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify(body),
			});
			const result = await response.json();
			if (response.status === 409) {
				await load(month, selected, null, result.message || data.conflict);
			} else if (response.status === 422) {
				controls(false);
				const firstInvalid = showFieldErrors(form, errors, result.errors, duration);
				status.textContent = firstInvalid ? data.validation : result.message || data.error;
				firstInvalid?.focus();
			} else if (!response.ok) {
				status.textContent = result.message || data.error;
			} else {
				booked = true;
				// The embed page listens for this and shows its own confirmation instead of the redirect.
				if (!form.dispatchEvent(new CustomEvent('booking:result', { detail: result, cancelable: true }))) return;
				if (nextUrl(result)) {
					location.assign(nextUrl(result));
				} else {
					status.textContent = data.checkEmail;
					for (const field of form.elements) field.disabled = true;
				}
			}
		} catch {
			status.textContent = data.error;
		} finally {
			controls(false);
		}
	});
}
