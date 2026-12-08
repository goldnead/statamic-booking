const accept = { Accept: 'application/json' };

for (const form of document.querySelectorAll('[data-booking-picker]')) {
  const { dataset } = form;
  const zone = Intl.DateTimeFormat().resolvedOptions().timeZone || form.elements.timezone.value;
  const format = (options) => new Intl.DateTimeFormat(form.lang, options);
  const day = format({ dateStyle: 'long', timeZone: zone });
  const time = format({ hour: 'numeric', minute: '2-digit', timeZoneName: 'short', timeZone: zone });
  const calendar = format({ dateStyle: 'medium', timeZone: 'UTC' });
  const list = form.querySelector('[data-slot-list]');
  const status = form.querySelector('[data-status]');
  const previous = form.querySelector('[data-previous]');
  const next = form.querySelector('[data-next]');
  const range = form.querySelector('[data-range]');
  const submit = form.querySelector('[type=submit]');
  const errors = [...form.querySelectorAll('[data-field-error]')];
  const days = Number(dataset.days);
  let from = dataset.first;
  let to = dataset.last;
  let booked = false;

  function move(date, offset) {
    const utc = new Date(date + 'T00:00:00Z');
    utc.setUTCDate(utc.getUTCDate() + offset);
    return utc.toISOString().slice(0, 10);
  }

  function element(tag, text) {
    const node = document.createElement(tag);
    node.textContent = text;
    return node;
  }

  function render(starts, selected) {
    const groups = new Map();
    for (const start of starts) {
      const date = new Date(start);
      const label = day.format(date);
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
      option.append(input, element('span', time.format(date)));
      groups.get(label).grid.append(option);
    }
    list.replaceChildren(...(groups.size
      ? [...groups.values()].map(({ group }) => group)
      : [element('p', from === dataset.first ? dataset.empty : dataset.emptyPage)]));
  }

  function controls(busy) {
    previous.disabled = busy || booked || from <= dataset.first;
    next.disabled = busy || booked || to >= dataset.limit;
    submit.disabled = busy || booked || !list.querySelector('input');
    range.textContent = calendar.format(new Date(from)) + ' – ' + calendar.format(new Date(to));
  }

  async function load(first, message = '') {
    const last = move(first, days - 1);
    const url = new URL(dataset.slots);
    url.searchParams.set('from', first);
    url.searchParams.set('to', last);
    controls(true);
    status.textContent = message || dataset.loading;
    try {
      const response = await fetch(url, { headers: accept, cache: 'no-store' });
      if (!response.ok) throw new Error();
      const { slots } = await response.json();
      from = first;
      to = last;
      render(slots.map(({ start }) => start));
      status.textContent = message;
    } catch {
      status.textContent = [message, dataset.error].filter(Boolean).join(' ');
    } finally {
      controls(false);
    }
  }

  const initial = [...list.querySelectorAll('input[name=start]')];
  render(initial.map(({ value }) => value), initial.find(({ checked }) => checked)?.value);
  form.elements.timezone.value = zone;
  form.querySelector('[data-zone]').textContent = zone;
  form.querySelector('[data-navigation]').hidden = false;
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
    for (const error of errors) {
      error.hidden = true;
    }
    for (const field of form.querySelectorAll('[aria-invalid]')) {
      field.removeAttribute('aria-invalid');
    }
    status.textContent = dataset.loading;

    try {
      const response = await fetch(form.action, { method: 'POST', headers: accept, body });
      if (response.status === 409) {
        await load(from, dataset.conflict);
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
        status.textContent = firstInvalid ? dataset.validation : result.message || dataset.error;
        firstInvalid?.focus();
        return;
      }

      if (!response.ok) throw new Error();
      if (!(result.checkout_url || result.manage_url)) {
        // Coaching: the manage link goes by mail only. Keep the form closed.
        status.textContent = dataset.checkEmail;
        booked = true;
        for (const field of form.elements) field.disabled = true;
        return;
      }
      window.location.assign(result.checkout_url || result.manage_url);
    } catch {
      status.textContent = dataset.error;
    } finally {
      controls(false);
    }
  });
}
