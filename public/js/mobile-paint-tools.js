(function () {
    const byId = id => document.getElementById(id);
    async function request(url, options = {}) {
        const response = await fetch(url, {credentials: 'same-origin', ...options, headers: {
            Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest',
            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '', ...options.headers,
        }});
        const data = await response.json().catch(() => ({}));
        if (!response.ok) throw new Error(Object.values(data.errors || {}).flat()[0] || data.message || 'Request failed.');
        if (Number.isInteger(data.documents_count)) {
            document.querySelectorAll('[data-paint-document-count]').forEach(node => node.textContent = data.documents_count);
        }
        return data;
    }
    function notifyError(error) { window.showNotification?.(error.message || String(error), 'error', 4000); }

    const documents = byId('mobilePaintDocumentsModal');
    if (documents) {
        document.body.appendChild(documents);
        const select = byId('mobilePaintAircraft'), list = byId('mobilePaintDocumentList');
        const status = byId('mobilePaintDocumentStatus'), preview = byId('mobilePaintDocumentPreview');
        const open = byId('mobilePaintDocumentOpen'), name = byId('mobilePaintDocumentName');
        const base = documents.dataset.aircraftUrl;
        const addFiles = byId('mobilePaintAddFiles'), takePhoto = byId('mobilePaintTakePhoto');
        const files = byId('mobilePaintFiles'), camera = byId('mobilePaintCamera');
        let version = 0, uploading = false;
        function uploadControls(loading = false) {
            addFiles.disabled = takePhoto.disabled = loading || uploading || select.disabled || !select.value;
        }
        function resetPreview() {
            preview.textContent = 'Select a document to preview.';
            name.textContent = 'Preview'; open.hidden = true; open.removeAttribute('href');
        }
        function show(item) {
            name.textContent = item.name; name.title = item.name;
            open.href = item.url; open.hidden = false;
            const node = document.createElement(item.mime === 'application/pdf' ? 'iframe' : 'img');
            node.title = item.name; node.alt = item.name; node.src = item.url;
            if (node.tagName === 'IMG') node.addEventListener('error', () => {
                if (preview.contains(node)) preview.textContent = 'Unable to load the image. Tap Open to retry.';
            });
            preview.replaceChildren(node);
        }
        async function loadFiles() {
            const current = ++version, id = select.value;
            uploadControls(true);
            resetPreview(); list.replaceChildren(); status.textContent = id ? 'Loading documents…' : 'No aircraft available.';
            if (!id) return;
            try {
                const data = await request(`${base}/${id}/files`);
                if (version !== current) return;
                status.textContent = data.items.length ? '' : 'No documents for this aircraft.';
                data.items.forEach(item => {
                    const button = document.createElement('button'); button.type = 'button'; button.className = 'btn btn-outline-info btn-sm';
                    const title = document.createElement('span'); title.textContent = item.name;
                    const meta = document.createElement('small'); meta.className = 'text-secondary';
                    meta.textContent = `${item.mime === 'application/pdf' ? 'PDF' : 'Image'} · ${Math.max(1, Math.round(item.size / 1024))} KB · ${item.date}`;
                    button.append(title, meta); button.addEventListener('click', () => show(item)); list.append(button);
                });
            } catch (error) { if (version === current) { status.textContent = error.message; notifyError(error); } }
            finally { if (version === current) uploadControls(); }
        }
        documents.addEventListener('show.bs.modal', async () => {
            const current = ++version, selected = select.value;
            select.disabled = true; resetPreview(); list.replaceChildren(); status.textContent = 'Loading aircraft…';
            uploadControls(true);
            try {
                const data = await request(base);
                if (version !== current) return;
                select.replaceChildren(new Option('Select aircraft…', ''));
                data.items.forEach(item => select.add(new Option(item.name, item.id)));
                select.value = data.items.some(item => String(item.id) === selected) ? selected : String(data.items[0]?.id || '');
                select.disabled = false; await loadFiles();
            } catch (error) { if (version === current) { status.textContent = error.message; notifyError(error); } }
        });
        documents.addEventListener('hidden.bs.modal', () => { version++; resetPreview(); });
        documents.addEventListener('hide.bs.modal', event => {
            if (uploading) { event.preventDefault(); notifyError('Please wait for the upload to finish.'); }
        });
        select.addEventListener('change', loadFiles);
        addFiles.addEventListener('click', () => files.click());
        takePhoto.addEventListener('click', () => camera.click());
        async function upload(selected) {
            if (uploading || !select.value || !selected.length) return;
            const id = select.value, aircraftName = select.selectedOptions[0].textContent;
            uploading = true; select.disabled = true; uploadControls();
            let saved = 0;
            const errors = [];
            try {
                for (const [index, file] of Array.from(selected).entries()) {
                    status.textContent = `Uploading ${index + 1} of ${selected.length} to ${aircraftName}…`;
                    try {
                        if (!/\.(pdf|jpe?g|png|webp)$/i.test(file.name) || file.size > 20 * 1024 * 1024) {
                            throw new Error('Use PDF, JPG, PNG or WebP, up to 20 MB per file.');
                        }
                        const body = new FormData(); body.append('file', file);
                        await request(`${base}/${id}/files`, {method: 'POST', body});
                        saved++;
                    } catch (error) { errors.push(`${file.name}: ${error.message}`); }
                }
                await loadFiles();
                const message = `${saved} file(s) added to ${aircraftName}.${errors.length ? ' ' + errors.join(' ') : ''}`;
                status.textContent = message;
                window.showNotification?.(message, errors.length ? 'error' : 'success', 5000);
            } finally {
                files.value = ''; camera.value = ''; uploading = false; select.disabled = false; uploadControls();
            }
        }
        files.addEventListener('change', () => upload(files.files));
        camera.addEventListener('change', () => upload(camera.files));
    }

    const table = byId('js-mobile-paint-table'), queueModal = byId('mobilePaintQueueModal');
    const canManage = table?.dataset.canManageQueue === '1' && !!queueModal;
    let selectedWo = null, saving = false;
    window.renderMobilePaintQueueControls = function () {
        if (!table) return;
        const groups = new Map();
        table.querySelectorAll('tr.js-paint-row').forEach(row => {
            if (!groups.has(row.dataset.woId)) groups.set(row.dataset.woId, []);
            groups.get(row.dataset.woId).push(row);
            row.querySelector('.js-queue-cell')?.replaceChildren();
        });
        groups.forEach(rows => {
            const row = rows.find(item => item.style.display !== 'none');
            if (!row) return;
            const position = Number(row.dataset.queuePos || 0), cell = row.querySelector('.js-queue-cell');
            if (!cell) return;
            const fullyClosed = rows.every(item => item.dataset.startYmd && item.dataset.finishYmd);
            if (!canManage || (fullyClosed && !position)) { cell.textContent = position ? String(position).padStart(2, '0') : '—'; return; }
            const button = document.createElement('button'); button.type = 'button';
            button.className = 'btn btn-outline-info mobile-paint-priority-button';
            button.textContent = position ? String(position).padStart(2, '0') : '+';
            button.setAttribute('aria-label', `Queue priority for WO${row.dataset.woNumber}`);
            button.addEventListener('click', () => {
                selectedWo = Number(row.dataset.woId);
                byId('mobilePaintQueueWo').textContent = `WO${row.dataset.woNumber}`;
                byId('mobilePaintQueuePosition').value = position || 1;
                byId('mobilePaintQueueRemove').hidden = !position;
                byId('mobilePaintQueueError').textContent = '';
                bootstrap.Modal.getOrCreateInstance(queueModal).show();
            }); cell.append(button);
        });
    };
    if (canManage) {
        document.body.appendChild(queueModal);
        const form = byId('mobilePaintQueueForm'), errorNode = byId('mobilePaintQueueError');
        function lock(value) { saving = value; form.querySelectorAll('button,input').forEach(node => node.disabled = value); }
        queueModal.addEventListener('hide.bs.modal', event => { if (saving) event.preventDefault(); });
        async function save(position) {
            if (saving || !selectedWo) return;
            lock(true); errorNode.textContent = '';
            try {
                const data = await request(queueModal.dataset.positionUrl, {method: 'POST', headers: {'Content-Type': 'application/json'},
                    body: JSON.stringify({workorder_id: selectedWo, position})});
                if (data.success !== true) throw new Error(data.message || 'Could not save queue priority.');
                window.location.reload();
            } catch (error) { errorNode.textContent = error.message; notifyError(error); }
            finally { lock(false); }
        }
        form.addEventListener('submit', event => { event.preventDefault(); if (form.reportValidity()) save(Number(byId('mobilePaintQueuePosition').value)); });
        byId('mobilePaintQueueRemove').addEventListener('click', async () => {
            if (saving) return;
            if (typeof window.confirmDialog !== 'function') { notifyError('Confirmation is unavailable. Nothing was changed.'); return; }
            lock(true);
            try {
                const ok = await window.confirmDialog({title: 'Remove from queue?', message: 'Remove this workorder from the Paint queue?', okText: 'Remove', cancelText: 'Cancel', danger: true});
                lock(false); if (ok) await save(0);
            } catch (error) { lock(false); notifyError(error); }
        });
    }
    window.renderMobilePaintQueueControls();
})();
