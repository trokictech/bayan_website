(() => {
  const practice = document.querySelector('#reflection');
  const topics = practice.querySelector('fieldset');
  const prompt = practice.querySelector('.reflection-prompt');
  const controls = practice.querySelector('.reflection-controls');
  const previous = controls.querySelector('.previous');
  const next = controls.querySelector('.next');
  const ending = practice.querySelector('.reflection-end');
  const save = ending.querySelector('.save');
  const reading = ending.querySelector('a');
  const headings = JSON.parse(practice.dataset.headings);
  const reflections = JSON.parse(practice.dataset.reflections);
  let step = 0;

  function current() {
    return reflections[topics.querySelector(':checked').value];
  }

  function showStep(index) {
    step = index;
    const reflection = current();
    prompt.querySelector('h3').textContent = headings[step];
    prompt.querySelector('p').textContent = reflection.prompts[step];
    previous.disabled = step === 0;
    next.disabled = step === headings.length - 1;
    controls.querySelectorAll('span').forEach((dot, i) => dot.toggleAttribute('data-current', i === step));
    ending.hidden = !next.disabled;
    reading.href = reflection.link;
    reading.textContent = reflection.label;
  }

  topics.addEventListener('change', () => showStep(0));
  previous.addEventListener('click', () => {
    showStep(step - 1);
    if (previous.disabled) next.focus({ preventScroll: true });
  });
  next.addEventListener('click', () => {
    showStep(step + 1);
    if (next.disabled) save.focus({ preventScroll: true });
  });
  function followTopic() {
    const match = Array.from(topics.elements).find(input => location.hash === '#reflection-' + input.value);
    if (!match) return;
    match.checked = true;
    showStep(0);
  }

  showStep(0);
  followTopic();
  window.addEventListener('hashchange', followTopic);
  topics.hidden = controls.hidden = practice.querySelector('.note').hidden = false;

  // Render all three prompts locally so a visitor can take the reflection away.
  async function makeCard(reflection) {
    const art = practice.querySelector('.reflection-card img');
    const logo = document.querySelector('.brand img');
    await Promise.all([art.decode(), logo.decode(), document.fonts.ready]);
    const canvas = document.createElement('canvas');
    canvas.width = 1080;
    canvas.height = 1500;
    const ctx = canvas.getContext('2d');
    const theme = getComputedStyle(practice);
    const ink = theme.getPropertyValue('--ink').trim();
    const serif = theme.getPropertyValue('--serif').trim();
    ctx.fillStyle = '#fff';
    ctx.fillRect(0, 0, canvas.width, canvas.height);
    ctx.drawImage(art, 0, 0, 1080, 240);
    ctx.textAlign = 'center';
    ctx.fillStyle = ink;
    ctx.font = 'italic 400 78px ' + serif;
    ctx.fillText(reflection.title, 540, 366, 950);

    reflection.prompts.forEach((question, i) => {
      const y = 494 + i * 270;
      ctx.fillStyle = theme.getPropertyValue('--plum').trim();
      ctx.font = '750 25px ' + theme.getPropertyValue('--sans').trim();
      ctx.fillText(headings[i].toUpperCase(), 540, y);
      ctx.fillStyle = ink;
      ctx.font = '400 49px ' + serif;
      const lines = wrapPrompt(ctx, question);
      lines.forEach((line, j) => ctx.fillText(line, 540, y + 75 + j * 58));
    });
    ctx.fillStyle = '#ced3e0';
    ctx.fillRect(110, 1295, 860, 2);
    ctx.drawImage(logo, 0, 500, 1600, 480, 370, 1338, 340, 102);
    return canvas.toDataURL('image/png');
  }

  // Tighten the measure until a shorter line would add a row.
  function wrapPrompt(ctx, question) {
    let best;
    for (let width = 870; width >= 460; width -= 10) {
      const lines = [''];
      for (const word of question.split(' ')) {
        const line = (lines.at(-1) + ' ' + word).trim();
        if (ctx.measureText(line).width > width) lines.push(word);
        else lines[lines.length - 1] = line;
      }
      if (best && lines.length > best.length) break;
      best = lines;
    }
    return best;
  }

  save.addEventListener('click', async () => {
    const link = document.createElement('a');
    try {
      link.href = await makeCard(current());
      link.download = 'simply-bayan-reflection.png';
      link.click();
    } catch {
      save.textContent = 'Try saving again';
      save.setAttribute('title', 'The image could not be prepared. Check your connection and try again.');
    }
  });
})();
