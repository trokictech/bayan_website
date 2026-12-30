const purchase = document.querySelector('#add-sessions');

if (purchase?.showModal) {
  const alert = purchase.querySelector('[role="alert"]');
  const recovery = document.querySelector('#recovery');
  const busy = () => purchase.getAttribute('aria-busy') === 'true';

  function openPurchase() {
    if (recovery) alert.before(recovery);
    purchase.showModal();
    purchase.querySelector('#purchase-title').focus();
  }

  document.addEventListener('click', event => {
    if (!event.target.closest('a[href="#add-sessions"]')) return;
    event.preventDefault();
    openPurchase();
  });
  purchase.querySelector('.close-purchase').addEventListener('click', event => {
    event.preventDefault();
    if (!busy()) purchase.close();
  });
  purchase.addEventListener('cancel', event => {
    if (busy()) event.preventDefault();
  });
  purchase.addEventListener('close', () => {
    if (recovery) document.querySelector('#my-sessions').before(recovery);
  });

  /* Pricing links and sign-in can start on the review step. */
  if (purchase.open || location.hash === '#add-sessions') {
    purchase.removeAttribute('open');
    history.replaceState(history.state, '', '/');
    openPurchase();
  }

  /* Use the same server-rendered checkout for both steps, leaving the calendar in place. */
  purchase.addEventListener('submit', async event => {
    event.preventDefault();
    if (busy()) return;
    const form = event.target;
    const body = new FormData(form);
    purchase.setAttribute('aria-busy', 'true');
    alert.hidden = true;
    let failure = 'Couldn’t confirm the update. Refresh My sessions to check your balance before trying again.';
    try {
      const response = await fetch(form.action, { method: 'POST', body, signal: AbortSignal.timeout?.(20000) });
      const page = new DOMParser().parseFromString(await response.text(), 'text/html');
      const next = page.querySelector('#add-sessions');
      if (!next) {
        if (response.status === 403 || page.querySelector('input[name="password"]')) {
          failure = 'Your session has expired. Please sign in again.';
        }
        throw new Error();
      }
      purchase.querySelector('section').replaceWith(next.querySelector('section'));
      if (next.open) {
        purchase.querySelector('#purchase-title').focus();
        alert.textContent = next.querySelector('[role="alert"]').textContent;
        alert.hidden = !alert.textContent;
        return;
      }

      const notice = page.querySelector('main > [role="status"]');
      document.querySelector('main > p.notice')?.remove();
      if (notice) document.querySelector('#my-sessions').before(notice);
      if (body.get('action') === 'simulate_payment') {
        const trigger = document.querySelector('.session-heading a');
        trigger.textContent = page.querySelector('.session-heading a').textContent;
        const selected = document.querySelector('.times input:checked');
        if (selected) {
          const match = page.querySelector('.times input[value="' + selected.value + '"]');
          if (match) match.checked = true;
        }
        for (const selector of ['.session-balance', '#purchases', '.sessions > section']) {
          document.querySelector(selector).replaceWith(page.querySelector(selector));
        }
      }
      purchase.close();
    } catch {
      alert.textContent = failure;
      alert.hidden = false;
    } finally {
      purchase.removeAttribute('aria-busy');
    }
  });
}
