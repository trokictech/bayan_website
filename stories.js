for (const section of document.querySelectorAll('[data-stories]')) {
  const stories = section.querySelector('.stories');
  const slides = Array.from(stories.querySelectorAll('figure'));
  const dots = section.querySelectorAll('.story-dot');
  const toggle = section.querySelector('.story-toggle');
  const playback = section.querySelector('.story-playback');
  const motion = matchMedia('(prefers-reduced-motion: reduce)');
  let current = Math.max(0, slides.findIndex(slide => slide.dataset.story === section.dataset.stories));
  let paused = motion.matches;
  let expanded = false;
  let hovering = false;
  let focused = false;
  let visible = !('IntersectionObserver' in window);
  let timer;

  function schedule() {
    clearTimeout(timer);
    const rotate = visible && !document.hidden && !paused && !expanded && !hovering && !focused;
    stories.setAttribute('aria-live', rotate ? 'off' : 'polite');
    playback.disabled = expanded;
    playback.classList.toggle('paused', paused || expanded);
    playback.setAttribute('aria-label', paused || expanded ? 'Start automatic rotation' : 'Pause automatic rotation');
    if (rotate) timer = setTimeout(() => show(current + 1), 8000);
  }

  function show(index, full = false) {
    const wasExpanded = expanded;
    expanded = full;
    current = (index + slides.length) % slides.length;
    slides.forEach((slide, i) => {
      slide.setAttribute('aria-hidden', String(i !== current));
      slide.classList.toggle('expanded', expanded && i === current);
      dots[i].setAttribute('aria-current', String(i === current));
    });
    toggle.setAttribute('aria-expanded', String(expanded));
    toggle.querySelector('span').textContent = expanded ? 'Show less' : 'Read full story';
    schedule();
    if ((expanded || wasExpanded) && stories.getBoundingClientRect().top < 64) {
      stories.scrollIntoView({ block: 'start' });
    }
  }

  toggle.addEventListener('click', () => show(current, !expanded));
  section.querySelector('.story-previous').addEventListener('click', () => show(current - 1));
  section.querySelector('.story-next').addEventListener('click', () => show(current + 1));
  dots.forEach((dot, i) => dot.addEventListener('click', () => show(i)));
  section.addEventListener('keydown', event => {
    if (event.altKey || event.metaKey || event.ctrlKey || event.shiftKey) return;
    if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') return;
    event.preventDefault();
    show(current + (event.key === 'ArrowLeft' ? -1 : 1));
  });

  playback.addEventListener('click', () => {
    paused = !paused;
    // Explicit playback also works while the button has focus or the pointer is over it.
    hovering = focused = false;
    schedule();
  });
  section.addEventListener('pointerenter', event => {
    hovering = event.pointerType === 'mouse';
    schedule();
  });
  section.addEventListener('pointerleave', () => { hovering = false; schedule(); });
  section.addEventListener('focusin', event => { focused = event.target.matches(':focus-visible'); schedule(); });
  section.addEventListener('focusout', () => { focused = false; schedule(); });
  document.addEventListener('visibilitychange', schedule);
  motion.addEventListener('change', () => { paused = motion.matches; schedule(); });
  if ('IntersectionObserver' in window) {
    const observer = new IntersectionObserver(([entry]) => {
      visible = entry.isIntersecting;
      schedule();
    });
    observer.observe(stories);
  }

  show(current);
  section.querySelector('.story-actions').hidden = false;
}
