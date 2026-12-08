const headers = { Accept: 'application/json' };

for (const form of document.querySelectorAll('[data-booking-picker]')) {
  const data = form.dataset;
  const zone = Intl.DateTimeFormat().resolvedOptions().timeZone || form.elements.timezone.value;
  const format = options => new Intl.DateTimeFormat(form.lang, options).format;
  const day = format({ weekday: 'short', day: 'numeric', month: 'short', timeZone: zone });
  const time = format({ hour: 'numeric', minute: '2-digit', timeZoneName: 'short', timeZone: zone });
  const calendar = format({ dateStyle: 'medium', timeZone: 'UTC' });
  const list = form.querySelector('[data-slot-list]');
  const dates = form.querySelector('[data-day-list]');
  const status = form.querySelector('[data-status]');
  const navigation = form.querySelector('[data-navigation]');
  const [previous, range, next] = navigation.children;
  const submit = form.querySelector('[type=submit]');
  const errors = [...form.querySelectorAll('[data-field-error]')];
  const days = +data.days;
  let from = data.first;
  let to = data.last;

  function move(date, offset) {
    return new Date(Date.parse(date) + offset * 86400000).toISOString().slice(0, 10);
  }

  function element(tag, text) {
    const node = document.createElement(tag);
    node.textContent = text;
    return node;
  }

  function render(starts, selected) {
    const groups = new Map();
    for (const start of starts) {
      const date = Date.parse(start);
      const label = day(date);
      if (!groups.has(label)) {
        const group = document.createElement('fieldset');
        const grid = document.createElement('div');
        grid.className = 'booking-picker__times';
        group.append(element('legend', label), grid);
        groups.set(label, { group, grid });
      }
      const option = document.createElement('label');
      const input = document.createElement('input');
      input.type = 'radio';
      input.name = 'start';
      input.value = start;
      input.required = true;
      input.checked = start === selected;
      input.setAttribute('aria-describedby', errors[0].id);
      option.append(input, element('span', time(date)));
      groups.get(label).grid.append(option);
    }
    const buttons = [];
    function show(button, group) {
      buttons.forEach(day => day.setAttribute('aria-pressed', String(day === button)));
      list.replaceChildren(group);
    }

    for (const [label, { group }] of groups) {
      const button = element('button', label);
      button.setAttribute('aria-pressed', 'false');
      button.type = 'button';
      button.onclick = () => show(button, group);
      buttons.push(button);
      if (group.querySelector(':checked') || buttons.length === 1) show(button, group);
    }
    dates.replaceChildren(...buttons);
    dates.hidden = !buttons.length;
    if (!buttons.length) list.replaceChildren(element('p', from === data.first ? data.empty : data.emptyPage));
  }

  function controls(busy) {
    previous.disabled = busy || from <= data.first;
    next.disabled = busy || to >= data.limit;
    submit.disabled = busy || !list.querySelector('input');
    range.textContent = `${calendar(Date.parse(from))} – ${calendar(Date.parse(to))}`;
  }

  async function load(first, message = '') {
    const last = move(first, days - 1);
    const url = data.slots + '?from=' + first + '&to=' + last;
    controls(true);
    status.textContent = message || data.loading;
    try {
      const response = await fetch(url, { headers, cache: 'no-store' });
      if (!response.ok) throw new Error();
      const { slots } = await response.json();
      from = first;
      to = last;
      render(slots.map(({ start }) => start));
      status.textContent = message;
    } catch {
      status.textContent = (message + ' ' + data.error).trim();
    } finally {
      controls(false);
    }
  }

  const initial = [...list.querySelectorAll('[name=start]')];
  render(initial.map(input => input.value), list.querySelector(':checked')?.value);
  form.elements.timezone.value = zone;
  form.querySelector('[data-zone]').textContent = zone;
  navigation.hidden = false;
  controls(false);

  for (const [button, step] of [[previous, -days], [next, days]]) {
    button.addEventListener('click', async () => {
      await load(move(from, step));
      (button.disabled ? (step < 0 ? next : previous) : button).focus();
    });
  }

  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    if (submit.disabled) return;
    const body = new FormData(form);
    controls(true);
    for (const error of errors) error.hidden = true;
    form.querySelectorAll('[aria-invalid]').forEach(field => field.removeAttribute('aria-invalid'));
    status.textContent = data.loading;

    try {
      const response = await fetch(form.action, { method: 'POST', headers, body });
      if (response.status === 409) {
        await load(from, data.conflict);
        (list.querySelector('input') || (!next.disabled ? next : previous)).focus();
        return;
      }

      const result = await response.json();
      if (response.status === 422) {
        let firstInvalid;
        for (const error of errors) {
          const message = result.errors?.[error.dataset.fieldError]?.[0];
          if (!message) continue;
          error.textContent = message;
          error.hidden = false;
          for (const field of form.querySelectorAll('[aria-describedby="' + error.id + '"]')) {
            field.setAttribute('aria-invalid', 'true');
            firstInvalid ??= field;
          }
        }
        status.textContent = firstInvalid ? data.validation : result.message || data.error;
        firstInvalid?.focus();
        return;
      }

      const url = result.checkout_url || result.manage_url;
      if (!response.ok || !url) throw new Error();
      location.assign(url);
    } catch {
      status.textContent = data.error;
    } finally {
      controls(false);
    }
  });
}
