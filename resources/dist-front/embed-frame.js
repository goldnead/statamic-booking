const page = document.querySelector('[data-booking-page]');
// The list view is one form; the month calendar wraps its form in a section with the day grid.
const calendar = page.querySelector('[data-booking-calendar]');
const form = page.querySelector('[data-booking-picker], [data-booking-form]');
const confirmation = page.querySelector('[data-booking-confirmation]');
let parentOrigin = '*';
try {
  parentOrigin = new URL(page.dataset.parentOrigin || document.referrer).origin;
} catch {
  // Some parent pages omit their referrer. The messages contain no guest data.
}

// https://html.spec.whatwg.org/multipage/web-messaging.html#posting-messages
function send(message) {
  if (window.parent !== window) window.parent.postMessage({ source: 'statamic-booking', ...message }, parentOrigin);
}

function resize() {
  send({ type: 'resize', height: Math.ceil(page.getBoundingClientRect().height) });
}

// https://www.w3.org/TR/resize-observer/
if ('ResizeObserver' in window) new ResizeObserver(resize).observe(page);
window.addEventListener('load', resize);
resize();

document.addEventListener('keydown', event => {
  if (event.key === 'Escape') send({ type: 'dismiss' });
});

form?.addEventListener('booking:result', event => {
  event.preventDefault();
  const result = event.detail;
  const status = confirmation.querySelector('[role=status]');
  status.textContent = status.dataset[result.check_email ? 'email' : result.status] || status.dataset.booked;
  for (const [selector, url] of [['[data-manage]', result.manage_url], ['[data-checkout]', result.checkout_url]]) {
    if (!url) continue;
    const link = confirmation.querySelector(selector);
    link.href = url;
    link.hidden = false;
  }
  form.hidden = true;
  if (calendar) calendar.hidden = true;
  for (const choice of page.querySelectorAll('[data-duration-form]')) choice.hidden = true;
  confirmation.hidden = false;
  confirmation.focus();
  if (result.status === 'held') return;

  const message = { type: 'booked', status: result.status };
  // Without a known parent origin the message goes to '*': then only the status, never the redirect.
  if (parentOrigin !== '*' && typeof result.redirect_url === 'string') {
    // Relative redirects belong to the booking site, even when the embed is on another site.
    const target = result.redirect_url;
    message.redirect = target.startsWith('/') ? new URL(target, location.origin).href : target;
  }
  send(message);
});
