const log = document.querySelector('.chat-log');
if (log) log.scrollTop = log.scrollHeight;

const syncNewTargetRow = () => {
    const sel = document.querySelector('[data-chat-target]');
    const row = document.querySelector('[data-chat-new-target]');
    if (sel && row) row.hidden = sel.value !== 'new';
};
syncNewTargetRow();

const modal = document.querySelector('#workspace-modal');

const tabUrl = chat => {
    const params = new URLSearchParams(window.location.search);
    if (chat) {
        params.set('chat', '1');
    } else {
        params.delete('chat');
    }
    const query = params.toString();
    return query ? '?' + query : window.location.pathname;
};

const syncTabLinks = () => {
    document.querySelectorAll('[data-modal-tab]').forEach(tabLink => {
        tabLink.setAttribute('href', tabUrl(tabLink.getAttribute('data-modal-tab') === 'chat'));
    });
    document.querySelectorAll('a[data-open-chat]').forEach(link => {
        link.setAttribute('href', tabUrl(true));
    });
};

const replaceUrl = url => {
    if (typeof url === 'string' && url !== '' && window.history && typeof window.history.replaceState === 'function') {
        window.history.replaceState(null, '', url);
        syncTabLinks();
    }
};

const syncTabVisibility = tab => {
    document.querySelectorAll('[data-tab-panel]').forEach(panel => {
        panel.hidden = panel.getAttribute('data-tab-panel') !== tab;
    });
    document.querySelectorAll('[data-modal-tab]').forEach(tabLink => {
        tabLink.setAttribute('aria-selected', tabLink.getAttribute('data-modal-tab') === tab ? 'true' : 'false');
    });
};

const openModal = tab => {
    if (!(modal instanceof HTMLDialogElement)) return;
    syncTabVisibility(tab);
    if (!modal.open) {
        modal.showModal();
    }
};

