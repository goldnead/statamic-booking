import { clearFieldErrors, durationChoice, nextUrl, seatNote, seatsOf, showFieldErrors, slotsUrl, timezones } from './booking-options.js';

const headers = { Accept: 'application/json' };
for (const form of document.querySelectorAll('[data-booking-picker]')) {
  const data = form.dataset;
  const select = selector => form.querySelector(selector);
  const format = options => new Intl.DateTimeFormat(form.lang, options).format;
  const shortDay = format({ day: 'numeric', month: 'short', timeZone: 'UTC' });
  const [list, dates, status, navigation, submit] = [
    '[data-slot-list]', '[data-day-list]', '[data-status]', '[data-navigation]', '[type=submit]'
  ].map(select);
  const [previous, range, next] = navigation.children;
  const errors = [...form.querySelectorAll('[data-field-error]')];
  const startError = select('[data-field-error=start]').id;
  const days = +data.days;
  let from = data.first, to = data.last, booked;
  let starts = [...list.querySelectorAll('[name=start]')].map(input => input.value);
  let blocked = false;
  let seats = seatsOf([...list.querySelectorAll('[name=start][data-seats]')].map(({ value, dataset }) => ({ start: value, seats_left: dataset.seats })));

  const move = (date, offset) => new Date(Date.parse(date) + offset * 864e5).toISOString().slice(0, 10);
  const element = (tag, text = '') => Object.assign(document.createElement(tag), { textContent: text });
  function render(selected) {
    const timeZone = form.elements.timezone.value;
    const day = format({ weekday: 'short', day: 'numeric', month: 'short', timeZone });
    const time = format({ hour: 'numeric', minute: '2-digit', timeZone });
    const groups = new Map();
    for (const start of starts) {
      const date = Date.parse(start);
      const label = day(date);
      if (!groups.has(label)) {
        const group = element('fieldset');
        const grid = element('div');
        grid.className = 'booking-picker__times';
        group.append(element('legend', label), grid);
        groups.set(label, group);
      }
      const option = element('label');
      const input = element('input');
      Object.assign(input, { type: 'radio', name: 'start', value: start, required: true, checked: start === selected });
      input.setAttribute('aria-describedby', startError);
      const clock = element('span', time(date));
      if (seats.has(start)) clock.append(' ', seatNote(data, seats.get(start)));
      option.append(input, clock);
      groups.get(label).lastElementChild.append(option);
    }
    const buttons = [];
    for (const [label, group] of groups) {
      const button = element('button', label);
      button.setAttribute('aria-pressed', false);
      button.type = 'button';
      button.onclick = () => {
        buttons.forEach(day => day.setAttribute('aria-pressed', day === button));
        list.replaceChildren(group);
      };
      buttons.push(button);
      if (group.querySelector(':checked') || buttons.length === 1) button.click();
    }
    dates.replaceChildren(...buttons);
    dates.hidden = !buttons.length;
    if (dates.hidden) list.replaceChildren(element('p', blocked ? data.unavailable : from === data.first ? data.empty : data.emptyPage));
  }
  function controls(busy) {
    previous.disabled = busy || from <= data.first;
    next.disabled = busy || to >= data.limit;
    submit.disabled = busy || booked || !list.querySelector('input');
    if (duration) duration.disabled = busy || booked;
    zone.disabled = busy || booked;
    range.textContent = `${shortDay(Date.parse(from))} – ${shortDay(Date.parse(to))}`;
  }
  async function load(first, message = '') {
    const last = move(first, days - 1);
    controls(true);
    status.textContent = message || data.loading;
    try {
      const response = await fetch(slotsUrl(data.slots, form, first, last), { headers, cache: 'no-store' });
      if (!response.ok) throw 0;
      const { slots, unavailable } = await response.json();
      from = first;
      to = last;
      blocked = unavailable;
      starts = slots.map(({ start }) => start);
      seats = seatsOf(slots);
      render();
      status.textContent = unavailable ? data.unavailable : message;
      return true;
    } catch {
      status.textContent = (message + ' ' + data.error).trim();
      return false;
    } finally {
      controls(false);
    }
  }

  const zone = timezones(form, () => render(list.querySelector(':checked')?.value));
  const duration = durationChoice(form.id, form, () => load(from));
  render(list.querySelector(':checked')?.value);
  navigation.hidden = false;
  controls(false);
  for (const [button, step] of [[previous, -days], [next, days]]) {
    button.onclick = async () => {
      await load(move(from, step));
      (button.disabled ? (step < 0 ? next : previous) : button).focus();
    };
  }
  form.addEventListener('submit', async event => {
    event.preventDefault();
    if (submit.disabled) return;
    const body = new FormData(form);
    controls(true);
    clearFieldErrors(form, errors, duration);
    status.textContent = data.loading;
    try {
      const response = await fetch(form.action, { method: 'POST', headers, body });
      if (response.status === 409) {
        await load(from, data.conflict);
        (list.querySelector('input') || (navigation.offsetWidth ? (!next.disabled ? next : previous) : status)).focus();
        return;
      }
      const result = await response.json();
      if (response.status === 422) {
        controls(false);
        const firstInvalid = showFieldErrors(form, errors, result.errors, duration);
        status.textContent = firstInvalid ? data.validation : result.message || data.error;
        firstInvalid?.focus();
        return;
      }
      if (!response.ok) return status.textContent = result.message || data.error;
      booked = true;
      if (!form.dispatchEvent(new CustomEvent('booking:result', { detail: result, cancelable: true }))) return;
      const url = nextUrl(result);
      if (url) return location.assign(url);
      status.textContent = data.checkEmail;
      for (const field of form.elements) field.disabled = true;
      if (duration) duration.disabled = true;
    } catch {
      status.textContent = data.error;
    } finally {
      if (!booked) controls(false);
    }
  });
}
