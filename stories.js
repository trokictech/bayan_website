for (const section of document.querySelectorAll('[data-stories]')) {
  const track = section.querySelector('.stories');
  const playback = section.querySelector('.story-playback');
  const previous = section.querySelector('.story-previous');
  const next = section.querySelector('.story-next');
  const reader = section.querySelector('#story-reader');
  if (!reader?.showModal) continue;
  const body = reader.querySelector('.story-body');
  const position = reader.querySelector('#story-position');
  const narrow = matchMedia('(max-width: 800px)');
  const motion = matchMedia('(prefers-reduced-motion: reduce)');
  const first = Array.from(track.children).find(card => card.dataset.story === section.dataset.stories);
  if (first) while (track.firstElementChild !== first) track.append(track.firstElementChild);
  const stories = Array.from(track.children);

  let current = 0;
  let opener;
  let paused = motion.matches;
  let hovering = false;
  let focused = false;
  let visible = !('IntersectionObserver' in window);
  let moving = false;
  let touch;
  let timer;

  function schedule() {
    clearTimeout(timer);
    const rotate = visible && !document.hidden && !paused && !reader.open && !hovering && !focused && !moving;
    playback.classList.toggle('paused', paused);
    playback.ariaLabel = paused ? 'Start automatic rotation' : 'Pause automatic rotation';
    previous.hidden = next.hidden = !narrow.matches;
    track.setAttribute('aria-live', rotate ? 'off' : 'polite');
    if (rotate) timer = setTimeout(() => shift(1), 8000);
  }

  function updateCards() {
    Array.from(track.children).forEach((card, i) => {
      card.inert = i >= (narrow.matches ? 1 : 3);
    });
    schedule();
  }

  function shift(direction, keepFocus = false) {
    if (moving || reader.open) return;
    moving = true;
    clearTimeout(timer);
    const forward = direction > 0;
    const outgoing = forward ? track.firstElementChild : track.lastElementChild;
    // Fill the wrapping edge only while all three stories are sliding together.
    let edge;
    if (!narrow.matches && track.children.length === 3 && !motion.matches) {
      edge = outgoing.cloneNode(true);
      edge.inert = true;
      track.append(edge);
    }
    if (!forward) track.prepend(outgoing);
    function finish() {
      if (forward) track.append(outgoing);
      edge?.remove();
      moving = false;
      updateCards();
      if (keepFocus) track.querySelector('.story-toggle').focus({ preventScroll: true });
    }
    if (motion.matches || !track.animate) return finish();
    const step = -track.firstElementChild.getBoundingClientRect().width;
    const animation = track.animate([
      { transform: 'translateX(0)' },
      { transform: 'translateX(' + step + 'px)' }
    ], { duration: 560, easing: 'ease-in-out', direction: forward ? 'normal' : 'reverse' });
    animation.onfinish = animation.oncancel = finish;
  }

  function showStory(index) {
    current = (index + stories.length) % stories.length;
    const card = stories[current];
    position.textContent = 'Client story ' + (current + 1) + ' of ' + stories.length;
    body.querySelector('blockquote').textContent = card.querySelector('.story-full').textContent;
    body.querySelector('figcaption').replaceWith(card.querySelector('figcaption').cloneNode(true));
    if (!reader.open) reader.showModal();
    body.scrollTop = 0;
  }

  stories.forEach((card, index) => {
    const toggle = card.querySelector('.story-toggle');
    toggle.hidden = false;
    toggle.addEventListener('click', () => {
      opener = card;
      reader.classList.toggle('with-gutter', window.innerWidth > document.documentElement.clientWidth);
      showStory(index);
      schedule();
    });
  });
  reader.querySelector('.story-close').addEventListener('click', () => reader.close());
  reader.querySelector('.reader-previous').addEventListener('click', () => showStory(current - 1));
  reader.querySelector('.reader-next').addEventListener('click', () => showStory(current + 1));
  reader.addEventListener('click', event => {
    if (event.target === reader) reader.close();
  });
  reader.addEventListener('close', () => {
    // Keep the original button reachable if the viewport narrowed while reading.
    if (narrow.matches) while (track.firstElementChild !== opener) track.append(track.firstElementChild);
    updateCards();
    opener.querySelector('.story-toggle').focus({ preventScroll: true });
  });

  previous.addEventListener('click', () => shift(-1));
  next.addEventListener('click', () => shift(1));
  section.addEventListener('keydown', event => {
    if (event.altKey || event.metaKey || event.ctrlKey || event.shiftKey) return;
    if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') return;
    event.preventDefault();
    const right = event.key === 'ArrowRight';
    if (reader.open) {
      showStory(current + (right ? 1 : -1));
      return;
    }
    if (!narrow.matches && event.target.closest('figure')) {
      const card = event.target.closest('figure');
      const adjacent = right ? card.nextElementSibling || track.firstElementChild : card.previousElementSibling || track.lastElementChild;
      adjacent.querySelector('.story-toggle').focus();
      return;
    }
    shift(right ? 1 : -1, !!event.target.closest('figure'));
  });
  track.addEventListener('touchstart', event => {
    touch = event.touches.length === 1 ? event.touches[0] : null;
    clearTimeout(timer);
  }, { passive: true });
  track.addEventListener('touchend', event => {
    if (!touch) return schedule();
    const dx = event.changedTouches[0].clientX - touch.clientX;
    const dy = event.changedTouches[0].clientY - touch.clientY;
    if (Math.abs(dx) > Math.max(45, Math.abs(dy) * 1.5)) shift(dx < 0 ? 1 : -1);
    touch = null;
    schedule();
  });
  track.addEventListener('touchcancel', () => { touch = null; schedule(); });

  playback.addEventListener('click', () => {
    paused = !paused;
    hovering = focused = false;
    schedule();
  });
  section.addEventListener('pointerenter', event => { hovering = event.pointerType === 'mouse'; schedule(); });
  section.addEventListener('pointerleave', () => { hovering = false; schedule(); });
  section.addEventListener('focusin', event => { focused = event.target.matches(':focus-visible'); schedule(); });
  section.addEventListener('focusout', () => { focused = false; schedule(); });
  document.addEventListener('visibilitychange', schedule);
  motion.addEventListener('change', () => { paused = motion.matches; schedule(); });
  narrow.addEventListener('change', updateCards);
  if ('IntersectionObserver' in window) {
    const observer = new IntersectionObserver(([entry]) => {
      visible = entry.isIntersecting;
      schedule();
    });
    observer.observe(track);
  }
  section.classList.add('cycling');
  playback.hidden = false;
  updateCards();
}