if (modal instanceof HTMLDialogElement) {
    if (modal.open) {
        modal.close();
        modal.showModal();
    }
    syncTabVisibility(modal.getAttribute('data-active-tab') || 'editor');
    modal.addEventListener('close', () => {
        const closeLink = modal.querySelector('[data-modal-close]');
        if (closeLink) replaceUrl(closeLink.getAttribute('href'));
    });
    syncTabLinks();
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

const replaceChatFragment = html => {
    const chatLog = document.querySelector('.chat-log');
    const stickToBottom = chatLog ? chatLog.scrollTop + chatLog.clientHeight >= chatLog.scrollHeight - 40 : true;
    const scrollTop = chatLog ? chatLog.scrollTop : 0;
    if (!replaceFragment('#chat', html)) return false;
    const replacement = document.querySelector('.chat-log');
    if (replacement) {
        replacement.scrollTop = stickToBottom ? replacement.scrollHeight : scrollTop;
    }
    return true;
};

globalThis.StorytellerTimeline = { replaceFragment, applyTimelineFragments, replaceChatFragment, syncTabVisibility };

(() => {
    if (!document.querySelector('#timeline') || !document.querySelector('#node-editor')
        || typeof fetch !== 'function' || typeof FormData !== 'function' || !document.addEventListener) {
        return;
    }

    let requestSerial = 0;
    let statusTimer;

    const statusElement = context => {
        const panel = context?.closest?.('#node-editor, #chat')
            ?? (document.querySelector('#chat:not([hidden])') || document.querySelector('#node-editor'));
        return panel ? panel.querySelector('[data-partial-status]') : null;
    };

    const showStatus = (message, isError = false, context = null, persistent = false) => {
        const status = statusElement(context);
        if (!status || !message) return;
        clearTimeout(statusTimer);
        status.textContent = message;
        status.classList.toggle('error', isError);
        status.hidden = false;
        if (!isError && !persistent) {
            statusTimer = setTimeout(() => {
                const current = statusElement(context);
                if (current) current.hidden = true;
            }, 3500);
        }
    };

    const hideStatus = context => {
        clearTimeout(statusTimer);
        const status = statusElement(context);
        if (status) status.hidden = true;
    };

    const showError = (error, context = null) => {
        const message = error instanceof TypeError
            ? '通信に失敗しました。接続を確認して再度お試しください。'
            : (error && error.message) || '操作に失敗しました。';
        showStatus(message, true, context);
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
        if (typeof data.chat === 'string' && data.chat !== '' && !replaceChatFragment(data.chat)) {
            throw new Error('チャットを更新できませんでした。');
        }
        replaceUrl(data.url);
        if (data.modal && typeof data.modal === 'object' && modal instanceof HTMLDialogElement) {
            if (data.modal.open) {
                openModal(data.modal.tab === 'chat' ? 'chat' : 'editor');
            } else if (modal.open) {
                modal.close();
            }
        }
        syncNewTargetRow();
        showStatus(typeof data.message === 'string' ? data.message : '');
    };

    document.addEventListener('click', event => {
        if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        const target = event.target instanceof Element ? event.target : null;
        if (!target) return;

        const tabLink = target.closest('a[data-modal-tab]');
        if (tabLink) {
            event.preventDefault();
            openModal(tabLink.getAttribute('data-modal-tab') === 'chat' ? 'chat' : 'editor');
            replaceUrl(tabLink.getAttribute('href'));
            return;
        }
        const closeLink = target.closest('a[data-modal-close]');
        if (closeLink) {
            event.preventDefault();
            if (modal instanceof HTMLDialogElement && modal.open) modal.close();
            replaceUrl(closeLink.getAttribute('href'));
            return;
        }
        const chatOpener = target.closest('a[data-open-chat]');
        if (chatOpener) {
            event.preventDefault();
            openModal('chat');
            replaceUrl(chatOpener.getAttribute('href'));
            return;
        }
        const assistLink = target.closest('a[data-assist-node]');
        if (assistLink) {
            event.preventDefault();
            const select = document.querySelector('[data-chat-target]');
            if (select) {
                select.value = assistLink.getAttribute('data-assist-node');
                syncNewTargetRow();
            }
            openModal('chat');
            replaceUrl(assistLink.getAttribute('href'));
            return;
        }

        const link = target.closest('.timeline-table a.node');
        if (!link) return;
        event.preventDefault();
        const requestId = ++requestSerial;
        link.setAttribute('aria-busy', 'true');
        requestPartial(link.href).then(data => {
            if (requestId !== requestSerial) return;
            applyResponse(data);
        }).catch(error => {
            if (requestId === requestSerial) showError(error);
        }).finally(() => {
            link.removeAttribute('aria-busy');
        });
    });

    const syncTargetUrl = () => {
        const select = document.querySelector('[data-chat-target]');
        if (!select) return;
        const params = new URLSearchParams(window.location.search);
        params.delete('assist');
        params.delete('new_layer');
        params.delete('new_point');
        if (select.value === 'new') {
            params.set('assist', 'new');
            const layer = document.querySelector('[name=new_layer]')?.value;
            const point = document.querySelector('[name=new_point]')?.value;
            if (layer) params.set('new_layer', layer);
            if (point) params.set('new_point', point);
        } else if (select.value !== '') {
            params.set('assist', select.value);
        }
        const query = params.toString();
        replaceUrl(query ? '?' + query : window.location.pathname);
    };

    document.addEventListener('change', event => {
        if (!(event.target instanceof Element)) return;
        if (event.target.matches('[data-chat-target]')) {
            syncNewTargetRow();
            syncTargetUrl();
        } else if (event.target.matches('[name=new_layer], [name=new_point]')) {
            syncTargetUrl();
        }
    });

    document.addEventListener('submit', event => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || !form.closest('#timeline, #node-editor, #chat')) return;
        event.preventDefault();
        const submitter = event.submitter;
        const body = new FormData(form);
        if (submitter && submitter.name) body.append(submitter.name, submitter.value);
        if (form.closest('#chat')) {
            const params = new URLSearchParams(window.location.search);
            body.delete('edit');
            body.delete('point');
            body.delete('layer');
            if (params.get('edit')) {
                body.set('edit', params.get('edit'));
            } else if (params.get('point') && params.get('layer')) {
                body.set('point', params.get('point'));
                body.set('layer', params.get('layer'));
            }
        }
        const requestId = ++requestSerial;
        if (submitter) {
            submitter.disabled = true;
            submitter.setAttribute('aria-busy', 'true');
        }
        if (form.querySelector('[name=action]')?.value === 'chat') {
            showStatus('AIが考えています…', false, form, true);
        }
        // shortcut: フォーム内の name="action" が form.action を隠すため属性から取得する
        requestPartial(form.getAttribute('action') || window.location.href, { method: 'POST', body }).then(data => {
            if (requestId !== requestSerial) return;
            hideStatus(form);
            applyResponse(data);
        }).catch(error => {
            if (requestId === requestSerial) showError(error, form);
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
