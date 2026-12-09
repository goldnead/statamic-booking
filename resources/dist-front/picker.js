const headers = { Accept: 'application/json' };
for (const form of document.querySelectorAll('[data-booking-picker]')) {
  const data = form.dataset;
  const select = selector => form.querySelector(selector);
  const zone = Intl.DateTimeFormat().resolvedOptions().timeZone || form.elements.timezone.value;
  const format = options => Intl.DateTimeFormat(form.lang, options).format;
  const day = format({ weekday: 'short', day: 'numeric', month: 'short', timeZone: zone });
  const time = format({ hour: 'numeric', minute: '2-digit', timeZone: zone });
  const shortDay = format({ day: 'numeric', month: 'short', timeZone: 'UTC' });
  const [list, dates, status, navigation, submit] = [
    '[data-slot-list]', '[data-day-list]', '[data-status]', '[data-navigation]', '[type=submit]'
  ].map(select);
  const [previous, range, next] = navigation.children;
  const errors = [...form.querySelectorAll('[data-field-error]')];
  const days = +data.days;
  let from = data.first, to = data.last, booked;

  const move = (date, days) => new Date(Date.parse(date) + days * 864e5).toISOString().slice(0, 10);
  const element = (tag, textContent = '') => Object.assign(document.createElement(tag), { textContent });
  function render(starts, blocked, selected) {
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
      input.setAttribute('aria-describedby', errors[0].id);
      option.append(input, element('span', time(date)));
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
    submit.disabled = busy || !list.querySelector('input');
    range.textContent = [from, to].map(Date.parse).map(shortDay).join(' – ');
  }
  async function load(first, message = '') {
    const last = move(first, days - 1);
    controls(true);
    status.textContent = message || data.loading;
    try {
      const response = await fetch(`${data.slots}?from=${first}&to=${last}`, { headers, cache: 'no-store' });
      if (!response.ok) throw 0;
      const { slots, unavailable } = await response.json();
      from = first;
      to = last;
      render(slots.map(({ start }) => start), unavailable);
      status.textContent = unavailable ? data.unavailable : message;
    } catch {
      status.textContent = (message + ' ' + data.error).trim();
    } finally {
      controls(false);
    }
  }

  render(Array.from(list.querySelectorAll('input'), input => input.value), false, list.querySelector(':checked')?.value);
  form.elements.timezone.value = zone;
  select('[data-zone]').textContent = zone;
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
    for (const error of errors) error.hidden = true;
    for (const field of form.querySelectorAll('[aria-invalid]')) field.removeAttribute('aria-invalid');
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
        for (const error of errors) {
          const message = result.errors?.[error.dataset.fieldError]?.[0];
          if (!message) continue;
          error.textContent = message;
          error.hidden = false;
          for (const field of form.querySelectorAll(`[aria-describedby="${error.id}"]`)) field.setAttribute('aria-invalid', 'true');
        }
        const firstInvalid = select('[aria-invalid]');
        status.textContent = firstInvalid ? data.validation : result.message || data.error;
        firstInvalid?.focus();
        return;
      }
      if (!response.ok) return status.textContent = result.message || data.error;
      booked = true;
      if (!form.dispatchEvent(new CustomEvent('booking:result', { detail: result, cancelable: true }))) return;
      const url = result.checkout_url || result.manage_url;
      if (url) return location.assign(url);
      status.textContent = data.checkEmail;
      for (const field of form.elements) field.disabled = true;
    } catch {
      status.textContent = data.error;
    } finally {
      if (!booked) controls(false);
    }
  });
}
