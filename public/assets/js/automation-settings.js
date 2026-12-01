function setRequiredWithin(container, required) {
  container.querySelectorAll('[data-required-for]').forEach((field) => {
    field.required = required && field.dataset.requiredFor === container.dataset.targetFields;
  });
}

function initTargetForm() {
  const form = document.querySelector('[data-target-create-form]');
  if (!form) return;

  const type = form.querySelector('[data-target-type]');
  const description = form.querySelector('[data-target-form-description]');
  const submit = form.querySelector('[data-target-submit]');
  const authType = form.querySelector('[data-webhook-auth-type]');
  const authHeader = form.querySelector('[data-webhook-auth-header]');
  const authSecret = form.querySelector('[data-webhook-auth-secret]');
  const editing = form.hasAttribute('data-target-editing');

  const syncAuthentication = () => {
    const webhookVisible = type.value === 'generic_webhook';
    const needsSecret = webhookVisible && authType.value !== 'none';
    authHeader.hidden = !webhookVisible || authType.value !== 'api_key';
    authSecret.hidden = !needsSecret;
    authSecret.querySelector('input').required = needsSecret && !editing;
    authHeader.querySelector('input').required = webhookVisible && authType.value === 'api_key';
  };

  const syncType = () => {
    const selected = type.value;
    form.querySelectorAll('[data-target-fields]').forEach((fields) => {
      fields.hidden = fields.dataset.targetFields !== selected;
      setRequiredWithin(fields, !fields.hidden);
    });
    if (editing) form.querySelector('[name="token"]').required = false;
    const endpoint = selected === 'generic_webhook';
    description.textContent = endpoint
      ? 'Send mapped capture data to an HTTPS endpoint. Authentication secrets are encrypted.'
      : 'Send tasks to the configured Prsm installation. The token needs the task:create scope.';
    submit.textContent = editing ? 'Save target' : endpoint ? 'Add endpoint' : 'Add Prsm target';
    syncAuthentication();
  };

  type.addEventListener('change', syncType);
  authType.addEventListener('change', syncAuthentication);
  syncType();
}

function initActionInputs(section, fields) {
  const stored = section.querySelector('[data-action-input-json]');
  const list = section.querySelector('[data-action-input-list]');
  const inputTemplate = section.querySelector('[data-action-input-template]');
  const optionTemplate = section.querySelector('[data-action-option-template]');
  const addInput = section.querySelector('[data-action-input-add]');
  const variables = fields.querySelector('[data-input-template-variables]');
  let saved = [];
  try {
    const parsed = JSON.parse(stored.value);
    if (Array.isArray(parsed)) saved = parsed.filter((step) => Number.isInteger(step?.id));
  } catch {
    // A malformed draft can be replaced by entering the inputs again.
  }
  let nextId = Math.max(0, ...saved.map((step) => step.id)) + 1;
  const rows = () => [...list.querySelectorAll('[data-action-input-step]')];
  const options = (row) => [...row.querySelectorAll('[data-input-option]')];
  const tokenFor = (id) => `input.${id}`;
  const hasChoices = (type) => type === 'select' || type === 'multiselect';

  function syncRows() {
    rows().forEach((row) => {
      const shown = hasChoices(row.querySelector('[data-input-type]').value);
      row.querySelector('[data-input-choices]').hidden = !shown;
      options(row).forEach((option) => {
        option.querySelectorAll('input').forEach((input) => {
          input.required = shown && !section.hidden;
        });
      });
      row.querySelector('[data-input-option-add]').disabled = options(row).length >= 50;
    });
    addInput.disabled = rows().length >= 20;
  }

  function syncVariables() {
    variables.replaceChildren(...rows().map((row) => {
      const token = tokenFor(row.dataset.inputId);
      const button = document.createElement('button');
      const code = document.createElement('code');
      button.type = 'button';
      button.dataset.templateVariable = token;
      button.title = row.querySelector('[data-input-title]').value || `Custom input ${row.dataset.inputId}`;
      code.textContent = `{{${token}}}`;
      button.append(code);
      return button;
    }));
    variables.hidden = !variables.children.length;
  }

  function appendOption(row, choice = {}) {
    const option = optionTemplate.content.firstElementChild.cloneNode(true);
    option.querySelector('[data-option-value]').value = choice.value ?? '';
    option.querySelector('[data-option-label]').value = choice.label ?? '';
    row.querySelector('[data-input-options]').append(option);
    return option;
  }

  function appendStep(step) {
    const row = inputTemplate.content.firstElementChild.cloneNode(true);
    row.dataset.inputId = step.id;
    row.querySelector('[data-input-token]').textContent = `{{${tokenFor(step.id)}}}`;
    row.querySelector('[data-input-title]').value = step.title ?? '';
    row.querySelector('[data-input-description]').value = step.description ?? '';
    row.querySelector('[data-input-type]').value = step.type ?? 'text';
    (Array.isArray(step.options) ? step.options : []).forEach((choice) => appendOption(row, choice));
    list.append(row);
    return row;
  }

  saved.forEach(appendStep);
  syncVariables();
  section.addEventListener('change', (event) => {
    const row = event.target.closest('[data-action-input-step]');
    if (!row) return;
    if (event.target.matches('[data-input-type]') && hasChoices(event.target.value) && !options(row).length) {
      appendOption(row);
    }
    syncRows();
    if (event.target.matches('[data-input-title]')) syncVariables();
  });
  section.addEventListener('click', (event) => {
    const button = event.target.closest('button');
    if (!button) return;
    const row = button.closest('[data-action-input-step]');
    if (button === addInput) {
      appendStep({ id: nextId++ }).querySelector('[data-input-title]').focus();
      syncVariables();
    } else if (button.matches('[data-input-remove]')) {
      row.remove();
      syncRows();
      addInput.focus();
      syncVariables();
    } else if (button.matches('[data-input-option-add]')) {
      appendOption(row).querySelector('input').focus();
    } else if (button.matches('[data-option-remove]')) {
      button.closest('[data-input-option]').remove();
      row.querySelector('[data-input-option-add]').focus();
    }
    syncRows();
  });

  section.closest('form').addEventListener('submit', () => {
    stored.value = JSON.stringify(rows().map((row) => ({
      id: Number(row.dataset.inputId),
      title: row.querySelector('[data-input-title]').value,
      description: row.querySelector('[data-input-description]').value,
      type: row.querySelector('[data-input-type]').value,
      options: options(row).map((option) => ({
        value: option.querySelector('[data-option-value]').value,
        label: option.querySelector('[data-option-label]').value,
      })),
    })));
  });
  return syncRows;
}

