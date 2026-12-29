const filters = document.querySelector('.reading-filters');
if (filters) {
  const entries = document.querySelectorAll('.reading-list li');
  filters.hidden = false;
  filters.addEventListener('click', event => {
    const selected = event.target.closest('button');
    if (!selected) return;
    for (const button of filters.querySelectorAll('button')) {
      button.setAttribute('aria-pressed', String(button === selected));
    }
    const topic = selected.dataset.topic;
    let count = 0;
    for (const entry of entries) {
      entry.hidden = Boolean(topic) && topic !== entry.dataset.topic;
      if (!entry.hidden) count++;
    }
    document.querySelector('.reading-count').textContent = count === 1 ? '1 article' : count + ' articles';
  });
}

const contents = document.querySelector('.reading-side details');
if (contents && matchMedia('(max-width: 800px)').matches) contents.open = false;
