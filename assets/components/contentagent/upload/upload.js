/* ContentAgent – Upload-Seite: Bilder nacheinander senden, Fortschritt zeigen */
(() => {
    const $ = (id) => document.getElementById(id);
    const token = location.hash.slice(1);
    const queue = [];
    let info = null;
    let uploaded = 0;
    let busy = false;
    let closed = false;

    const notice = (text, kind = '') => {
        $('notice').textContent = text;
        $('notice').className = 'notice ' + kind;
        $('notice').hidden = !text;
    };
    const number = (value) => value.toLocaleString('de-DE', { maximumFractionDigits: 1 });
    const size = (bytes) => bytes >= 1048576 ? `${number(bytes / 1048576)} MB` : `${Math.max(1, Math.round(bytes / 1024))} KB`;

    function send(action, file, onProgress) {
        return new Promise((resolve) => {
            const request = new XMLHttpRequest();
            request.open('POST', `${location.pathname}?action=${action}`);
            request.setRequestHeader('X-Upload-Token', token);
            request.responseType = 'json';
            request.onload = () => resolve({ ok: request.status === 200 && request.response, data: request.response || { message: 'Der Server hat nicht richtig geantwortet. Bitte noch einmal versuchen.' } });
            request.onerror = () => resolve({ ok: false, data: { message: 'Keine Verbindung zum Server. Bitte noch einmal versuchen.' } });
            if (onProgress) {
                request.upload.onprogress = (event) => onProgress(event.loaded / event.total);
            }
            let body = null;
            if (file) {
                body = new FormData();
                body.append('file', file, file.name);
            }
            request.send(body);
        });
    }

    function row(name, file) {
        const item = document.createElement('li');
        const thumb = document.createElement(file ? 'img' : 'span');
        thumb.className = 'thumb';
        if (file) {
            thumb.alt = '';
            thumb.onload = () => URL.revokeObjectURL(thumb.src);
            thumb.onerror = () => {
                const empty = document.createElement('span');
                empty.className = 'thumb';
                URL.revokeObjectURL(thumb.src);
                thumb.replaceWith(empty);
            };
            thumb.src = URL.createObjectURL(file);
        }
        const part = (className, text) => {
            const element = document.createElement('span');
            element.className = className;
            element.textContent = text;
            return element;
        };
        item.append(thumb, part('name', name), part('state', 'Wartet'), part('mark', ''));
        $('list').append(item);
        return item;
    }

    function finishRow(item, kind, state, mark) {
        item.className = kind;
        item.querySelector('.state').textContent = state;
        item.querySelector('.mark').textContent = mark;
    }

    function showUploaded(item, data) {
        finishRow(item, data.warning ? 'ok warn' : 'ok', data.warning || `${data.width} × ${data.height} px · ${size(data.size)}`, 'Hochgeladen');
    }

    function update() {
        const full = uploaded >= info.max_files;
        $('count').textContent = `${uploaded} von ${info.max_files} ${info.max_files === 1 ? 'Bild' : 'Bildern'}`;
        $('done').disabled = busy || !uploaded;
        $('input').disabled = full;
        $('drop').classList.toggle('full', full);
    }

    function close(text, kind) {
        closed = true;
        queue.length = 0;
        $('form').hidden = true;
        notice(text, kind);
        $('notice').tabIndex = -1;
        $('notice').focus();
    }

    async function work() {
        if (busy) {
            return;
        }
        busy = true;
        update();
        while (queue.length && !closed) {
            const { file, item } = queue.shift();
            if (uploaded >= info.max_files) {
                finishRow(item, 'bad', `Es sind höchstens ${info.max_files} Bilder möglich.`, 'Nicht hochgeladen');
                continue;
            }
            if (file.size > info.max_bytes) {
                finishRow(item, 'bad', `Zu groß (${size(file.size)}), erlaubt sind ${size(info.max_bytes)}.`, 'Nicht hochgeladen');
                continue;
            }
            const progress = document.createElement('progress');
            progress.max = 1;
            progress.value = 0;
            progress.setAttribute('aria-label', `${file.name} wird hochgeladen`);
            item.querySelector('.state').replaceChildren(progress);
            const { ok, data } = await send('file', file, (value) => {
                progress.value = value;
                if (value === 1) {
                    item.querySelector('.state').textContent = 'Wird verarbeitet …';
                }
            });
            if (ok) {
                uploaded++;
                showUploaded(item, data);
            } else if (data.closed) {
                close(data.message, 'bad');
            } else {
                finishRow(item, 'bad', data.message, 'Nicht hochgeladen');
            }
            update();
        }
        busy = false;
        update();
    }

    function add(files) {
        for (const file of files) {
            queue.push({ file, item: row(file.name, file) });
        }
        work();
    }

    async function start() {
        if (!token) {
            return notice('Dieser Link ist unvollständig. Bitte kopiere ihn ganz, einschließlich des Teils nach dem #.', 'bad');
        }
        const { ok, data } = await send('status');
        if (!ok) {
            return notice(data.message, 'bad');
        }
        info = data;
        document.title = `Bilder hochladen – ${info.site}`;
        $('site').textContent = info.site;
        $('target').textContent = (info.field ? `Für das Feld „${info.field}“ · ` : '') + `als ${info.user}`;
        $('target').hidden = false;
        $('input').accept = info.types.map((type) => `.${type}`).concat(info.types.includes('jpg') ? ['.jpeg'] : []).join(',');
        $('input').multiple = info.max_files > 1;
        $('limits').textContent = `${info.types.join(', ').toUpperCase()} · höchstens ${size(info.max_bytes)} je Bild`
            + (info.minimum ? `\nEmpfohlen: mindestens ${info.minimum[0]} × ${info.minimum[1]} px` : '');
        for (const file of info.files) {
            uploaded++;
            showUploaded(row(file.name), file);
        }
        notice('');
        $('form').hidden = false;
        update();
    }

    $('input').addEventListener('change', (event) => {
        add([...event.target.files]);
        event.target.value = '';
    });
    for (const type of ['dragenter', 'dragover', 'dragleave', 'drop']) {
        window.addEventListener(type, (event) => {
            event.preventDefault();
            $('drop').classList.toggle('over', type === 'dragenter' || type === 'dragover');
            if (type === 'drop' && info && !closed && !$('input').disabled) {
                add([...event.dataTransfer.files]);
            }
        });
    }
    $('done').addEventListener('click', async () => {
        $('done').disabled = true;
        const { ok, data } = await send('done');
        if (ok) {
            close(`Fertig, ${uploaded === 1 ? 'das Bild ist' : `${uploaded} Bilder sind`} auf der Website. Geh zurück in den Chat und sag Bescheid, dass du fertig bist.`, 'ok');
        } else if (data.closed) {
            close(data.message, 'bad');
        } else {
            notice(data.message, 'bad');
            update();
        }
    });
    window.addEventListener('beforeunload', (event) => {
        if (busy) {
            event.preventDefault();
        }
    });
    start();
})();
