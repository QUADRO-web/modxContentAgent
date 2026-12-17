/* ContentAgent – Übersicht im Manager: Adresse, Verbindungen, Protokoll */
document.addEventListener('DOMContentLoaded', () => {
    const config = window.ContentAgentHome;
    const root = document.getElementById('contentagent-home');
    if (!config || !root) return;

    const t = (key, values = {}) => Object.entries(values).reduce((s, [k, v]) => s.replaceAll(`[[+${k}]]`, v), config.lang[key] ?? key);
    /** Element bauen. Texte landen immer als Text im Dokument, nie als HTML. */
    const el = (tag, props = {}, ...children) => {
        const node = Object.assign(document.createElement(tag), props);
        node.append(...children.filter((c) => c !== null && c !== ''));
        return node;
    };
    const dates = new Intl.DateTimeFormat(config.locale, { dateStyle: 'medium', timeStyle: 'short' });
    const date = (seconds) => (seconds ? dates.format(seconds * 1000) : t('never'));

    async function api(action, params = {}, post = false) {
        const url = new URL(config.connector, location.href);
        url.searchParams.set('action', action);
        if (!post) Object.entries(params).forEach(([k, v]) => url.searchParams.set(k, v));
        const response = await fetch(url, {
            method: post ? 'POST' : 'GET',
            headers: { 'X-ContentAgent-Token': config.token },
            body: post ? new URLSearchParams(params) : undefined,
        });
        if (!response.ok) throw new Error(t(response.status === 401 ? 'error_login' : 'error'));
        return response.json();
    }

    function table(columns, label) {
        const body = el('tbody');
        const head = el('tr', {}, ...columns.map((c) => el('th', { scope: 'col' }, c)));
        const node = el('div', { className: 'scroll' }, el('table', { ariaLabel: label }, el('thead', {}, head), body));
        return { node, body };
    }

    /* Verbinden */
    const address = el('input', { type: 'text', readOnly: true, value: config.mcp, ariaLabel: t('address') });
    address.addEventListener('focus', () => address.select());
    const copy = el('button', { type: 'button' }, t('copy'));
    copy.addEventListener('click', async () => {
        try {
            await navigator.clipboard.writeText(config.mcp);
        } catch {
            address.select();
            document.execCommand('copy');
        }
        copy.textContent = t('copied');
        setTimeout(() => { copy.textContent = t('copy'); }, 2000);
    });
    const connect = el('section', {}, el('h3', {}, t('connect')), el('p', {}, t('connect_intro')), el('div', { className: 'row' }, address, copy));

    /* Prüfung: dieselben Anfragen, die ein Agent stellt, ohne Cookies und gespeicherte Passwörter */
    if (config.all) {
        const results = el('ul', { ariaLive: 'polite' });
        const run = el('button', { type: 'button' }, t('check'));
        const report = (good, text) => results.append(el('li', { className: good ? '' : 'bad' }, el('span', {}, text)));
        run.addEventListener('click', async () => {
            run.disabled = true;
            results.replaceChildren();
            const local = ['localhost', '127.0.0.1'].includes(new URL(config.mcp).hostname);
            report(config.https || local, t(config.https ? 'check_https' : local ? 'check_https_local' : 'check_https_bad'));
            if (new URL(config.mcp).origin !== location.origin) {
                report(false, t('check_origin_bad', { expected: new URL(config.mcp).origin, actual: location.origin }));
            } else {
                const ask = (url, options = {}) => fetch(url, { credentials: 'omit', cache: 'no-store', ...options }).catch(() => null);
                const login = await ask(`${config.issuer}/.well-known/openid-configuration`);
                const issuer = login?.ok ? (await login.json().catch(() => ({}))).issuer : null;
                report(issuer === config.issuer, issuer === config.issuer ? t('check_login') : t('check_login_bad', { status: login?.status ?? '–' }));
                const open = await ask(config.mcp, { method: 'POST' });
                const asked = open?.status === 401 && (open.headers.get('WWW-Authenticate') ?? '').includes('resource_metadata');
                report(asked, asked ? t('check_mcp') : t('check_mcp_bad', { status: open?.status ?? '–' }));
                const signed = await ask(config.mcp, { method: 'POST', headers: { Authorization: 'Bearer test' } });
                const arrives = (signed?.headers.get('WWW-Authenticate') ?? '').includes('invalid_token');
                report(arrives, t(arrives ? 'check_header' : 'check_header_bad'));
            }
            run.disabled = false;
        });
        connect.append(el('div', { className: 'row' }, run), results);
    }

    /* Verbindungen */
    const connections = table([t('app'), ...(config.all ? [t('user')] : []), t('since'), t('used'), ''], t('connections'));
    const connectionsNote = el('p', { className: 'empty', hidden: true });
    async function loadConnections() {
        try {
            const rows = (await api('connections')).connections;
            connections.node.hidden = !rows.length;
            connectionsNote.className = 'empty';
            connectionsNote.hidden = rows.length > 0;
            connectionsNote.textContent = t('connections_empty');
            connections.body.replaceChildren(...rows.map((row) => {
                const button = el('button', { type: 'button', className: 'danger' }, t('revoke'));
                button.addEventListener('click', async () => {
                    if (!confirm(t('revoke_confirm', { app: row.app, user: row.user }))) return;
                    button.disabled = true;
                    try {
                        await api('revoke', { id: row.id }, true);
                    } catch (error) {
                        alert(error.message);
                    }
                    loadConnections();
                });
                return el('tr', {},
                    el('td', {}, row.app, el('small', {}, row.host)),
                    ...(config.all ? [el('td', {}, row.user)] : []),
                    el('td', { className: 'time' }, date(row.created)),
                    el('td', { className: 'time' }, date(row.used)),
                    el('td', { className: 'action' }, button));
            }));
        } catch (error) {
            connections.node.hidden = true;
            connectionsNote.hidden = false;
            connectionsNote.className = 'error';
            connectionsNote.textContent = error.message;
        }
    }

    /* Protokoll */
    const show = el('select', { ariaLabel: t('show') }, ...['changes', 'errors', 'all'].map((v) => el('option', { value: v }, t(`show_${v}`))));
    const user = el('select', { ariaLabel: t('user'), hidden: !config.all }, el('option', { value: 0 }, t('all_users')), ...Object.entries(config.users).map(([id, name]) => el('option', { value: id }, name)));
    const log = table([t('time'), ...(config.all ? [t('user')] : []), t('action'), t('page'), t('summary')], t('log'));
    const logNote = el('p', { className: 'empty', hidden: true });
    const more = el('button', { type: 'button', className: 'more', hidden: true }, t('more'));
    let last = 0;
    let run = 0;
    async function loadLog(append) {
        const current = ++run; // Antworten auf ältere Filter verwerfen
        more.disabled = true;
        try {
            const data = await api('log', { show: show.value, user: user.value, before: append ? last : 0 });
            if (current !== run) return;
            const rows = data.entries.map((e) => el('tr', {},
                el('td', { className: 'time' }, date(e.time)),
                ...(config.all ? [el('td', {}, e.user)] : []),
                el('td', {}, t(`tool_${e.tool}`), el('small', {}, e.app)),
                el('td', {}, e.page ? el('a', { href: config.pageUrl + e.page }, e.title || `#${e.page}`) : ''),
                el('td', { className: 'summary' }, e.status === 'ok' ? '' : el('b', {}, `${t(`status_${e.status}`)} `), e.summary ?? '')));
            if (append) log.body.append(...rows); else log.body.replaceChildren(...rows);
            last = data.entries.at(-1)?.id ?? last;
            more.hidden = !data.more;
            logNote.className = 'empty';
            logNote.textContent = t('log_empty');
            logNote.hidden = log.body.children.length > 0;
            log.node.hidden = !logNote.hidden;
        } catch (error) {
            if (current !== run) return;
            logNote.className = 'error';
            logNote.textContent = error.message;
            logNote.hidden = false;
        }
        more.disabled = false;
    }
    show.addEventListener('change', () => loadLog(false));
    user.addEventListener('change', () => loadLog(false));
    more.addEventListener('click', () => loadLog(true));

    root.append(
        connect,
        el('section', {}, el('h3', {}, t('connections')), el('p', {}, t(config.all ? 'connections_intro_all' : 'connections_intro')), connections.node, connectionsNote),
        el('section', {}, el('h3', {}, t('log')), el('div', { className: 'row' }, show, user), log.node, logNote, more),
    );
    loadConnections();
    loadLog(false);
});
