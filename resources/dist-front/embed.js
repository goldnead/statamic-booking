(() => {
  const script = document.currentScript;
  const addonOrigin = new URL(script.src).origin;
  const labels = /* localized labels */ {};
  const language = document.documentElement.lang.toLowerCase().split('-')[0];
  const { title, close } = labels[language] || labels.en;
  const defaultHeight = 640;
  const maxHeight = 10000;
  const frames = new Map();
  let activePopup;

  function setHeight(frame, height) {
    if (Number.isFinite(height) && height > 0 && height <= maxHeight) {
      frame.style.height = `${Math.ceil(height)}px`;
    }
  }

  function createFrame({ type, host = addonOrigin, height = defaultHeight, accent, text, bg, lang, view }, lazy) {
    if (typeof type !== 'string' || !type.trim()) throw new TypeError('An event type is required.');
    const url = new URL(host, addonOrigin);
    if (!['http:', 'https:'].includes(url.protocol)) throw new TypeError('Use an HTTP(S) booking origin.');
    const frame = document.createElement('iframe');
    const source = new URL(`/!/statamic-booking/native/embed/${encodeURIComponent(type)}`, url.origin);
    if (location.origin !== 'null') source.searchParams.set('parent', location.origin);
    // Without `lang` the page speaks the language of the event type; the server accepts only languages it ships.
    for (const [name, value] of Object.entries({ accent, text, bg, lang })) {
      if (value) source.searchParams.set(name, value);
    }
    // `calendar` (the month view) is the default; the server turns any unknown value into it.
    if (view) source.searchParams.set('view', view);
    frame.src = source.href;
    frame.title = title;
    if (lazy) frame.loading = 'lazy';
    Object.assign(frame.style, { display: 'block', width: '100%', border: '0' });
    setHeight(frame, defaultHeight);
    setHeight(frame, height);
    return frame;
  }

  // Only http(s) targets reach the host page: javascript: and data: URLs are dropped.
  function safeRedirect(value) {
    if (typeof value !== 'string') return undefined;
    try {
      const url = new URL(value, location.href);
      return ['http:', 'https:'].includes(url.protocol) ? value : undefined;
    } catch {
      return undefined;
    }
  }

  // https://html.spec.whatwg.org/multipage/web-messaging.html#security
  window.addEventListener('message', event => {
    for (const [frame, options] of frames) {
      if (!frame.isConnected) {
        frames.delete(frame);
        continue;
      }
      if (event.source !== frame.contentWindow || event.origin !== options.origin) continue;
      const message = event.data;
      if (message?.source !== 'statamic-booking') return;
      if (message.type === 'resize') setHeight(frame, message.height);
      if (message.type === 'dismiss') options.dialog?.close();
      if (message.type === 'booked' && ['booked', 'requested'].includes(message.status)) {
        const detail = { status: message.status };
        const redirect = safeRedirect(message.redirect);
        if (redirect) detail.redirect = redirect;
        frame.dispatchEvent(new CustomEvent('statamic-booking:booked', { bubbles: true, detail }));
        if (options.closeOnBooked) options.dialog?.close();
      }
      return;
    }
  });

  function inline(target, options) {
    const container = typeof target === 'string' ? document.querySelector(target) : target;
    if (!container) throw new TypeError('The booking embed target was not found.');
    const frame = createFrame(options, true);
    frames.set(frame, { origin: new URL(frame.src).origin });
    container.append(frame);
    return frame;
  }

  // https://html.spec.whatwg.org/multipage/interactive-elements.html#the-dialog-element
  function popup(options) {
    if (activePopup) return activePopup;
    const opener = document.activeElement;
    const dialog = document.createElement('dialog');
    const button = document.createElement('button');
    const frame = createFrame(options, false);
    const root = document.documentElement;
    const overflow = root.style.overflow;

    dialog.setAttribute('role', 'dialog');
    dialog.setAttribute('aria-modal', 'true');
    dialog.setAttribute('aria-label', title);
    Object.assign(dialog.style, {
      width: 'min(42rem, calc(100% - 2rem))', maxHeight: 'calc(100dvh - 2rem)',
      border: '0', borderRadius: '.75rem', padding: '0', overflow: 'auto'
    });
    Object.assign(frame.style, { maxHeight: 'calc(100dvh - 5.5rem)' });
    button.type = 'button';
    button.textContent = close;
    Object.assign(button.style, { display: 'block', margin: '.5rem .75rem .5rem auto', font: 'inherit' });
    button.addEventListener('click', () => dialog.close());
    dialog.addEventListener('click', event => {
      if (event.target !== dialog) return;
      const rect = dialog.getBoundingClientRect();
      if (event.clientX < rect.left || event.clientX > rect.right || event.clientY < rect.top || event.clientY > rect.bottom) dialog.close();
    });
    dialog.addEventListener('close', () => {
      frames.delete(frame);
      activePopup = undefined;
      dialog.remove();
      root.style.overflow = overflow;
      opener?.focus();
    });

    frames.set(frame, { origin: new URL(frame.src).origin, dialog, closeOnBooked: options.closeOnBooked === true });
    dialog.append(button, frame);
    document.body.append(dialog);
    root.style.overflow = 'hidden';
    dialog.showModal();
    button.focus();
    activePopup = dialog;
    return dialog;
  }

  window.StatamicBookingEmbed = { inline, popup };

  function mount() {
    const options = ({ dataset }) => ({
      host: dataset.host, accent: dataset.accent, text: dataset.text, bg: dataset.bg, lang: dataset.lang, view: dataset.view,
      height: Number(dataset.height), closeOnBooked: dataset.closeOnBooked === 'true'
    });
    for (const target of document.querySelectorAll('[data-statamic-booking]')) {
      inline(target, { ...options(target), type: target.dataset.statamicBooking });
    }
    for (const trigger of document.querySelectorAll('[data-statamic-booking-popup]')) {
      trigger.addEventListener('click', event => {
        event.preventDefault();
        popup({ ...options(trigger), type: trigger.dataset.statamicBookingPopup });
      });
    }
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', mount, { once: true });
  else mount();
})();
