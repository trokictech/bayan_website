function setupTimes(activeDate) {
  for (const form of document.querySelectorAll('.times')) {
    setupCalendar(form, form.classList.contains('move-call') ? undefined : activeDate);
  }
}

function setupCalendar(form, activeDate) {
  const views = form.querySelector('.time-views');
  const [list, calendar] = views.querySelectorAll('button');
  const panel = form.querySelector('.calendar');
  const [previous, next] = panel.querySelectorAll('.month-nav button');
  const months = [...panel.querySelectorAll('.month')];
  const rows = [...form.querySelectorAll('.day')];
  const dates = [...panel.querySelectorAll('button[data-date]')];
  let selected = dates.find(day => day.dataset.date === activeDate) || dates[0];
  let month = selected.closest('.month');

  function showDay(day) {
    const monthly = Boolean(day);
    list.setAttribute('aria-pressed', !monthly);
    calendar.setAttribute('aria-pressed', monthly);
    panel.hidden = !monthly;
    if (monthly) {
      selected.setAttribute('aria-pressed', 'false');
      selected = day;
      selected.setAttribute('aria-pressed', 'true');
      form.dataset.date = selected.dataset.date;
      month.hidden = true;
      month = selected.closest('.month');
      month.hidden = false;
      panel.querySelector('.month-nav strong').textContent = month.dataset.month;
      previous.disabled = month === months[0];
      next.disabled = month === months[months.length - 1];
    } else {
      delete form.dataset.date;
    }
    rows.forEach((row, index) => {
      row.hidden = monthly ? row.dataset.date !== form.dataset.date : index >= 6;
      for (const slot of row.querySelectorAll('input')) {
        slot.disabled = row.hidden;
        if (row.hidden) slot.checked = false;
      }
    });
  }

  views.hidden = false;
  list.addEventListener('click', () => showDay(null));
  calendar.addEventListener('click', () => {
    const checked = form.querySelector('input:checked')?.closest('.day');
    showDay(dates.find(day => day.dataset.date === checked?.dataset.date) || selected);
  });
  previous.addEventListener('click', () => showDay(months[months.indexOf(month) - 1].querySelector('button')));
  next.addEventListener('click', () => showDay(months[months.indexOf(month) + 1].querySelector('button')));
  for (const day of dates) day.addEventListener('click', () => showDay(day));
  showDay(activeDate ? selected : null);
}

setupTimes();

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
    let failure = body.get('action') === 'checkout'
      ? 'Couldn’t load the review. No payment was made. Please try again.'
      : 'Couldn’t confirm the update. Refresh My sessions to check your balance before trying again.';
    try {
      /* The hidden field named "action" shadows form.action. */
      const response = await fetch(form.getAttribute('action'), { method: 'POST', body, signal: AbortSignal.timeout?.(20000) });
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
        const updatedTrigger = page.querySelector('.session-heading a');
        trigger.textContent = updatedTrigger.textContent;
        trigger.className = updatedTrigger.className;
        const activeDate = document.querySelector('.times:not(.move-call)')?.dataset.date;
        const selected = document.querySelector('.times:not(.move-call) input:checked');
        if (selected) {
          const match = page.querySelector('.times:not(.move-call) input[value="' + selected.value + '"]');
          if (match) match.checked = true;
        }
        for (const selector of ['.session-balance', '.records', '.sessions > section']) {
          document.querySelector(selector).replaceWith(page.querySelector(selector));
        }
        setupTimes(activeDate);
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
