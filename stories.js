const storyReader = document.querySelector('#story-reader');
if (storyReader && typeof storyReader.showModal === 'function') {
  const body = storyReader.querySelector('.story-body');
  const stories = Array.from(body.querySelectorAll('figure'));
  const position = storyReader.querySelector('#story-position');
  let current = 0;

  function showStory(index) {
    current = (index + stories.length) % stories.length;
    stories.forEach((story, i) => { story.hidden = i !== current; });
    position.textContent = 'Client story ' + (current + 1) + ' of ' + stories.length;
    storyReader.setAttribute('aria-describedby', stories[current].id);
    body.scrollTop = 0;
  }

  for (const link of document.querySelectorAll('.story-link')) {
    const index = stories.findIndex(story => story.id === 'story-' + link.hash.slice(1));
    if (index < 0) continue;
    link.setAttribute('aria-haspopup', 'dialog');
    link.addEventListener('click', event => {
      if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || event.button !== 0) return;
      showStory(index);
      storyReader.showModal();
      event.preventDefault();
    });
  }

  storyReader.querySelector('.story-close').addEventListener('click', () => storyReader.close());
  storyReader.querySelector('.story-previous').addEventListener('click', () => showStory(current - 1));
  storyReader.querySelector('.story-next').addEventListener('click', () => showStory(current + 1));
  storyReader.addEventListener('click', event => {
    if (event.target === storyReader) storyReader.close();
  });
  storyReader.addEventListener('keydown', event => {
    if (event.altKey || event.metaKey || event.ctrlKey || event.shiftKey) return;
    if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') return;
    event.preventDefault();
    showStory(current + (event.key === 'ArrowLeft' ? -1 : 1));
  });
}
