(function () {
    const modal = document.getElementById('paintDocumentsModal');
    if (!modal) return;
    // Keep the dialog outside the page's bounded scroll containers.
    document.body.appendChild(modal);
    const el = id => document.getElementById(id);
    const select = el('paintDocumentAircraft'), form = el('paintAircraftForm');
    const name = el('paintAircraftName'), status = el('paintDocumentStatus');
    const drop = el('paintDocumentDrop'), files = el('paintDocumentFiles');
    const list = el('paintDocumentList'), preview = el('paintDocumentPreview');
    const open = el('paintDocumentOpen'), heading = el('paintDocumentPreviewName');
    const base = modal.dataset.aircraftUrl;
    let aircraft = [], busy = false, editId = null, generation = 0, currentDocument = null;

    function message(text, error = false, notify = false) {
        status.textContent = text;
        status.classList.toggle('text-danger', error);
        if ((error || notify) && typeof window.showNotification === 'function') {
            window.showNotification(text, error ? 'error' : 'success', 4000);
        }
    }
    function controls() {
        select.disabled = busy;
        el('paintAircraftAdd').disabled = busy;
        el('paintAircraftRename').disabled = busy || !select.value;
        drop.disabled = busy || !select.value;
        form.querySelectorAll('input, button').forEach(node => node.disabled = busy);
        list.querySelectorAll('[data-delete]').forEach(node => node.disabled = busy);
    }
    async function request(url, options = {}) {
        const response = await fetch(url, {
            credentials: 'same-origin', ...options,
            headers: {Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '', ...options.headers},
        });
        const data = await response.json().catch(() => ({}));
        if (!response.ok) throw new Error(Object.values(data.errors || {}).flat()[0] || data.message || 'Unable to complete the request.');
        if (Number.isInteger(data.documents_count)) {
            document.querySelectorAll('[data-paint-document-count]').forEach(node => node.textContent = data.documents_count);
        }
        return data;
    }
    function resetPreview() {
        currentDocument = null;
        heading.textContent = 'Preview';
        preview.textContent = 'Select a document to preview.';
        open.hidden = true;
        open.removeAttribute('href');
    }
    function showDocument(item) {
        currentDocument = item.id;
        heading.textContent = item.name;
        open.href = item.url;
        open.hidden = false;
        const node = document.createElement(item.mime === 'application/pdf' ? 'iframe' : 'img');
        node.title = item.name;
        if (node.tagName === 'IMG') {
            node.alt = item.name;
            node.addEventListener('error', () => { preview.textContent = 'Unable to load the image. Use Open to retry.'; });
        }
        node.src = item.url;
        preview.replaceChildren(node);
    }
    function renderAircraft(selected) {
        aircraft.sort((a, b) => a.name.localeCompare(b.name));
        select.replaceChildren(new Option(aircraft.length ? 'Select aircraft…' : 'Add an aircraft to begin', ''));
        aircraft.forEach(item => select.add(new Option(item.name, String(item.id))));
        select.value = String(selected || '');
        controls();
    }
    function renderDocuments(items) {
        list.replaceChildren();
        if (!items.length) { list.textContent = 'No documents yet. Drop files above to add them.'; return; }
        items.forEach(item => {
            const row = document.createElement('div');
            row.className = 'paint-document-item';
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'btn btn-outline-info paint-document-select';
            const label = document.createElement('span');
            label.textContent = item.name;
            const meta = document.createElement('small');
            meta.className = 'text-secondary';
            meta.textContent = `${item.mime === 'application/pdf' ? 'PDF' : 'Image'} · ${Math.max(1, Math.round(item.size / 1024))} KB · ${item.date}`;
            button.append(label, meta);
            button.addEventListener('click', () => showDocument(item));
            const remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'btn btn-outline-danger btn-sm';
            remove.textContent = '×';
            remove.title = `Delete ${item.name}`;
            remove.setAttribute('aria-label', remove.title);
            remove.dataset.delete = item.id;
            remove.addEventListener('click', () => deleteDocument(item));
            row.append(button, remove);
            list.append(row);
        });
        controls();
    }
    async function loadDocuments() {
        const version = ++generation, id = select.value;
        resetPreview();
        list.textContent = id ? 'Loading documents…' : 'Select or add an aircraft.';
        if (!id) return;
        try {
            const data = await request(`${base}/${id}/files`);
            if (version !== generation || id !== select.value) return;
            renderDocuments(data.items);
        } catch (error) {
            if (version === generation) { list.textContent = 'Documents could not be loaded.'; message(error.message, true); }
        }
    }
    modal.addEventListener('show.bs.modal', async () => {
        const selected = select.value;
        busy = true; controls(); message('Loading aircraft…');
        try {
            const data = await request(base);
            aircraft = data.items;
            renderAircraft(aircraft.some(item => String(item.id) === selected) ? selected : aircraft[0]?.id);
            message('');
            await loadDocuments();
        } catch (error) { message(error.message, true); }
        finally { busy = false; controls(); }
    });
    modal.addEventListener('hidden.bs.modal', () => { form.hidden = true; resetPreview(); });
    select.addEventListener('change', () => { form.hidden = true; message(''); controls(); loadDocuments(); });
    function editAircraft(rename) {
        editId = rename ? select.value : null;
        name.value = rename ? aircraft.find(item => String(item.id) === editId)?.name || '' : '';
        form.hidden = false;
        name.focus();
    }
    el('paintAircraftAdd').addEventListener('click', () => editAircraft(false));
    el('paintAircraftRename').addEventListener('click', () => editAircraft(true));
    el('paintAircraftCancel').addEventListener('click', () => { form.hidden = true; });
    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (busy) return;
        const value = name.value.trim();
        if (!value) { message('Enter an aircraft name.', true); return; }
        busy = true; controls(); message('Saving aircraft…');
        try {
            const item = await request(editId ? `${base}/${editId}` : base, {
                method: editId ? 'PATCH' : 'POST', headers: {'Content-Type': 'application/json'}, body: JSON.stringify({name: value}),
            });
            aircraft = aircraft.filter(old => old.id !== item.id).concat(item);
            renderAircraft(item.id);
            form.hidden = true;
            message('Aircraft saved.', false, true);
            await loadDocuments();
        } catch (error) { message(error.message, true); }
        finally { busy = false; controls(); }
    });
    async function upload(selectedFiles) {
        if (busy || !select.value || !selectedFiles.length) return;
        const id = select.value;
        busy = true; controls();
        let saved = 0;
        const errors = [];
        for (const [index, file] of Array.from(selectedFiles).entries()) {
            message(`Uploading ${index + 1} of ${selectedFiles.length}: ${file.name}`);
            try {
                if (!/\.(pdf|jpe?g|png|webp)$/i.test(file.name) || file.size > 20 * 1024 * 1024) {
                    throw new Error('Use PDF, JPG, PNG or WebP, up to 20 MB per file.');
                }
                const body = new FormData(); body.append('file', file);
                await request(`${base}/${id}/files`, {method: 'POST', body});
                saved++;
            } catch (error) { errors.push(`${file.name}: ${error.message}`); }
        }
        files.value = '';
        await loadDocuments();
        busy = false; controls();
        message(`${saved} file(s) uploaded.${errors.length ? ' ' + errors.join(' ') : ''}`, errors.length > 0, true);
    }
    files.addEventListener('change', () => upload(files.files));
    drop.addEventListener('click', () => files.click());
    ['dragenter', 'dragover'].forEach(type => drop.addEventListener(type, event => {
        event.preventDefault(); if (!drop.disabled) drop.classList.add('is-dragover');
    }));
    ['dragleave', 'drop'].forEach(type => drop.addEventListener(type, event => {
        event.preventDefault(); drop.classList.remove('is-dragover');
        if (type === 'drop') upload(event.dataTransfer.files);
    }));
    async function deleteDocument(item) {
        if (busy) return;
        if (typeof window.confirmDialog !== 'function') { message('Confirmation is unavailable. The document was not deleted.', true); return; }
        const id = select.value;
        busy = true; controls();
        try {
            const confirmed = await window.confirmDialog({title: 'Delete document?', message: 'Delete this document from the selected aircraft?', okText: 'Delete', cancelText: 'Cancel', danger: true});
            if (!confirmed) return;
            await request(item.delete_url, {method: 'DELETE'});
            if (currentDocument === item.id) resetPreview();
            if (id === select.value) await loadDocuments();
            message('Document deleted.', false, true);
        } catch (error) { message(error.message, true); }
        finally { busy = false; controls(); }
    }
})();
