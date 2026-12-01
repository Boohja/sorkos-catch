async function collectInputs(steps, actionName) {
  if (!steps.length) return {};
  const dialog = document.querySelector('[data-action-input-dialog]');
  if (!dialog) throw new Error('Refresh the page to enter the action inputs.');

  const form = dialog.querySelector('[data-action-input-form]');
  const title = dialog.querySelector('[data-action-input-title]');
  const description = dialog.querySelector('[data-action-input-description]');
  const control = dialog.querySelector('[data-action-input-control]');
  const error = dialog.querySelector('[data-action-input-error]');
  const next = dialog.querySelector('[data-action-input-next]');
  const back = dialog.querySelector('[data-action-input-back]');
  const cancel = dialog.querySelector('[data-action-input-cancel]');
  const values = {};
  let position = 0;

  while (position < steps.length) {
    const step = steps[position];
    title.textContent = step.title || actionName;
    description.textContent = [steps.length > 1 || !step.title ? `Input ${position + 1} of ${steps.length}` : '', step.description]
      .filter(Boolean).join(' · ');
    description.hidden = !description.textContent;
    error.hidden = true;
    back.hidden = position === 0;
    next.textContent = position === steps.length - 1 ? 'Run action' : 'Continue';
    control.replaceChildren();

    let readValue;
    if (step.type === 'multiselect') {
      const choices = step.options.map(({ value, label }) => {
        const input = document.createElement('input');
        input.type = 'checkbox';
        input.value = value;
        input.checked = values[step.id]?.includes(value) ?? false;
        const row = document.createElement('label');
        row.append(input, document.createTextNode(label));
        control.append(row);
        return input;
      });
      readValue = () => choices.filter((input) => input.checked).map((input) => input.value);
    } else {
      const field = document.createElement(step.type === 'select' ? 'select' : step.type === 'number' ? 'input' : 'textarea');
      field.setAttribute('aria-label', step.title || ({ select: 'Choose a value', number: 'Number', text: 'Text' })[step.type]);
      field.required = true;
      if (step.type === 'select') {
        field.append(new Option('Choose a value', ''), ...step.options.map(({ value, label }) => new Option(label, value)));
      } else if (step.type === 'number') {
        field.type = 'number';
        field.step = 'any';
      } else {
        field.rows = 3;
        field.maxLength = 4000;
      }
      field.value = values[step.id] ?? '';
      control.append(field);
      readValue = () => step.type === 'number' ? field.valueAsNumber : field.value;
    }

    const command = await new Promise((resolve) => {
      const handlers = new AbortController();
      const options = { signal: handlers.signal };
      dialog.addEventListener('close', () => {
        handlers.abort();
        resolve(dialog.returnValue);
      }, options);
      form.addEventListener('submit', (event) => {
        event.preventDefault();
        const value = readValue();
        if ((typeof value === 'string' && !value.trim()) || (Array.isArray(value) && !value.length)) {
          error.textContent = Array.isArray(value) ? 'Choose at least one value.' : 'Enter a value.';
          error.hidden = false;
          control.querySelector('input, textarea, select')?.focus();
          return;
        }
        values[step.id] = value;
        dialog.close('next');
      }, options);
      back.addEventListener('click', () => dialog.close('back'), options);
      cancel.addEventListener('click', () => dialog.close('cancel'), options);
      dialog.returnValue = 'cancel';
      dialog.showModal();
      control.querySelector('input, textarea, select')?.focus();
    });
    if (command === 'cancel') return null;
    position += command === 'back' ? -1 : 1;
  }
  return values;
}

