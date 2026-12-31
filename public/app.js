const log = document.querySelector('.chat-log');
if (log) log.scrollTop = log.scrollHeight;

const timeline = document.querySelector('.timeline-scroll');
const activeCell = timeline?.querySelector('.node[aria-current]')?.closest('td');
if (activeCell) {
    const viewport = timeline.getBoundingClientRect();
    const cell = activeCell.getBoundingClientRect();
    const lane = timeline.querySelector('.lane-axis').offsetWidth;
    if (cell.right > viewport.right || cell.left < viewport.left + lane) {
        timeline.scrollLeft += cell.left - viewport.left - lane;
    }
}

const picker = document.querySelector('[data-model-picker]');
if (picker) {
    const filters = picker.querySelector('[data-model-filters]');
    const search = filters.querySelector('[data-model-search]');
    const sort = filters.querySelector('[data-model-sort]');
    const count = filters.querySelector('[data-model-count]');
    const selects = Array.from(picker.querySelectorAll('[data-model-select]'), select => ({
        select, options: Array.from(select.options)
    }));
    const collator = new Intl.Collator('en', { numeric: true, sensitivity: 'base' });
    const price = (option, key) => option.dataset[key] ? Number(option.dataset[key]) : Infinity;

    const refresh = () => {
        const terms = search.value.normalize('NFKC').toLowerCase().trim().split(/\s+/).filter(Boolean);
        const matches = new Set();
        const key = sort.value;
        const compare = (a, b) =>
            (key === 'provider' ? 0 : price(a, key) - price(b, key)) ||
            collator.compare(a.dataset.provider, b.dataset.provider) || collator.compare(a.value, b.value);

        for (const { select, options } of selects) {
            const selected = select.value;
            const pinned = [];
            const visible = [];
            for (const option of options) {
                const haystack = `${option.value} ${option.dataset.provider ?? ''} ${option.textContent}`.normalize('NFKC').toLowerCase();
                if (!option.value) {
                    pinned.push(option);
                } else if (terms.every(term => haystack.includes(term))) {
                    visible.push(option);
                    matches.add(option.value);
                } else if (option.value === selected) {
                    pinned.push(option);
                }
            }
            select.replaceChildren(...pinned, ...visible.sort(compare));
            select.value = selected;
        }
        count.textContent = matches.size ? `${matches.size}件の候補` : '一致するモデルがありません。選択中のモデルは保持されます。';
    };

    filters.hidden = false;
    search.addEventListener('input', refresh);
    search.addEventListener('keydown', event => {
        if (event.key === 'Enter' && !event.isComposing) event.preventDefault();
    });
    sort.addEventListener('change', refresh);
    for (const { select } of selects) select.addEventListener('change', refresh);
    refresh();
}
