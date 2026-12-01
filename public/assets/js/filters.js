import { initTagSearch } from './tag-search.js?v=1';

const form = document.querySelector('[data-filter-editor]');
const rows = form.querySelector('[data-filter-conditions]');
const template = form.querySelector('[data-filter-condition-template]');
const addButton = form.querySelector('[data-filter-add]');
const submit = document.querySelector('button[form="filter-editor"]');
const output = document.querySelector('[data-filter-preview]');
const previewStatus = document.querySelector('[data-filter-preview-status]');
const error = form.querySelector('[data-filter-error]');
const csrf = document.querySelector('meta[name="csrf-token"]').content;
const fieldLabels = new Map(Array.from(template.content.querySelectorAll('[name="field"] option'),
  option => [option.value, option.textContent]));
const comparisonLabels = new Map(Array.from(template.content.querySelectorAll('[name="operator"] option'),
  option => [option.value, option.textContent]));

const conditionConfig = JSON.parse(document.querySelector('#filter-condition-config').textContent);
const deviceLabels = new Map(Array.from(template.content.querySelectorAll('[name="device"] option'),
  option => [option.value, option.textContent.trim()]));
const isDeviceComparison = operator => conditionConfig.device.includes(operator);
const requiresValue = operator => !conditionConfig.noValue.includes(operator);
const isComplete = condition => !requiresValue(condition.operator) || condition.term !== '';

let timer;
let pendingPreview;
let previewKey;
let previewData;
const threshold = form.elements.threshold;
let lastThreshold = threshold.valueAsNumber;
const scaleTrack = form.querySelector('[data-filter-scale]');
const tags = form.querySelector('[data-filter-tags]');
const tagsTrigger = form.querySelector('[data-open-filter-tags]');
const tagDialog = document.querySelector('[data-filter-tags-dialog]');
const createTag = tagDialog.querySelector('[data-filter-create-tag]');
const actionsTrigger = form.querySelector('[data-open-filter-actions]');
const actionsDialog = document.querySelector('[data-filter-actions-dialog]');
const actionLabel = form.querySelector('[data-filter-action-label]');
const actionId = form.elements.action_id;
const actionOptions = Array.from(actionsDialog.querySelectorAll('[data-filter-action]'));

function rowField(row, name) {
  return row.querySelector('[name="' + name + '"]');
}

function addCondition(condition) {
  const row = template.content.firstElementChild.cloneNode(true);
  rowField(row, 'field').value = condition.field;
  setOperators(row, condition.operator);
  rowField(row, isDeviceComparison(condition.operator) ? 'device' : 'term').value = condition.term;
  rowField(row, 'weight').value = condition.exclude ? 0 : condition.weight;
  rows.append(row);
  return row;
}

function setOperators(row, preferred) {
  const select = rowField(row, 'operator');
  const operators = conditionConfig.operators[rowField(row, 'field').value];
  select.replaceChildren(...operators.map(operator => new Option(comparisonLabels.get(operator), operator)));
  if (operators.includes(preferred)) select.value = preferred;
}

function conditions() {
  return Array.from(rows.children, row => {
    const operator = rowField(row, 'operator').value;
    const weight = Number(rowField(row, 'weight').value);
    return {
      field: rowField(row, 'field').value,
      operator,
      term: requiresValue(operator) ? rowField(row, isDeviceComparison(operator) ? 'device' : 'term').value.trim() : '',
      weight,
      exclude: weight === 0,
    };
  });
}

function updateControls() {
  const values = conditions();
  for (const [index, condition] of values.entries()) {
    const row = rows.children[index];
    const device = isDeviceComparison(condition.operator);
    rowField(row, 'term').hidden = device || !requiresValue(condition.operator);
    rowField(row, 'device').hidden = !device;
    const points = row.querySelector('[data-filter-points]');
    points.textContent = condition.exclude ? '' : '+' + condition.weight;
    for (const button of row.querySelectorAll('[data-weight]')) {
      button.setAttribute('aria-pressed', Number(button.dataset.weight) === condition.weight);
    }
  }

  addButton.disabled = values.length >= 20;
  const maximum = values.reduce((total, condition) => total + (isComplete(condition) ? condition.weight : 0), 0);
  const wasDisabled = threshold.disabled;
  threshold.disabled = maximum === 0;
  threshold.max = String(maximum);
  if (threshold.disabled) {
    threshold.value = '0';
  } else if (wasDisabled || threshold.valueAsNumber > maximum) {
    threshold.value = String(Math.min(wasDisabled ? lastThreshold : threshold.valueAsNumber, maximum));
  }
  const minimum = threshold.valueAsNumber;
  if (!threshold.disabled && threshold.validity.valid) lastThreshold = minimum;
  const note = form.querySelector('[data-filter-threshold-note]');
  note.hidden = threshold.disabled || !threshold.validity.valid;
  note.textContent = 'Assign effects at ' + minimum + (minimum === 1 ? ' point.' : ' points.');
  form.querySelector('[data-filter-maximum]').textContent = 'Up to ' + maximum + (maximum === 1 ? ' point' : ' points');
  scaleTrack.replaceChildren(pointSegments(maximum, point => point >= minimum ? 'is-reachable' : ''));
  for (const step of form.querySelectorAll('[data-threshold-step]')) {
    step.disabled = threshold.disabled || (step.dataset.thresholdStep === '1' ? minimum >= maximum : minimum <= 1);
  }
}

