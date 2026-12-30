/* Sample appointments exist only for this page view. */
const packages = document.querySelector('#client-package');
const times = document.querySelector('#sample-times-list');
const schedule = document.querySelector('#schedule-session');
const notice = document.querySelector('#session-status');
const upcoming = document.querySelector('#upcoming');
const past = document.querySelector('#past');
const sampleTimes = ['Tuesday, 10 am', 'Wednesday, 2 pm', 'Thursday, 11 am', 'Friday, 9 am'];
const historyTimes = ['Last Tuesday, 10 am', 'Two weeks ago, 11 am'];
const completedCounts = { 1: 0, 3: 1, 6: 2 };
const planned = new Set();

function sessionRow(list, text) {
  const row = document.createElement('li');
  row.textContent = text;
  list.append(row);
  return row;
}

function showSessions() {
  const purchased = Number(packages.value);
  const completed = completedCounts[purchased];
  const available = purchased - completed - planned.size;
  document.querySelector('#purchased').textContent = purchased;
  document.querySelector('#completed').textContent = completed;
  document.querySelector('#scheduled').textContent = planned.size;
  document.querySelector('#available').textContent = available;
  schedule.disabled = available === 0;
  times.replaceChildren(times.querySelector('legend'));
  upcoming.replaceChildren();
  for (const time of sampleTimes) {
    if (!planned.has(time)) {
      const label = document.createElement('label');
      const radio = document.createElement('input');
      radio.type = 'radio';
      radio.name = 'sample-time';
      radio.value = time;
      radio.checked = !times.querySelector('input');
      label.append(radio, time);
      times.append(label);
      continue;
    }
    const remove = document.createElement('button');
    remove.type = 'button';
    remove.className = 'text-link';
    remove.textContent = 'Remove';
    remove.setAttribute('aria-label', 'Remove ' + time);
    remove.addEventListener('click', () => {
      planned.delete(time);
      showSessions();
      schedule.focus();
    });
    sessionRow(upcoming, time).append(remove);
  }
  if (!planned.size) sessionRow(upcoming, 'No sessions scheduled yet.');
  const left = purchased - completed;
  notice.textContent = left + (left === 1 ? ' session left' : ' sessions left') +
    ' · ' + planned.size + ' scheduled · ' + available + ' available to book';
}

function loadExample() {
  const option = packages.selectedOptions[0];
  document.querySelector('#package-name').textContent = option.dataset.name;
  document.querySelector('#package-price').textContent = '$' + option.dataset.price + ' USD';
  past.replaceChildren();
  for (const time of historyTimes.slice(0, completedCounts[packages.value])) sessionRow(past, time);
  if (!past.childElementCount) sessionRow(past, 'No completed sessions yet.');
  planned.clear();
  if (Number(packages.value) > 1) planned.add(sampleTimes[0]);
  showSessions();
}

for (const button of document.querySelectorAll('[data-open]')) {
  button.addEventListener('click', () => document.getElementById(button.dataset.open).showModal());
}
for (const button of document.querySelectorAll('[data-close]')) {
  button.addEventListener('click', () => button.closest('dialog').close());
}
document.querySelector('#add-session').addEventListener('click', () => {
  const slot = times.querySelector('input:checked');
  if (!slot || schedule.disabled) return;
  planned.add(slot.value);
  times.closest('dialog').close();
  showSessions();
  if (schedule.disabled) upcoming.querySelector('button').focus();
});
packages.addEventListener('change', loadExample);
loadExample();
