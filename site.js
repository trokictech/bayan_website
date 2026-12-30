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

/* Hostinger blocks framing checkout. Keep the original page and its scroll position. */
for (const link of document.querySelectorAll('a[data-checkout]')) {
  link.addEventListener('click', event => {
    if (!plainClick(event)) return;
    const width = Math.min(1200, screen.availWidth);
    const height = Math.min(940, screen.availHeight);
    const left = Math.round(window.screenX + (window.outerWidth - width) / 2);
    const top = Math.max(0, Math.round(window.screenY + (window.outerHeight - height) / 2));
    const checkout = window.open('', '_blank', `popup,width=${width},height=${height},left=${left},top=${top},resizable,scrollbars`);
    if (!checkout) return;
    checkout.opener = null;
    checkout.location.replace(link.href);
    event.preventDefault();
  });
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
