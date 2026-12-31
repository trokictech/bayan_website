/* The parent only needs the form height and the close signal. */
const embedded = window.parent !== window;
const site = 'https://bayan.trokic.tech';
const resize = new ResizeObserver(([entry]) => {
  if (embedded) parent.postMessage({ type: 'bayan:resize', height: entry.target.offsetHeight }, site);
});

function setupStep() {
  const panel = document.querySelector('main');
  resize.disconnect();
  resize.observe(panel);
  const form = panel.querySelector('.times');
  if (!form) return;

  const picker = form.querySelector('#pick-time');
  const contact = form.querySelector('#contact');
  const summary = form.querySelector('#selected');
  const proceed = form.querySelector('#continue');
  contact.hidden = true;
  proceed.hidden = false;
  summary.hidden = false;
  for (const input of contact.querySelectorAll('input')) input.disabled = true;

  proceed.addEventListener('click', event => {
    event.preventDefault();
    const selected = picker.querySelector('input:checked');
    if (!selected) {
      form.reportValidity();
      return;
    }
    summary.querySelector('strong').textContent = selected.getAttribute('aria-label');
    picker.hidden = true;
    proceed.disabled = true;
    contact.hidden = false;
    for (const input of contact.querySelectorAll('input')) input.disabled = false;
    contact.querySelector('input').focus({ preventScroll: true });
    window.scrollTo(0, 0);
  });
  summary.querySelector('button').addEventListener('click', () => {
    picker.hidden = false;
    proceed.disabled = false;
    contact.hidden = true;
    for (const input of contact.querySelectorAll('input')) input.disabled = true;
    picker.querySelector('input:checked').focus();
  });
}

setupStep();

if (embedded) {
  const close = () => parent.postMessage({ type: 'bayan:close' }, site);
  document.addEventListener('keydown', event => {
    if (event.key === 'Escape') close();
  });
  document.addEventListener('click', event => {
    const link = event.target.closest('a');
    if (!link || link.target || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
    event.preventDefault();
    if (link.hasAttribute('data-done')) close();
    else loadStep(link.href);
  });

  /* Keep form steps out of the main page's browser history. Only the explicit
     dashboard button opens a top-level portal session. */
  document.addEventListener('submit', event => {
    const form = event.target;
    if (form.target === '_top') return;
    event.preventDefault();
    if (form.matches('.times') && form.querySelector('#contact').hidden) {
      form.querySelector('#continue').click();
      return;
    }
    const url = new URL(form.getAttribute('action'), location.href);
    const body = new FormData(form);
    if (form.method === 'get') {
      url.search = new URLSearchParams(body);
      loadStep(url);
    } else {
      loadStep(url, body);
    }
  });
}

async function loadStep(url, body) {
  const panel = document.querySelector('main');
  if (panel.hasAttribute('aria-busy')) return;
  panel.setAttribute('aria-busy', 'true');
  try {
    const response = await fetch(url, {
      method: body ? 'POST' : 'GET', body, credentials: 'omit', signal: AbortSignal.timeout?.(20000)
    });
    if (!response.ok && response.status !== 422) throw new Error();
    const page = new DOMParser().parseFromString(await response.text(), 'text/html');
    const next = page.querySelector('main[data-checkout-screen]');
    if (!next) throw new Error();
    panel.replaceWith(next);
    if (next.querySelector('.times')) setupTimes();
    setupStep();
    const title = next.querySelector('[role="alert"], h1, .eyebrow');
    title.tabIndex = -1;
    title.focus({ preventScroll: true });
    window.scrollTo(0, 0);
  } catch {
    panel.querySelector('[role="alert"]')?.remove();
    const warning = document.createElement('p');
    warning.className = 'notice';
    warning.setAttribute('role', 'alert');
    warning.textContent = body?.get('action') === 'simulate_payment'
      ? 'We couldn’t confirm this purchase. Check My sessions before trying again.'
      : 'We couldn’t load this step. Check your connection and try again.';
    panel.querySelector('.eyebrow').after(warning);
    window.scrollTo(0, 0);
  } finally {
    panel.removeAttribute('aria-busy');
  }
}
