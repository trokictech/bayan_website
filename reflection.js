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
  const headings = ['Listen to your heart', 'Understand your mind', 'Let yourself grow'];
  const reflections = {
    pause: {
      title: 'A pause before yes',
      prompts: [
        'Think of the last time you said yes and wished you hadn’t. What did you need?',
        'What do you imagine might happen if you took a little longer to answer?',
        'Next time, try these words. “Let me check what I can take on and get back to you.”'
      ],
      link: '/resources/moving-beyond-people-pleasing/#article-section-4',
      label: 'Practice pausing'
    },
    purpose: {
      title: 'Room for what you love',
      prompts: [
        'When did you last lose track of time doing something you loved?',
        'Whose expectations come to mind when you imagine making time for it again?',
        'Give that interest fifteen minutes this week. Notice how you feel afterward.'
      ],
      link: '/resources/finding-your-purpose-in-midlife/#article-section-4',
      label: 'Try a small experiment'
    },
    trust: {
      title: 'What’s mine to carry?',
      prompts: [
        'Which worry feels heaviest to carry on your own today?',
        'What part is yours to do, and what can you leave to Allah?',
        'Name one action you can take today. When it’s done, let that be enough for tonight.'
      ],
      link: '/free-guide/#guide-preview',
      label: 'Read a page of the guide'
    }
  };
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
  showStep(0);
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