export function initCaptureActions() {
  const menu = document.querySelector('[data-capture-action-menu]');
  if (!menu) return;

  const laterButton = menu.querySelector('[data-menu-later]');
  const archiveForm = menu.querySelector('[data-menu-archive]');
  const trashForm = menu.querySelector('[data-menu-trash]');
  const customActionForms = [...menu.querySelectorAll('[data-menu-custom-action]')];
  let trigger = null;
  let running = false;

  const visibleItems = () => [...menu.querySelectorAll('[role="menuitem"]')]
    .filter((item) => !item.hidden && !item.closest('form[hidden]'));

  const focusItem = (index) => {
    const items = visibleItems();
    if (!items.length) return;
    const target = items[Math.max(0, Math.min(index, items.length - 1))];
    menu.querySelectorAll('[role="menuitem"]').forEach((item) => {
      item.tabIndex = item === target ? 0 : -1;
    });
    target.focus();
  };

  const close = (restoreFocus = false) => {
    const previousTrigger = trigger;
    if (previousTrigger) previousTrigger.setAttribute('aria-expanded', 'false');
    menu.querySelectorAll('[role="menuitem"]').forEach((item) => {
      item.tabIndex = -1;
    });
    menu.hidden = true;
    trigger = null;
    if (restoreFocus) previousTrigger?.focus();
  };

  const submitAction = async (form) => {
    if (!trigger || running) return;
    const source = trigger;
    const captureId = source.dataset.captureId;
    const previousStatus = source.dataset.captureStatus;
    const customAction = form.matches('[data-menu-custom-action]');
    const button = form.querySelector('button[type="submit"]');
    const requestUrl = form.action;
    const body = new FormData(form);
    running = true;
    if (button) button.disabled = true;

    try {
      if (customAction) {
        close(true);
        const values = await collectInputs(JSON.parse(form.dataset.actionInputs), button.textContent.trim());
        if (values === null) return;
        body.set('action_inputs', JSON.stringify(values));
      }
      const response = await fetch(requestUrl, {
        method: 'POST',
        headers: { Accept: 'application/json' },
        body,
      });
      const result = await response.json().catch(() => ({}));
      if (!response.ok) throw new Error(result.error || 'The capture could not be updated.');
      close();
      if (result.capture_status && result.capture_status !== previousStatus) {
        await window.Catch?.captureCollection?.transition([captureId], {
          status: result.capture_status,
        });
      } else if (customAction) {
        window.location.reload();
        return;
      }
      window.Catch?.notify?.(result.message || 'Action completed.');
    } catch (error) {
      window.Catch?.notify?.(error.message || 'The capture could not be updated.', true);
    } finally {
      running = false;
      if (button) button.disabled = false;
      if (customAction && source.isConnected && document.activeElement === document.body) source.focus();
    }
  };

  const position = () => {
    if (!trigger) return;
    const triggerRect = trigger.getBoundingClientRect();
    const menuRect = menu.getBoundingClientRect();
    const gap = 6;
    const top = triggerRect.bottom + gap + menuRect.height <= window.innerHeight
      ? triggerRect.bottom + gap
      : triggerRect.top - menuRect.height - gap;
    menu.style.top = `${Math.max(8, top)}px`;
    menu.style.left = `${Math.max(8, Math.min(triggerRect.right - menuRect.width, window.innerWidth - menuRect.width - 8))}px`;
  };

  document.addEventListener('click', (event) => {
    const nextTrigger = event.target.closest('[data-capture-actions]');
    if (nextTrigger) {
      if (running) return;
      if (trigger === nextTrigger && !menu.hidden) {
        close();
        return;
      }
      close();
      trigger = nextTrigger;
      trigger.setAttribute('aria-expanded', 'true');
      const id = encodeURIComponent(trigger.dataset.captureId);
      archiveForm.action = `/captures/${id}/archive`;
      archiveForm.hidden = trigger.dataset.captureStatus !== 'inbox';
      laterButton.hidden = trigger.dataset.captureStatus !== 'inbox';
      trashForm.action = `/captures/${id}/delete`;
      customActionForms.forEach((form) => {
        form.action = `/captures/${id}/actions/${encodeURIComponent(form.dataset.actionId)}`;
      });
      menu.hidden = false;
      position();
      focusItem(0);
      return;
    }

    if (!menu.hidden && !menu.contains(event.target)) close();
  });

  laterButton?.addEventListener('click', () => {
    if (!trigger) return;
    const captureId = trigger.dataset.captureId;
    close();
    window.Catch?.openLaterDialog?.({ ids: [captureId] });
  });

  [archiveForm, trashForm, ...customActionForms].forEach((form) => {
    form?.addEventListener('submit', (event) => {
      event.preventDefault();
      submitAction(form);
    });
  });

  document.addEventListener('keydown', (event) => {
    if (menu.hidden) return;
    if (event.key === 'Escape') {
      event.preventDefault();
      close(true);
      return;
    }
    if (event.key === 'Tab') {
      close(true);
      return;
    }
    if (!['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(event.key)) return;
    const items = visibleItems();
    if (!items.length) return;
    event.preventDefault();
    const current = items.indexOf(document.activeElement);
    const next = event.key === 'Home'
      ? 0
      : event.key === 'End'
        ? items.length - 1
        : event.key === 'ArrowDown'
          ? (current + 1 + items.length) % items.length
          : (current - 1 + items.length) % items.length;
    focusItem(next);
  });
  menu.addEventListener('focusout', (event) => {
    // Some browsers blur the focused menu item on pointer-down without
    // focusing the clicked button. Keep the menu alive until its click/submit
    // runs; outside clicks and Tab already dismiss it explicitly.
    if (event.relatedTarget && !menu.contains(event.relatedTarget)) close();
  });
  window.addEventListener('scroll', close, { passive: true });
  window.addEventListener('resize', close);
}

export function initCaptureActionDialog() {
  const dialog = document.querySelector('[data-action-dialog]');
  const trigger = document.querySelector('[data-open-action-dialog]');
  if (!dialog || !trigger) return;

  trigger.addEventListener('click', () => dialog.showModal());
  dialog.querySelector('[data-close-action-dialog]')?.addEventListener('click', () => dialog.close());
  dialog.addEventListener('click', (event) => {
    if (event.target === dialog) dialog.close();
  });
  dialog.addEventListener('submit', async (event) => {
    const form = event.target.closest('[data-action-inputs]');
    if (!form) return;
    event.preventDefault();
    dialog.close();
    try {
      const steps = JSON.parse(form.dataset.actionInputs);
      const values = await collectInputs(steps, event.submitter?.textContent.trim() || 'Run action');
      if (values === null) {
        trigger.focus();
        return;
      }
      const input = document.createElement('input');
      input.type = 'hidden';
      input.name = 'action_inputs';
      input.value = JSON.stringify(values);
      form.append(input);
      form.submit();
    } catch (error) {
      trigger.focus();
      window.Catch?.notify?.(error.message || 'The action inputs could not be opened.', true);
    }
  });
}