function initActionForm() {
  const target = document.querySelector('[data-action-target]');
  const fields = document.querySelector('[data-webhook-template-fields]');
  const inputs = document.querySelector('[data-action-input-settings]');
  const template = fields?.querySelector('[data-webhook-template]');
  const contentType = fields?.querySelector('[data-webhook-content-type]');
  const bodyLabel = fields?.querySelector('[data-webhook-body-label]');
  const bodyHelp = fields?.querySelector('[data-webhook-body-help]');
  const omitEmpty = fields?.querySelector('[data-webhook-omit-empty]');
  const omitEmptyLabel = fields?.querySelector('[data-webhook-omit-empty-label]');
  if (!target || !fields || !inputs || !template || !contentType || !bodyLabel || !bodyHelp || !omitEmpty || !omitEmptyLabel) return;

  const syncInputs = initActionInputs(inputs, fields);
  const bodies = new Map(
    [...fields.querySelectorAll('[data-webhook-default-body]')]
      .map((field) => [field.dataset.webhookDefaultBody, field.value]),
  );
  let activeContentType = contentType.value;
  bodies.set(activeContentType, template.value);

  const syncContentType = () => {
    const nextContentType = contentType.value;
    if (nextContentType !== activeContentType) {
      bodies.set(activeContentType, template.value);
      activeContentType = nextContentType;
      template.value = bodies.get(activeContentType) ?? '';
    }

    const plainText = activeContentType === 'text/plain';
    const multipart = activeContentType === 'multipart/form-data';
    bodyLabel.textContent = plainText ? 'Text body' : multipart ? 'Form fields (JSON)' : 'JSON body';
    bodyHelp.textContent = plainText
      ? 'Variables are inserted as text; arrays are serialized as JSON.'
      : multipart
        ? 'Each top-level key becomes a form field; arrays are serialized as JSON.'
        : 'Variables used as a complete JSON value retain their native type.';
    template.rows = plainText ? 8 : 13;
    omitEmpty.hidden = plainText;
    omitEmptyLabel.textContent = multipart ? 'Omit empty form fields' : 'Omit empty object fields';
  };

  const syncTarget = () => {
    const selected = target.selectedOptions[0];
    const webhook = selected?.dataset.targetType === 'generic_webhook';
    fields.hidden = !webhook;
    inputs.hidden = !webhook;
    template.required = webhook;
    syncInputs();
  };
  target.addEventListener('change', syncTarget);
  contentType.addEventListener('change', syncContentType);
  fields.addEventListener('click', (event) => {
    const button = event.target.closest('[data-template-variable]');
    if (!button) return;
    const token = `{{${button.dataset.templateVariable}}}`;
    template.setRangeText(token, template.selectionStart, template.selectionEnd, 'end');
    template.focus();
  });
  syncContentType();
  syncTarget();
}

export function initAutomationSettings() {
  initTargetForm();
  initActionForm();
}