function selectedTags() {
  return Array.from(tags.children, chip => chip.dataset.filterTagName);
}

function previewDraft() {
  return {
    _csrf: csrf,
    filter_id: form.dataset.filterId || null,
    threshold: threshold.valueAsNumber,
    tags: selectedTags(),
    action_id: actionId.value,
    conditions: conditions(),
  };
}

function item(tag, className, value) {
  const node = document.createElement(tag);
  if (className) node.className = className;
  if (value) node.textContent = value;
  return node;
}

function pointSegments(maximum, classForPoint) {
  const segments = document.createDocumentFragment();
  for (let point = 1; point <= maximum; point += 1) {
    const tone = classForPoint(point);
    segments.append(item('span', tone ? 'filter-point ' + tone : 'filter-point'));
  }
  return segments;
}

function actionChip(name) {
  const chip = item('span', 'filter-chip filter-chip-accent');
  const icon = item('i', 'glyph glyph-action');
  icon.setAttribute('aria-hidden', 'true');
  chip.append(icon, document.createTextNode(name));
  return chip;
}

function renderCapture(capture, threshold, maximum, enabled) {
  const card = item('article', 'filter-result');
  const heading = item('h3', 'filter-result-title');
  const link = item('a', '', capture.title);
  link.href = capture.url;
  heading.append(link, item('span', 'muted', '#' + capture.number));
  const summary = item('div', 'filter-result-summary');
  const state = capture.excluded ? 'Excluded' : capture.applies ? 'Matches' : capture.stopped_by ? 'Stopped' : 'Below threshold';
  const stateClass = capture.excluded ? ' filter-chip-danger' : capture.applies ? ' filter-chip-success' : '';
  summary.append(item('span', 'filter-chip' + stateClass, state),
    item('span', 'filter-score', capture.score + ' / ' + maximum + ' points'));
  card.append(heading, summary);

  const scale = Math.max(maximum, threshold);
  const scoreBar = item('div', 'filter-score-bar');
  scoreBar.classList.toggle('is-excluded', capture.excluded || Boolean(capture.stopped_by));
  scoreBar.setAttribute('aria-hidden', 'true');
  scoreBar.append(pointSegments(scale, point => point <= capture.score ? 'is-earned' : ''));
  const marker = item('span', 'filter-score-marker');
  marker.style.left = (threshold / scale * 100) + '%';
  scoreBar.append(marker);
  card.append(scoreBar, item('p', 'filter-result-threshold muted', 'Threshold: ' + threshold + (threshold === 1 ? ' point' : ' points')));

  const conditions = item('ul', 'filter-result-conditions');
  for (const condition of capture.conditions) {
    const value = isDeviceComparison(condition.operator) ? deviceLabels.get(condition.term) : condition.term;
    let detail = fieldLabels.get(condition.field) + ' ' + comparisonLabels.get(condition.operator);
    if (requiresValue(condition.operator)) detail += ' “' + (value || 'Unavailable device') + '”';
    const row = item('li', '', detail);
    const explanation = condition.exclude
      ? (condition.violated ? 'Exclusion matched' : 'Exclusion did not match')
      : (condition.matched ? '+' + condition.points : '0') + ' pts';
    const tone = condition.violated ? 'filter-condition-violation' : condition.points ? 'filter-score' : 'muted';
    row.append(item('span', tone, explanation));
    conditions.append(row);
  }
  card.append(conditions);

  if (capture.stopped_by) {
    card.append(item('p', 'muted', 'An earlier filter would stop processing: ' + capture.stopped_by + '.'));
  }
  if (capture.applies) {
    const stop = form.elements.stop_processing.checked;
    const effects = item('section', 'filter-result-effects');
    effects.append(item('h4', '', enabled ? 'Would apply' : 'Would apply if active'));
    const chips = item('div', 'filter-chips');
    for (const tag of capture.effect.tags) chips.append(item('span', 'filter-chip', '#' + tag));
    if (capture.effect.action) chips.append(actionChip(capture.effect.action));
    if (chips.childNodes.length) {
      effects.append(chips);
    } else if (!capture.effect.blocked && !stop) {
      effects.append(item('p', 'muted', 'No effects configured.'));
    }
    if (stop) effects.append(item('p', 'muted', 'Would stop further filters.'));
    if (capture.effect.blocked) {
      const blocked = item('p', 'muted');
      const icon = item('i', 'glyph glyph-action');
      icon.setAttribute('aria-hidden', 'true');
      blocked.append(icon, document.createTextNode(' Action skipped. ' + capture.effect.blocked));
      effects.append(blocked);
    }
    card.append(effects);
  }
  return card;
}

