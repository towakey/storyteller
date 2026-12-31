const log = document.querySelector('.chat-log');
if (log) log.scrollTop = log.scrollHeight;

const chatTargetSelect = document.querySelector('[data-chat-target]');
const chatNewTarget = document.querySelector('[data-chat-new-target]');
if (chatTargetSelect && chatNewTarget) {
    const syncNewTarget = () => {
        chatNewTarget.hidden = chatTargetSelect.value !== 'new';
    };
    chatTargetSelect.addEventListener('change', syncNewTarget);
    syncNewTarget();
}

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

const replaceFragment = (selector, html) => {
    const current = document.querySelector(selector);
    if (!current || typeof html !== 'string') return false;
    const template = document.createElement('template');
    template.innerHTML = html.trim();
    const incoming = template.content.querySelector(selector);
    if (!incoming) return false;
    current.replaceWith(incoming);
    return true;
};

const applyTimelineFragments = data => {
    const viewport = document.querySelector('.timeline-scroll');
    const scrollLeft = viewport ? viewport.scrollLeft : 0;
    const scrollTop = viewport ? viewport.scrollTop : 0;
    const replaced = replaceFragment('#timeline', data.timeline) && replaceFragment('#node-editor', data.editor);
    const replacement = document.querySelector('.timeline-scroll');
    if (replacement) {
        replacement.scrollLeft = scrollLeft;
        replacement.scrollTop = scrollTop;
    }
    return replaced;
};

globalThis.StorytellerTimeline = { replaceFragment, applyTimelineFragments };

(() => {
    if (!document.querySelector('#timeline') || !document.querySelector('#node-editor')
        || typeof fetch !== 'function' || typeof FormData !== 'function' || !document.addEventListener) {
        return;
    }

    let requestSerial = 0;
    let statusTimer;

    const showStatus = (message, isError = false) => {
        const status = document.querySelector('#node-editor [data-partial-status]');
        if (!status || !message) return;
        clearTimeout(statusTimer);
        status.textContent = message;
        status.classList.toggle('error', isError);
        status.hidden = false;
        if (!isError) {
            statusTimer = setTimeout(() => {
                const current = document.querySelector('#node-editor [data-partial-status]');
                if (current) current.hidden = true;
            }, 3500);
        }
    };

    const showError = error => {
        const message = error instanceof TypeError
            ? '通信に失敗しました。接続を確認して再度お試しください。'
            : (error && error.message) || '操作に失敗しました。';
        showStatus(message, true);
    };

    const readResponse = async response => {
        const data = await response.json().catch(() => null);
        if (!data || typeof data !== 'object') {
            throw new Error('サーバー応答を読み取れませんでした。');
        }
        if (!response.ok || data.ok !== true) {
            throw new Error(typeof data.error === 'string' && data.error !== '' ? data.error : '操作に失敗しました。');
        }
        return data;
    };

    const requestPartial = async (url, options = {}) => {
        const headers = Object.assign({}, options.headers, {
            'X-Requested-With': 'XMLHttpRequest',
            'Accept': 'application/json'
        });
        const response = await fetch(url, Object.assign({}, options, {
            credentials: 'same-origin',
            headers
        }));
        return readResponse(response);
    };

    const applyResponse = data => {
        if (!applyTimelineFragments(data)) {
            throw new Error('画面の一部を更新できませんでした。');
        }
        if (typeof data.url === 'string' && data.url !== '' && window.history && typeof window.history.replaceState === 'function') {
            window.history.replaceState(null, '', data.url);
        }
        showStatus(typeof data.message === 'string' ? data.message : '');
    };

    document.addEventListener('click', event => {
        if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        const link = event.target instanceof Element ? event.target.closest('.timeline-table a.node') : null;
        if (!link) return;
        event.preventDefault();
        const requestId = ++requestSerial;
        link.setAttribute('aria-busy', 'true');
        requestPartial(link.href).then(data => {
            if (requestId !== requestSerial) return;
            applyResponse(data);
            document.querySelector('#node-editor')?.scrollIntoView({ block: 'start', inline: 'nearest' });
        }).catch(error => {
            if (requestId === requestSerial) showError(error);
        }).finally(() => {
            link.removeAttribute('aria-busy');
        });
    });

    document.addEventListener('submit', event => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || !form.closest('#timeline, #node-editor')) return;
        event.preventDefault();
        const submitter = event.submitter;
        const body = new FormData(form);
        if (submitter && submitter.name) body.append(submitter.name, submitter.value);
        const requestId = ++requestSerial;
        if (submitter) {
            submitter.disabled = true;
            submitter.setAttribute('aria-busy', 'true');
        }
        // shortcut: フォーム内の name="action" が form.action を隠すため属性から取得する
        requestPartial(form.getAttribute('action') || window.location.href, { method: 'POST', body }).then(data => {
            if (requestId !== requestSerial) return;
            applyResponse(data);
        }).catch(error => {
            if (requestId === requestSerial) showError(error);
        }).finally(() => {
            if (submitter && submitter.isConnected) {
                submitter.disabled = false;
                submitter.removeAttribute('aria-busy');
            }
        });
    });
})();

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
