export function initTagSearch(root, isSelected, onSearch = () => {}) {
  const input = root.querySelector('[data-tag-filter]');
  const options = root.querySelector('[data-tag-options]');
  const noResults = root.querySelector('[data-tag-no-results]');
  const choices = Array.from(options.querySelectorAll('[data-add-tag]'));

  function sync() {
    const query = input.value.trim().toLowerCase();
    let visible = 0;
    for (const option of choices) {
      option.hidden = isSelected(option) || !option.dataset.tagName.toLowerCase().includes(query);
      if (!option.hidden) visible += 1;
    }
    noResults.hidden = visible > 0;
    onSearch(input.value.trim(), choices);
  }

  input.addEventListener('input', sync);
  sync();
  return { input, options, sync };
}
