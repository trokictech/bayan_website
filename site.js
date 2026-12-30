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