function renderPreview(data, minimum) {
  const enabled = form.elements.enabled.checked;
  const results = document.createDocumentFragment();
  for (const capture of data.matches) {
    results.append(renderCapture(capture, minimum, data.maximum, enabled));
  }
  if (data.other.length) {
    const details = item('details', 'filter-other-results');
    details.open = output.querySelector('details.filter-other-results')?.open ?? false;
    details.append(item('summary', '', 'Other results (' + data.other.length + ')'));
    for (const capture of data.other) {
      details.append(renderCapture(capture, minimum, data.maximum, enabled));
    }
    results.append(details);
  }
  output.replaceChildren(results);
  previewStatus.textContent = data.matches.length ? '' : 'This filter would not apply to any captures.';
}

async function request(url, data, signal) {
  const response = await fetch(url, {
    method: 'POST',
    headers: {'Content-Type': 'application/json', Accept: 'application/json'},
    body: JSON.stringify(data),
    signal,
  });
  if (response.redirected) throw new Error('Your session expired. Refresh and try again.');
  const result = await response.json().catch(() => null);
  if (!response.ok || !result) throw new Error(result?.error || 'The request could not be completed. Try again.');
  return result;
}

function updatePreview(force = false) {
  const filter = previewDraft();
  const key = JSON.stringify(filter);
  if (!force && key === previewKey) return;
  previewKey = key;
  previewData = null;
  clearTimeout(timer);
  pendingPreview?.abort();
  if (!filter.conditions.length || filter.conditions.some(condition => !isComplete(condition))) {
    output.removeAttribute('aria-busy');
    output.replaceChildren();
    previewStatus.textContent = 'Complete each condition to preview the filter.';
    return;
  }
  if (threshold.disabled || !threshold.validity.valid) {
    output.removeAttribute('aria-busy');
    output.replaceChildren();
    previewStatus.textContent = threshold.disabled ? 'Add a positive condition to preview the filter.'
      : 'Enter a threshold between 1 and ' + threshold.max + ' points.';
    return;
  }
  const controller = new AbortController();
  pendingPreview = controller;
  output.setAttribute('aria-busy', 'true');
  previewStatus.textContent = 'Updating preview…';
  const refresh = async () => {
    try {
      const data = await request('/filters/preview', filter, controller.signal);
      if (controller.signal.aborted) return;
      previewData = { data, minimum: filter.threshold };
      renderPreview(data, filter.threshold);
    } catch (failure) {
      if (controller.signal.aborted) return;
      output.replaceChildren();
      previewStatus.textContent = failure.message;
    } finally {
      if (!controller.signal.aborted) output.removeAttribute('aria-busy');
    }
  };
  if (force) void refresh();
  else timer = setTimeout(refresh, 1000);
}

const tagKey = name => name.trim().replace(/\s+/g, ' ').toLowerCase();
const hasMinimumTagLength = name => Array.from(name.replace(/\s/g, '')).length >= 2;
const tagExists = name => selectedTags().some(selected => tagKey(selected) === tagKey(name));
const search = initTagSearch(tagDialog, option => tagExists(option.dataset.tagName), (term, options) => {
  const known = options.some(option => tagKey(option.dataset.tagName) === tagKey(term));
  const atLimit = selectedTags().length >= 20;
  createTag.hidden = !hasMinimumTagLength(term) || known || tagExists(term);
  createTag.textContent = createTag.hidden ? '' : 'Add “' + term + '”';
  createTag.disabled = createTag.hidden || atLimit;
  for (const option of options) option.disabled = atLimit || !hasMinimumTagLength(option.dataset.tagName);
});
function addTag(name) {
  name = name.trim().replace(/\s+/g, ' ');
  if (!hasMinimumTagLength(name) || tagExists(name) || selectedTags().length >= 20) return;
  const chip = item('button', 'filter-chip filter-tag-remove', '#' + name + ' ');
  chip.type = 'button';
  chip.dataset.filterTagName = name;
  chip.setAttribute('aria-label', 'Remove tag ' + name);
  const close = item('span', '', '×');
  close.setAttribute('aria-hidden', 'true');
  chip.append(close);
  tags.append(chip);
  search.input.value = '';
  search.sync();
  search.input.focus();
}
tagsTrigger.addEventListener('click', () => {
  search.input.value = '';
  search.sync();
  tagDialog.showModal();
  search.input.focus();
});
search.options.addEventListener('click', event => {
  const option = event.target.closest('[data-add-tag]');
  if (option) addTag(option.dataset.tagName);
});
createTag.addEventListener('click', () => addTag(search.input.value));
tagDialog.addEventListener('close', () => updatePreview());
tags.addEventListener('click', event => {
  const chip = event.target.closest('[data-filter-tag-name]');
  if (!chip) return;
  const next = chip.nextElementSibling || chip.previousElementSibling || tagsTrigger;
  chip.remove();
  next.focus();
  updatePreview();
});

