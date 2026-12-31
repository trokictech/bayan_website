const menu = document.querySelector('.menu');
const navigation = document.querySelector('#navigation');
const release = Number(document.currentScript.dataset.release || 0);

/* Pages caches each URL separately. Revalidate an older page once per navigation,
   including a page restored with the browser's Back button. */
window.addEventListener('pageshow', () => {
  try {
    const latest = Number(sessionStorage.getItem('bayan-release'));
    const url = new URL(location.href);
    if (release < latest && !url.searchParams.has('bayan_rev')) {
      url.searchParams.set('bayan_rev', latest);
      location.replace(url);
      return;
    }
    if (release > latest) sessionStorage.setItem('bayan-release', release);
    if (url.searchParams.has('bayan_rev') && release >= latest) {
      url.searchParams.delete('bayan_rev');
      history.replaceState(history.state, '', url);
    }
  } catch {
    /* Navigation also works with browser storage disabled. */
  }
});

function openLinkedDetails() {
  if (!location.hash) return;
  const target = document.getElementById(location.hash.slice(1));
  const details = target?.matches('.offers article') ? target.querySelector('details') : target;
  if (details?.matches('details')) details.open = true;
}

openLinkedDetails();
window.addEventListener('hashchange', openLinkedDetails);

function setMenu(open) {
  menu.setAttribute('aria-expanded', String(open));
  navigation.classList.toggle('open', open);
}

function plainClick(event) {
  return !event.defaultPrevented && event.button === 0 &&
    !event.altKey && !event.ctrlKey && !event.metaKey && !event.shiftKey;
}

const checkout = document.querySelector('#checkout-dialog');
if (checkout?.showModal) {
  const frame = checkout.querySelector('iframe');
  const status = checkout.querySelector('[role="status"]');
  const portal = document.querySelector('.returning-client').origin;
  let timer;

  function openCheckout(link) {
    const call = new URL(link.href).searchParams.get('flow') === 'call';
    frame.title = call ? 'Book a free discovery call' : 'Purchase sessions';
    checkout.setAttribute('aria-label', frame.title);
    status.textContent = call ? 'Loading available times…' : 'Loading sessions…';
    status.hidden = false;
    checkout.showModal();
    frame.src = link.href;
    timer = setTimeout(() => {
      status.textContent = 'We couldn’t load the form. Close this window and try again.';
    }, 20000);
  }

  for (const link of document.querySelectorAll('a[data-checkout]')) {
    link.addEventListener('click', event => {
      if (!plainClick(event)) return;
      event.preventDefault();
      openCheckout(link);
    });
  }
  window.addEventListener('message', event => {
    if (!checkout.open || event.origin !== portal || event.source !== frame.contentWindow) return;
    const data = event.data;
    if (data?.type === 'bayan:close') checkout.close();
    if (data?.type === 'bayan:resize' && Number.isFinite(data.height) && data.height > 0) {
      clearTimeout(timer);
      status.hidden = true;
      checkout.style.height = Math.ceil(data.height) + 'px';
    }
  });
  checkout.querySelector('button').addEventListener('click', () => checkout.close());
  checkout.addEventListener('close', () => {
    clearTimeout(timer);
    frame.removeAttribute('src');
    checkout.style.removeProperty('height');
  });

  /* Old discovery links land on the homepage with this fragment. */
  if (location.hash === '#discovery-call') {
    const call = document.querySelector('#discovery-call [data-checkout]');
    if (call) {
      history.replaceState(history.state, '', location.pathname + location.search);
      openCheckout(call);
    }
  }
}

const guideDialog = document.querySelector('#guide-dialog');
if (guideDialog?.showModal) {
  const signup = document.querySelector('[data-guide-signup]');
  const frame = guideDialog.querySelector('iframe');
  signup.setAttribute('aria-haspopup', 'dialog');
  signup.addEventListener('click', event => {
    if (!plainClick(event)) return;
    event.preventDefault();
    frame.src = signup.href;
    guideDialog.showModal();
  });
  guideDialog.querySelector('button').addEventListener('click', () => guideDialog.close());
  guideDialog.addEventListener('close', () => frame.removeAttribute('src'));
}

menu.addEventListener('click', () => setMenu(!navigation.classList.contains('open')));
matchMedia('(max-width: 900px)').addEventListener('change', () => setMenu(false));
document.addEventListener('click', event => {
  if (!menu.contains(event.target)) setMenu(false);
});
document.addEventListener('keydown', event => {
  if (event.key === 'Escape' && navigation.classList.contains('open')) {
    setMenu(false);
    menu.focus();
  }
});
document.querySelector('.masthead').addEventListener('focusout', event => {
  if (!event.currentTarget.contains(event.relatedTarget)) setMenu(false);
});

const sectionMenu = document.querySelector('.section-nav details');
if (sectionMenu) {
  document.addEventListener('click', event => {
    if (!sectionMenu.contains(event.target) || event.target.closest('a')) sectionMenu.open = false;
  });
  document.addEventListener('keydown', event => {
    if (event.key === 'Escape' && sectionMenu.open) {
      sectionMenu.open = false;
      sectionMenu.querySelector('summary').focus();
    }
  });
  sectionMenu.addEventListener('focusout', event => {
    if (event.relatedTarget && !sectionMenu.contains(event.relatedTarget)) sectionMenu.open = false;
  });
}
