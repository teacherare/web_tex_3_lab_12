(() => {
    const root = document.querySelector('[data-chatbot]');
    if (!root) return;

    const find = name => root.querySelector('[data-chat-' + name + ']');
    const panel = find('panel');
    const opener = find('open');
    const openerLabel = opener.getAttribute('aria-label');
    const form = find('form');
    const input = form.querySelector('textarea');
    const submit = form.querySelector('[type=submit]');
    const messages = find('messages');
    const thread = find('thread');
    const retry = find('retry');
    const cancel = find('cancel-button');
    const grip = find('resize');
    const allowedLinks = new Set(JSON.parse(root.dataset.links));
    const windowKey = 'portfolio-chatbot-window';
    const seenKey = 'portfolio-chatbot-seen';
    const submissionKey = 'portfolio-chatbot-submission';
    const interval = 750;
    let pending = null;
    let timer;
    let handoffTimer;
    let loading = null;
    let mutating = false;
    let retryAction = null;
    let latestAnswer = null;
    let settings = {};

    function readPreference(key) {
        try { return localStorage.getItem(key); } catch { return null; }
    }

    function savePreference(key, value) {
        try { localStorage.setItem(key, value); } catch { /* Storage may be disabled. */ }
    }

    function handoff() {
        try {
            const marker = JSON.parse(sessionStorage.getItem(submissionKey));
            return marker?.expires > Date.now() ? marker : null;
        } catch { return null; }
    }

    function rememberHandoff(id) {
        try {
            if (id) sessionStorage.setItem(submissionKey, JSON.stringify({id, expires: Date.now() + 8000}));
            else sessionStorage.removeItem(submissionKey);
        } catch { /* The server can still recover an accepted request. */ }
    }

    try { settings = JSON.parse(readPreference(windowKey)) || {}; } catch { /* Use default dimensions. */ }
    if (typeof settings !== 'object' || Array.isArray(settings)) settings = {};
    if (!settings.mode) settings.mode = readPreference('portfolio-chatbot-open') === '1' ? 'normal' : 'closed';

    function scroll() {
        thread.scrollTop = thread.scrollHeight;
    }

    function renderText(element, text, allowLinks) {
        element.replaceChildren();
        for (const part of text.split(/(https?:\/\/[^\s<>()\[\]"]+)/giu)) {
            const url = part.replace(/[.,!?;]+$/, '');
            if (allowLinks && allowedLinks.has(url.split(/[?#]/, 1)[0])) {
                const link = document.createElement('a');
                link.href = url;
                link.target = '_blank';
                link.rel = 'noopener noreferrer';
                link.textContent = url;
                element.append(link, part.slice(url.length));
            } else {
                element.append(document.createTextNode(part));
            }
        }
    }

    function addMessage(role, text) {
        const bubble = document.createElement('p');
        bubble.className = 'portfolio-chat-bubble';
        bubble.dataset.role = role;
        renderText(bubble, text, role === 'assistant');
        messages.append(bubble);
        find('welcome').hidden = true;
        scroll();
        return bubble;
    }

    function status(text = '', action = null) {
        find('error').textContent = text;
        retryAction = action;
        retry.hidden = action === null;
    }

    function busy() {
        const waiting = pending !== null;
        submit.disabled = waiting || mutating || loading !== null;
        cancel.hidden = !waiting;
        cancel.disabled = mutating;
        find('reset').disabled = mutating || loading !== null;
        find('working').hidden = !waiting && !mutating;
        const queued = pending?.status === 'queued';
        find('queued-label').hidden = !queued;
        find('working-label').hidden = queued;
        thread.setAttribute('aria-busy', String(waiting || mutating));
    }

    function updateUnread() {
        if (latestAnswer && !panel.hidden && !document.hidden) savePreference(seenKey, latestAnswer);
        const unread = latestAnswer && latestAnswer !== readPreference(seenKey) && (panel.hidden || document.hidden);
        find('unread').hidden = !unread;
        opener.setAttribute('aria-label', unread ? opener.dataset.unreadLabel : openerLabel);
    }

    function setMode(mode) {
        settings.mode = mode;
        panel.hidden = mode !== 'normal' && mode !== 'maximized';
        panel.toggleAttribute('data-maximized', mode === 'maximized');
        find('maximize').hidden = mode === 'maximized';
        find('restore').hidden = mode !== 'maximized';
        opener.hidden = mode === 'maximized';
        opener.setAttribute('aria-expanded', String(!panel.hidden));
        updateUnread();
        scroll();
        savePreference(windowKey, JSON.stringify(settings));
    }

    function setSize(width, height) {
        if (Number.isFinite(width) && width > 0) panel.style.setProperty('--chat-width', width + 'px');
        if (Number.isFinite(height) && height > 0) panel.style.setProperty('--chat-height', height + 'px');
    }

    function failure(response) {
        const error = new Error(({429: root.dataset.limited, 419: root.dataset.expired, 422: root.dataset.invalid, 409: root.dataset.busy})[response.status] || root.dataset.failed);
        error.status = response.status;
        return error;
    }

    async function request(url, body, keepalive = false) {
        const response = await fetch(url, {
            credentials: 'same-origin',
            cache: 'no-store',
            keepalive,
            method: body === undefined ? 'GET' : 'POST',
            headers: {'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': root.dataset.token},
            body: body === undefined ? undefined : JSON.stringify(body),
        });
        if (!response.ok) throw failure(response);
        return response.json();
    }

    function submissionId() {
        if (crypto.randomUUID) return crypto.randomUUID();
        return '10000000-1000-4000-8000-100000000000'.replace(/[018]/g, digit =>
            (Number(digit) ^ (crypto.getRandomValues(new Uint8Array(1))[0] & (15 >> (Number(digit) / 4)))).toString(16)
        );
    }

    function stopPolling() {
        clearTimeout(timer);
        pending = null;
        busy();
    }

    function appendReply(task, text) {
        if (!text) return;
        task.text += text;
        task.bubble ??= addMessage('assistant', '');
        renderText(task.bubble, task.text, true);
        scroll();
    }

    function terminal(task, {status: result, reason}) {
        stopPolling();
        if (result === 'completed') {
            latestAnswer = task.id;
            updateUnread();
            refresh();
        } else if (result === 'failed' || result === 'incomplete') {
            const message = reason === 'queue_timeout' ? root.dataset.queueTimeout
                : (result === 'incomplete' ? root.dataset.incomplete : root.dataset.failed);
            status(message,
                () => send(task.message, submissionId(), true));
        } else {
            refresh();
        }
    }

    function show(data) {
        stopPolling();
        status();
        latestAnswer = data.latest_answer;
        messages.replaceChildren();
        find('welcome').hidden = data.messages.length > 0;
        data.messages.forEach(({role, content}) => addMessage(role, content));
        updateUnread();
        clearTimeout(handoffTimer);
        const marker = handoff();
        if (marker?.id === data.submission_id) {
            rememberHandoff(null);
        } else if (marker && !mutating && !data.task) {
            handoffTimer = setTimeout(refresh, interval);
        }

        const item = data.task;
        if (!item || item.status === 'cancelled') return;
        addMessage('user', item.message);
        const task = {id: item.id, status: item.status, message: item.message, cursor: item.cursor, text: '', errors: 0};
        appendReply(task, item.text);
        if (item.status === 'queued' || item.status === 'running') {
            pending = task;
            schedule(task);
        } else {
            terminal(task, item);
        }
    }

    function refresh() {
        if (loading) return loading;
        loading = request(root.dataset.history)
            .then(show)
            .catch(error => status(error.status ? error.message : root.dataset.failed, refresh))
            .finally(() => {
                loading = null;
                busy();
            });
        busy();
        return loading;
    }

    function schedule(task, delay = interval) {
        clearTimeout(timer);
        timer = setTimeout(() => poll(task), delay);
    }

    async function poll(task) {
        if (pending !== task) return;
        try {
            const url = new URL(root.dataset.status.replace('__id__', task.id));
            url.searchParams.set('cursor', task.cursor);
            const result = await request(url);
            if (pending !== task) return;
            task.errors = 0;
            task.cursor = result.cursor;
            task.status = result.status;
            appendReply(task, result.text);
            if (result.status === 'queued' || result.status === 'running') {
                busy();
                schedule(task);
            } else {
                terminal(task, result);
            }
        } catch (error) {
            if (pending !== task) return;
            if (error.status === 404) {
                stopPolling();
                refresh();
            } else if (!error.status && ++task.errors <= 3) {
                schedule(task, interval * 2);
            } else {
                stopPolling();
                status(error.status ? error.message : root.dataset.failed, refresh);
            }
        }
    }

    async function send(message, id = submissionId(), replacePrevious = false) {
        if (!message || pending || mutating || loading) return;
        mutating = true;
        clearTimeout(handoffTimer);
        rememberHandoff(id);
        status();
        busy();

        try {
            const result = await request(root.dataset.send, {message, submission_id: id}, true);
            rememberHandoff(null);
            input.value = '';
            if (result.status !== 'queued' || replacePrevious) {
                await refresh();
                return;
            }

            addMessage('user', message);
            pending = {id: result.id, status: result.status, cursor: 0, message, text: '', errors: 0};
            schedule(pending);
        } catch (error) {
            if (error.status) rememberHandoff(null);
            if (error.status === 409) {
                await refresh();
            } else {
                status(error.status ? error.message : root.dataset.failed, () => send(message, error.status === 503 ? submissionId() : id, true));
            }
        } finally {
            mutating = false;
            busy();
        }
    }

    async function mutate(url) {
        if (mutating || loading) return;
        mutating = true;
        busy();
        try {
            await request(url, {});
            rememberHandoff(null);
            stopPolling();
            await refresh();
        } catch (error) {
            status(error.status ? error.message : root.dataset.failed, () => mutate(url));
        } finally {
            mutating = false;
            busy();
        }
    }

    opener.addEventListener('click', () => {
        setMode(panel.hidden ? (settings.mode === 'minimized' && settings.restoreMax ? 'maximized' : 'normal') : 'closed');
        if (!panel.hidden) input.focus();
    });
    find('maximize').addEventListener('click', () => {
        setMode('maximized');
        find('restore').focus();
    });
    find('restore').addEventListener('click', () => {
        setMode('normal');
        find('maximize').focus();
    });
    find('minimize').addEventListener('click', () => {
        settings.restoreMax = settings.mode === 'maximized';
        setMode('minimized');
        opener.focus();
    });
    find('close').addEventListener('click', () => {
        setMode('closed');
        opener.focus();
    });
    find('reset').addEventListener('click', () => mutate(root.dataset.reset));
    cancel.addEventListener('click', () => {
        if (pending) mutate(root.dataset.cancel.replace('__id__', pending.id));
    });
    retry.addEventListener('click', () => retryAction?.());
    form.addEventListener('submit', event => {
        event.preventDefault();
        send(input.value.trim());
    });
    root.querySelectorAll('[data-chat-question]').forEach(button => button.addEventListener('click', () => {
        input.value = button.textContent.trim();
        input.focus();
    }));

    grip.addEventListener('pointerdown', event => {
        if (event.button !== 0 || settings.mode !== 'normal') return;
        event.preventDefault();
        grip.setPointerCapture(event.pointerId);
        const {width, height} = panel.getBoundingClientRect();
        const {clientX, clientY} = event;

        function move(pointer) {
            if (pointer.pointerId !== event.pointerId) return;
            setSize(Math.max(1, width + clientX - pointer.clientX), Math.max(1, height + clientY - pointer.clientY));
            scroll();
        }

        grip.addEventListener('pointermove', move);
        grip.addEventListener('lostpointercapture', () => {
            grip.removeEventListener('pointermove', move);
            const size = panel.getBoundingClientRect();
            settings.width = Math.round(size.width);
            settings.height = Math.round(size.height);
            setSize(settings.width, settings.height);
            savePreference(windowKey, JSON.stringify(settings));
        }, {once: true});
    });

    document.addEventListener('visibilitychange', updateUnread);
    window.addEventListener('storage', event => {
        if (event.key === seenKey) updateUnread();
    });
    window.addEventListener('pageshow', event => {
        if (event.persisted) refresh();
    });

    setSize(settings.width, settings.height);
    setMode(settings.mode);
    refresh();
})();