function syncAction() {
  for (const option of actionOptions) {
    const selected = option.dataset.filterAction === actionId.value;
    option.setAttribute('aria-pressed', selected);
    if (selected) actionLabel.textContent = actionId.value ? option.textContent.trim() : 'Choose an action';
  }
}
actionsTrigger.addEventListener('click', () => {
  actionsDialog.showModal();
  actionOptions.find(option => option.dataset.filterAction === actionId.value)?.focus();
});
actionsDialog.addEventListener('click', event => {
  const option = event.target.closest('[data-filter-action]');
  if (!option) return;
  actionId.value = option.dataset.filterAction;
  syncAction();
  actionsDialog.close();
  updatePreview();
});
for (const dialog of [actionsDialog, tagDialog]) {
  dialog.querySelector('[data-filter-close]').addEventListener('click', () => dialog.close());
}
syncAction();

for (const condition of JSON.parse(document.querySelector('#filter-initial-conditions').textContent)) {
  addCondition(condition);
}
form.addEventListener('input', event => {
  if (event.target.matches('[name="term"], [name="threshold"]')) updateControls();
});
form.addEventListener('focusout', event => {
  if (event.target === threshold && !threshold.disabled && threshold.valueAsNumber < 1) {
    threshold.value = '1';
    updateControls();
  }
  if (event.target.matches('[name="term"], [name="threshold"]')) updatePreview();
});
form.addEventListener('change', event => {
  if (event.target.matches('select[name="field"]')) {
    const row = event.target.closest('.filter-condition');
    setOperators(row, rowField(row, 'operator').value);
  }
  if (event.target.matches('select[name="field"], select[name="operator"], select[name="device"]')) {
    updateControls();
    updatePreview();
  }
  if (previewData && event.target.matches('[name="enabled"], [name="stop_processing"]')) {
    renderPreview(previewData.data, previewData.minimum);
  }
});
form.querySelector('.filter-stepper').addEventListener('click', event => {
  const step = event.target.closest('[data-threshold-step]');
  if (!step || threshold.disabled) return;
  if (!threshold.validity.valid) threshold.value = String(lastThreshold);
  else if (step.dataset.thresholdStep === '1') threshold.stepUp();
  else threshold.stepDown();
  updateControls();
  updatePreview();
});
document.querySelector('[data-filter-refresh]').addEventListener('click', () => updatePreview(true));
addButton.addEventListener('click', () => {
  const row = addCondition({field: 'content', operator: 'contains', term: '', weight: 2});
  updateControls();
  updatePreview();
  rowField(row, 'term').focus();
});
rows.addEventListener('click', event => {
  const weight = event.target.closest('[data-weight]');
  if (weight) {
    rowField(weight.closest('.filter-condition'), 'weight').value = weight.dataset.weight;
    updateControls();
    updatePreview();
    return;
  }
  const remove = event.target.closest('[data-filter-remove]');
  if (!remove) return;
  const row = remove.closest('.filter-condition');
  const neighbor = row.nextElementSibling || row.previousElementSibling;
  row.remove();
  updateControls();
  updatePreview();
  (neighbor?.querySelector('[data-filter-remove]') || addButton).focus();
});
form.addEventListener('submit', async event => {
  event.preventDefault();
  error.hidden = true;
  submit.disabled = true;
  try {
    const result = await request(form.action, {
      ...previewDraft(),
      name: form.elements.name.value,
      enabled: form.elements.enabled.checked,
      stop_processing: form.elements.stop_processing.checked,
    });
    window.location.assign(result.redirect);
  } catch (failure) {
    error.textContent = failure.message;
    error.hidden = false;
    submit.disabled = false;
  }
});

document.querySelector('[data-filter-delete]')?.addEventListener('submit', event => {
  if (!window.confirm('Delete this filter?')) event.preventDefault();
});
updateControls();
updatePreview();
