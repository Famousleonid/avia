(() => {
    'use strict';

    const page = document.getElementById('dispositionReport');
    const config = window.dispositionReport;
    if (!page || !config) return;

    const draft = config.draft;
    const editor = document.getElementById('dispositionReportEditor');
    const sections = [...editor.querySelectorAll('[data-section]')].map(notes => ({
        key: notes.dataset.section,
        notes,
        heading: notes.querySelector('.disposition-section-heading'),
        data: draft.sections[notes.dataset.section],
        addFinding: notes.querySelector('[data-add-finding]'),
        findings: [],
    }));
    const reportHeader = editor.querySelector('.disposition-paper-header');
    const reportSignature = editor.querySelector('.disposition-signature');
    const template = document.getElementById('dispositionFindingTemplate');
    const gallery = document.getElementById('dispositionGallery');
    const groupSelect = document.getElementById('dispositionPhotoGroup');
    const status = document.getElementById('dispositionStatus');
    const layoutStatus = document.getElementById('dispositionLayoutStatus');
    const workspace = document.getElementById('dispositionWorkspace');
    const save = document.getElementById('dispositionSave');
    const publish = document.getElementById('dispositionPublish');
    const publishXls = document.getElementById('dispositionPublishXls');
    const previewToggle = document.getElementById('dispositionTogglePreview');
    const reportScroll = document.getElementById('dispositionReportScroll');
    const previewPanel = document.getElementById('dispositionPagePreview');
    const previewStatus = document.getElementById('dispositionPreviewStatus');
    const previewSheet = document.getElementById('dispositionPreviewSheet');
    const mediaById = new Map();
    let activeArrows = new WeakMap();
    const svgNamespace = 'http://www.w3.org/2000/svg';
    const red = '#eb1927';
    let photosByGroup = {};
    let groups = {};
    let revision = config.revision;
    let dirty = false;
    let busy = false;
    let picturesPending = true;
    let picturesFailed = false;
    let selectedPhoto = null;
    let dragged = null;
    let previewRequest;
    let pdfJs;
    let previewDocument;
    let previewStale = true;
    let editorTop = 0;
    let previewTop = 0;
    let printLayout;
    let layoutTimer;
    let layoutRequest;
    let layoutStale = true;
    let reflowFrame;
    let resizing = false;
    let editorWidth;
    let pdfPages;
    const textFields = new WeakMap();
    const textRuler = element('textarea', 'disposition-text-ruler');
    const editorObserver = new ResizeObserver(() => {
        if (editor.clientWidth === editorWidth) return;
        editorWidth = editor.clientWidth;
        queueReflow();
    });
    const previewRenders = new Map();
    const pageObserver = new IntersectionObserver(entries => {
        if (previewPanel.hidden) return;
        for (const { target, isIntersecting } of entries) {
            if (isIntersecting) {
                if (!previewRenders.has(target)) renderPage(target);
            } else {
                releasePage(target);
            }
        }
    }, { root: reportScroll, rootMargin: '400px 0px' });

    function element(tag, className, text) {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (text) node.textContent = text;
        return node;
    }

    function button(label, icon, onClick, compact = false) {
        const node = element('button', compact ? 'disposition-icon-button' : 'disposition-text-button');
        node.type = 'button';
        node.setAttribute('aria-label', label);
        node.title = label;
        const graphic = element('i', `bi ${icon}`);
        graphic.setAttribute('aria-hidden', 'true');
        node.append(graphic);
        if (!compact) node.append(` ${label}`);
        node.addEventListener('click', onClick);
        return node;
    }

    function notify(message, type = 'error') {
        // The global notification accepts HTML in its message argument.
        if (typeof window.showNotification === 'function') {
            const safe = element('span', '', message);
            window.showNotification(safe.innerHTML, type);
        } else {
            status.textContent = message;
        }
    }

    async function confirmChange(title, message, okText) {
        if (typeof window.confirmDialog !== 'function') {
            notify('Confirmation is unavailable. Please try again.');
            return false;
        }
        return window.confirmDialog({ title, message, okText, cancelText: 'Cancel' });
    }

    function markDirty(affectsLayout = true) {
        dirty = true;
        status.textContent = 'Unsaved changes';
        status.toggleAttribute('data-dirty', true);
        previewStale = true;
        if (affectsLayout) {
            queueReflow();
            queueLayout();
        }
        if (!previewPanel.hidden) {
            previewTop = reportScroll.scrollTop;
            renderPreview();
        }
    }

    function configureText(field, data, owner = { data, parts: [] }) {
        if (!owner.field) data.text = data.text.replace(/\r\n?/g, '\n');
        const fragment = { owner, start: 0, end: data.text.length };
        textFields.set(field, fragment);
        if (!owner.field) {
            owner.field = field;
            owner.maxLength = field.maxLength;
        }
        field.value = data.text;
        const handle = field.parentElement.querySelector('.disposition-resize');
        const toDraftHeight = pixels => pixels * (printLayout?.width ?? 612) / (editor.clientWidth * .75);
        function setHeight(height) {
            data.text_height = Math.min(config.maxTextHeight, Math.max(56, Math.round(height)));
            queueReflow();
        }
        function resetHeight() {
            if (!data.text_height) return;
            delete data.text_height;
            markDirty();
        }
        field.addEventListener('input', () => {
            data.text = data.text.slice(0, fragment.start) + field.value + data.text.slice(fragment.end);
            fragment.end = fragment.start + field.value.length;
            markDirty();
        });
        handle.addEventListener('pointerdown', event => {
            if (event.button !== 0 || busy || resizing) return;
            event.preventDefault();
            const start = event.clientY + reportScroll.scrollTop;
            const height = Math.max(data.text_height ?? 0, toDraftHeight(owner.visibleHeight ?? field.offsetHeight));
            const saved = data.text_height;
            const pointer = event.pointerId;
            let lastReflow = -Infinity;
            resizing = true;
            reportScroll.setAttribute('data-resizing', '');
            clearTimeout(layoutTimer);
            layoutRequest?.abort();
            const listeners = new AbortController();
            const { signal } = listeners;
            // The scroll surface stays mounted even when a field moves to another sheet.
            reportScroll.setPointerCapture(pointer);
            reportScroll.addEventListener('pointermove', move => {
                if (move.pointerId !== pointer) return;
                const delta = move.clientY + reportScroll.scrollTop - start;
                if (delta === 0 && saved == null) {
                    delete data.text_height;
                    queueReflow();
                } else setHeight(height + toDraftHeight(delta));
                const now = performance.now();
                if (now - lastReflow >= 16) {
                    cancelAnimationFrame(reflowFrame);
                    reflowFrame = null;
                    lastReflow = now;
                    paginateEditor();
                }
            }, { signal });
            reportScroll.addEventListener('lostpointercapture', stop => {
                if (stop.pointerId !== pointer) return;
                listeners.abort();
                resizing = false;
                reportScroll.removeAttribute('data-resizing');
                if (saved !== data.text_height) markDirty();
                else if (layoutStale) queueLayout();
            }, { signal });
        });
        handle.addEventListener('dblclick', resetHeight);
        handle.addEventListener('keydown', event => {
            if (event.key === 'Home') {
                event.preventDefault();
                resetHeight();
            } else if (['ArrowUp', 'ArrowDown'].includes(event.key)) {
                event.preventDefault();
                setHeight(Math.max(data.text_height ?? 0, toDraftHeight(owner.visibleHeight ?? field.offsetHeight)) + (event.key === 'ArrowDown' ? 24 : -24));
                markDirty();
            }
        });
    }

    function setSelected(photo) {
        selectedPhoto = photo;
        page.toggleAttribute('data-photo-selected', Boolean(photo));
        for (const tile of gallery.querySelectorAll('[data-photo-id]')) {
            tile.setAttribute('aria-pressed', String(Number(tile.dataset.photoId) === photo));
        }
    }

    function renderGallery() {
        const selectedGroup = groupSelect.value;
        const fragment = document.createDocumentFragment();
        let count = 0;
        for (const [key, label] of Object.entries(groups)) {
            if (selectedGroup && key !== selectedGroup) continue;
            const entries = photosByGroup[key] || [];
            const photos = entries.filter(photo => photo.available !== false);
            if (!photos.length) continue;
            count += photos.length;
            const grid = element('div', 'disposition-gallery-grid');
            for (const [index, photo] of photos.entries()) {
                const id = Number(photo.id);
                const name = `${label}, photo ${index + 1}`;
                const tile = element('button', 'disposition-tile');
                tile.type = 'button';
                tile.dataset.photoId = id;
                tile.draggable = true;
                tile.setAttribute('aria-label', name);
                tile.setAttribute('aria-pressed', String(selectedPhoto === id));
                tile.title = photo.uploaded_date ? `${name} · ${photo.uploaded_date}` : name;
                const image = element('img');
                image.src = photo.thumb;
                image.alt = '';
                image.loading = 'lazy';
                image.draggable = false;
                tile.append(image);
                tile.addEventListener('click', () => setSelected(selectedPhoto === id ? null : id));
                tile.addEventListener('dragstart', event => beginDrag(event, { mediaId: id }));
                grid.append(tile);
            }
            fragment.append(element('h3', '', label), grid);
        }
        if (!count) fragment.append(element('p', 'disposition-instruction', 'No photos available in this group.'));
        gallery.replaceChildren(fragment);
        document.getElementById('dispositionPhotoCount').textContent = `${count} ${count === 1 ? 'photo' : 'photos'}`;
    }

    async function loadPictures() {
        gallery.setAttribute('aria-busy', 'true');
        try {
            const response = await fetch(config.photosUrl, { headers: { Accept: 'application/json' } });
            if (!response.ok) throw new Error('Unable to load Pictures.');
            const result = await response.json();
            groups = result.groups;
            photosByGroup = result.media;
            groupSelect.length = 1;
            mediaById.clear();
            for (const [key, label] of Object.entries(groups)) {
                groupSelect.add(new Option(label, key));
                for (const photo of photosByGroup[key] || []) {
                    if (photo.available !== false) mediaById.set(Number(photo.id), photo);
                }
            }
            if (!mediaById.has(selectedPhoto)) setSelected(null);
            picturesFailed = false;
            renderGallery();
        } catch {
            picturesFailed = true;
            gallery.replaceChildren(element('p', 'disposition-instruction', 'Unable to load Pictures.'));
        } finally {
            picturesPending = false;
            gallery.setAttribute('aria-busy', 'false');
            renderFindings();
        }
    }

    function beginDrag(event, payload) {
        if (busy) {
            event.preventDefault();
            return;
        }
        dragged = payload;
        event.dataTransfer.effectAllowed = payload.finding ? 'move' : 'copy';
        event.dataTransfer.setData('text/plain', 'workorder-picture');
        setSelected(null);
    }

    async function assignPhoto(finding, index, payload) {
        if (busy) return;
        if (payload.finding) {
            const source = payload.finding.photos;
            if (source === finding.photos && payload.index === index) return;
            const destination = finding.photos[index];
            finding.photos[index] = source[payload.index];
            source[payload.index] = destination;
        } else {
            if (finding.photos[index]?.media_id === payload.mediaId || !mediaById.has(payload.mediaId)) return;
            if (finding.photos[index] && !await confirmChange('Replace photo', 'Replace this photo and its arrows?', 'Replace photo')) return;
            finding.photos[index] = { media_id: payload.mediaId, arrows: [] };
        }
        setSelected(null);
        markDirty();
        renderFindings();
    }

    function svg(tag, attributes) {
        const node = document.createElementNS(svgNamespace, tag);
        for (const [name, value] of Object.entries(attributes)) node.setAttribute(name, value);
        return node;
    }

    function paintArrows(layer, arrows, width, height) {
        const unit = Math.min(width, height);
        layer.setAttribute('viewBox', `0 0 ${width} ${height}`);
        const fragment = document.createDocumentFragment();
        for (const arrow of arrows) {
            const x1 = arrow.x1 * width / 100;
            const y1 = arrow.y1 * height / 100;
            const x2 = arrow.x2 * width / 100;
            const y2 = arrow.y2 * height / 100;
            const angle = Math.atan2(y2 - y1, x2 - x1);
            const head = Math.min(unit * .055, Math.hypot(x2 - x1, y2 - y1));
            const base = head * Math.cos(.45);
            const points = [
                [x2, y2],
                [x2 - head * Math.cos(angle - .45), y2 - head * Math.sin(angle - .45)],
                [x2 - head * Math.cos(angle + .45), y2 - head * Math.sin(angle + .45)],
            ];
            fragment.append(
                svg('line', { x1, y1, x2: x2 - base * Math.cos(angle), y2: y2 - base * Math.sin(angle), stroke: red, 'stroke-width': unit * .006 }),
                svg('polygon', { points: points.map(point => point.join(',')).join(' '), fill: red })
            );
        }
        layer.replaceChildren(fragment);
    }

    function addArrowHandle(surface, arrow, end, refresh) {
        const label = end === 2 ? 'Arrow tip' : 'Arrow tail';
        const handle = element('button', 'disposition-arrow-handle');
        handle.type = 'button';
        handle.title = label;
        handle.setAttribute('aria-label', label);
        const x = `x${end}`;
        const y = `y${end}`;
        const setPosition = () => {
            handle.style.left = `${arrow[x]}%`;
            handle.style.top = `${arrow[y]}%`;
        };
        const clamp = value => Math.round(Math.min(100, Math.max(0, value)) * 100) / 100;
        function update(nextX, nextY) {
            arrow[x] = clamp(nextX);
            arrow[y] = clamp(nextY);
            setPosition();
            markDirty(false);
            refresh();
        }
        handle.addEventListener('pointerdown', event => {
            if (event.button !== 0) return;
            handle.focus({ preventScroll: true });
            handle.setPointerCapture(event.pointerId);
            event.preventDefault();
        });
        handle.addEventListener('pointermove', event => {
            if (!handle.hasPointerCapture(event.pointerId)) return;
            const bounds = surface.getBoundingClientRect();
            update(100 * (event.clientX - bounds.left) / bounds.width, 100 * (event.clientY - bounds.top) / bounds.height);
        });
        handle.addEventListener('keydown', event => {
            const moves = { ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1] };
            const move = moves[event.key];
            if (!move) return;
            event.preventDefault();
            update(arrow[x] + move[0], arrow[y] + move[1]);
        });
        handle.addEventListener('click', event => event.stopPropagation());
        surface.addEventListener('disposition-arrow-update', setPosition);
        setPosition();
        surface.append(handle);
    }

    function photoSurface(target, photo, media, number) {
        const surface = element('div', 'disposition-photo-surface');
        surface.dataset.reportPhoto = number;
        const picture = element('img');
        picture.alt = `Photo ${number}`;
        picture.draggable = false;
        const layer = svg('svg', { class: 'disposition-arrow-layer', 'aria-hidden': 'true' });
        surface.append(picture, layer, element('span', 'disposition-photo-number', String(number)));
        target.append(surface);
        const refresh = () => paintArrows(layer, photo.arrows, picture.naturalWidth, picture.naturalHeight);
        surface.addEventListener('disposition-arrow-update', refresh);
        picture.addEventListener('load', () => {
            const aspect = picture.naturalWidth / picture.naturalHeight;
            surface.style.setProperty('--natural-image-width', `${Math.min(100, aspect * 70)}%`);
            surface.style.setProperty('--natural-image-height', `${Math.min(100, 1000 / (7 * aspect))}%`);
            refresh();
        });
        picture.addEventListener('error', () => {
            surface.remove();
            target.append(element('span', 'disposition-slot-placeholder', `Photo ${number} unavailable`));
        });
        picture.src = media.big;
        const active = photo.arrows[activeArrows.get(photo)];
        if (active) {
            const refreshFragments = () => {
                for (const piece of editor.querySelectorAll(`[data-report-photo="${number}"]`)) {
                    piece.dispatchEvent(new Event('disposition-arrow-update'));
                }
            };
            addArrowHandle(surface, active, 1, refreshFragments);
            addArrowHandle(surface, active, 2, refreshFragments);
        }
    }

    function renderSlot(finding, index, number) {
        const photo = finding.photos[index];
        const media = photo && mediaById.get(photo.media_id);
        const slot = element('div', 'disposition-slot');
        const target = element('div', 'disposition-slot-target');
        target.tabIndex = 0;
        target.setAttribute('role', 'group');
        target.setAttribute('aria-label', photo ? `Photo ${number}. Select to replace.` : `Empty photo slot ${index + 1}`);
        if (photo) target.toggleAttribute('data-has-photo', true);
        slot.append(target);
        if (media) {
            photoSurface(target, photo, media, number);
            target.draggable = true;
            target.addEventListener('dragstart', event => beginDrag(event, { finding, index }));
        } else {
            const permitted = picturesPending || picturesFailed ? 'Waiting for Pictures' : `Photo ${number} unavailable`;
            target.append(element('span', 'disposition-slot-placeholder', photo ? permitted : 'Drop photo here'));
        }
        const useSelection = () => {
            if (selectedPhoto) assignPhoto(finding, index, { mediaId: selectedPhoto });
        };
        target.addEventListener('click', useSelection);
        target.addEventListener('keydown', event => {
            if (event.target !== target || !selectedPhoto || !['Enter', ' '].includes(event.key)) return;
            event.preventDefault();
            useSelection();
        });
        target.addEventListener('dragover', event => {
            if (!dragged || busy) return;
            event.preventDefault();
            target.toggleAttribute('data-over', true);
            event.dataTransfer.dropEffect = dragged.finding ? 'move' : 'copy';
        });
        target.addEventListener('dragleave', event => {
            if (!target.contains(event.relatedTarget)) target.removeAttribute('data-over');
        });
        target.addEventListener('drop', event => {
            if (!dragged || busy) return;
            event.preventDefault();
            target.removeAttribute('data-over');
            const payload = dragged;
            dragged = null;
            assignPhoto(finding, index, payload);
        });

        if (!photo) return slot;
        const actions = element('div', 'disposition-slot-actions');
        if (media) {
            const add = button('Add arrow', 'bi-arrow-up-right', () => {
                const offset = (photo.arrows.length % 4) * 7;
                photo.arrows.push({ x1: 22 + offset, y1: 25, x2: 53 + offset, y2: 57 });
                activeArrows.set(photo, photo.arrows.length - 1);
                markDirty();
                renderFindings();
            });
            add.disabled = photo.arrows.length >= 12;
            actions.append(add);
            if (photo.arrows.length) {
                const pick = element('select', 'disposition-arrow-picker');
                pick.setAttribute('aria-label', `Edit arrow on photo ${number}`);
                pick.add(new Option('Edit arrows…', ''));
                photo.arrows.forEach((_, arrowIndex) => pick.add(new Option(`Arrow ${arrowIndex + 1}`, String(arrowIndex))));
                pick.value = activeArrows.has(photo) ? String(activeArrows.get(photo)) : '';
                pick.addEventListener('change', () => {
                    if (pick.value === '') activeArrows.delete(photo);
                    else activeArrows.set(photo, Number(pick.value));
                    renderFindings();
                });
                actions.append(pick);
                if (activeArrows.has(photo)) {
                    const remove = button('Remove arrow', 'bi-x-lg', () => {
                        photo.arrows.splice(activeArrows.get(photo), 1);
                        activeArrows.delete(photo);
                        markDirty();
                        renderFindings();
                    }, true);
                    remove.classList.add('disposition-arrow-remove');
                    actions.append(remove);
                }
            }
        }
        actions.append(button('Remove photo', 'bi-trash', async () => {
            if (!await confirmChange('Remove photo', 'Remove this photo and its arrows from the report?', 'Remove photo')) return;
            finding.photos[index] = null;
            markDirty();
            renderFindings();
        }, true));
        slot.append(actions);
        return slot;
    }

    function queueLayout() {
        layoutStale = true;
        layoutRequest?.abort();
        clearTimeout(layoutTimer);
        layoutTimer = setTimeout(updateLayout, 300);
    }

    function queueReflow() {
        if (reflowFrame) return;
        reflowFrame = requestAnimationFrame(() => {
            reflowFrame = null;
            paginateEditor();
        });
    }

    async function updateLayout() {
        clearTimeout(layoutTimer);
        layoutRequest?.abort();
        layoutRequest = new AbortController();
        const { signal } = layoutRequest;
        layoutStatus.textContent = '';
        editor.setAttribute('aria-busy', 'true');
        try {
            const layout = await request(config.layoutUrl, 'POST', { draft }, signal);
            if (signal.aborted) return;
            printLayout = layout;
            layoutStale = false;
            paginateEditor();
        } catch (error) {
            if (!signal.aborted) layoutStatus.textContent = `Could not update page breaks. ${error.message}`;
        } finally {
            if (!signal.aborted) editor.removeAttribute('aria-busy');
        }
    }

    function textPart(owner, index) {
        if (!index) return owner.field.parentElement;
        if (!owner.parts[index]) {
            const part = owner.field.parentElement.cloneNode(true);
            const field = part.querySelector('textarea');
            const label = owner.field.getAttribute('aria-label');
            field.setAttribute('aria-label', `${label} (continued)`);
            part.querySelector('button').setAttribute('aria-label', `Resize ${label} (continued)`);
            configureText(field, owner.data, owner);
            owner.parts[index] = part;
        }
        return owner.parts[index];
    }

    function photoFragment(view, fragment, index = 0) {
        let panel = index ? view.continuations[index] : view.photos;
        if (!panel) {
            panel = element('div', 'disposition-finding-photos disposition-photo-continuation');
            const slots = element('div', 'disposition-slots');
            for (const [index, number] of view.numbers.entries()) slots.append(renderSlot(view.finding, index, number));
            panel.append(slots);
            view.continuations[index] = panel;
        }
        panel.toggleAttribute('data-photo-fragment', Boolean(fragment));
        if (fragment) {
            const length = size => `${size / fragment.width * 100}cqi`;
            for (const [index, target] of [...panel.querySelectorAll('.disposition-slot-target')].entries()) {
                const photo = fragment.photos[index];
                target.style.setProperty('--slice-height', length(fragment.height));
                target.style.setProperty('--image-offset', length(-fragment.offset));
                target.style.setProperty('--image-height', length(photo?.height ?? 0));
                target.style.setProperty('--image-width', length(photo?.width ?? 0));
                target.toggleAttribute('data-visible-photo', Boolean(photo && photo.height > fragment.offset));
            }
        } else {
            for (const target of panel.querySelectorAll('.disposition-slot-target')) target.removeAttribute('style');
        }
        return panel;
    }

    function paginateEditor() {
        if (editor.hidden || !editor.clientWidth) return;
        const width = printLayout?.width ?? 612;
        const height = printLayout?.height ?? 792;
        const pixelsPerPoint = editor.clientWidth / width;
        editor.style.setProperty('--paper-height', `${height / width * 100}cqi`);
        const pages = [...editor.children];
        const photoGeometry = printLayout?.blocks ?? {};
        const focus = editor.contains(document.activeElement) ? document.activeElement : null;
        const binding = focus && textFields.get(focus);
        const caret = binding && [binding.start + focus.selectionStart, binding.start + focus.selectionEnd, focus.selectionDirection];
        const scrollTop = reportScroll.getBoundingClientRect().top;
        const anchor = focus || [...editor.querySelectorAll('[data-section], .disposition-paper-header, .disposition-finding-head')]
            .find(block => block.getBoundingClientRect().bottom > scrollTop);
        const anchorY = anchor?.getBoundingClientRect().top;
        const usedParts = [];
        const layout = [];
        let printReady = true;
        let current;

        function nextPage() {
            const index = layout.length;
            let group = pages[index];
            if (!group) {
                group = element('div', 'disposition-page-group');
                const sheet = element('article', 'disposition-paper');
                sheet.append(element('div', 'disposition-paper-content'));
                const logo = reportHeader.querySelector('img').cloneNode(false);
                logo.className = 'disposition-continuation-logo';
                logo.alt = '';
                sheet.append(logo);
                group.append(sheet);
                editor.append(group);
            }
            const sheet = group.firstElementChild;
            const content = sheet.querySelector('.disposition-paper-content');
            current = {
                sheet, content,
                limit: Math.floor((height - 45) * pixelsPerPoint - content.offsetTop),
                gap: parseFloat(getComputedStyle(content).rowGap) || 0,
                count: 0, used: 0, printable: [],
            };
            layout.push(current);
        }

        function stage(block) {
            const next = current.content.children[current.count] ?? null;
            if (block === next) return;
            if (block.isConnected && typeof current.content.moveBefore === 'function') current.content.moveBefore(block, next);
            else current.content.insertBefore(block, next);
        }

        function remaining() {
            return current.limit - current.used - (current.count ? current.gap : 0);
        }

        function commit(block, key, from, to) {
            current.used += current.count ? current.gap : 0;
            if (key) {
                const target = (from !== undefined && block.querySelector('textarea')) || block;
                const y = (target.getBoundingClientRect().top - current.sheet.getBoundingClientRect().top) / pixelsPerPoint;
                current.printable.push({ key, y, from, to });
            }
            current.used += block.getBoundingClientRect().height;
            current.count++;
        }

        function put(block, keepSpace = 0, key) {
            stage(block);
            if (current.count && block.offsetHeight + keepSpace > remaining()) {
                nextPage();
                stage(block);
            }
            commit(block, key);
        }

        function measureText(field) {
            if (!textRuler.isConnected) page.append(textRuler);
            const style = getComputedStyle(field);
            Object.assign(textRuler.style, {
                width: `${field.offsetWidth}px`, padding: style.padding,
                borderWidth: style.borderWidth, font: style.font, lineHeight: style.lineHeight,
            });
            const borders = (parseFloat(style.borderTopWidth) || 0) + (parseFloat(style.borderBottomWidth) || 0);
            return value => {
                textRuler.value = value;
                return textRuler.scrollHeight + borders;
            };
        }

        function textCut(value, room, measure) {
            let low = 0;
            let high = value.length;
            while (low < high) {
                const probe = Math.ceil((low + high) / 2);
                if (measure(value.slice(0, probe)) <= room) low = probe;
                else high = probe - 1;
            }
            // Keep words intact when there is a natural break near the sheet edge.
            const wordEnd = value.slice(0, low).search(/\s\S*$/u) + 1;
            if (wordEnd && low - wordEnd < 60) return wordEnd;
            if (/[\uDC00-\uDFFF]/.test(value[low] ?? '')) return low - 1;
            return low;
        }

        function putText(block, key) {
            const field = block.querySelector('textarea');
            const owner = textFields.get(field).owner;
            const text = owner.data.text;
            let whitespace = (owner.data.text_height ?? 0) * .75 * pixelsPerPoint;
            let start = 0;
            let index = 0;
            owner.visibleHeight = 0;

            do {
                const part = textPart(owner, index);
                const host = index ? part : block;
                stage(host);
                const textarea = part.querySelector('textarea');
                let measure = measureText(textarea);
                const value = text.slice(start);
                const minimum = Math.max(30, measure('M'));
                if (current.count && remaining() < minimum) {
                    nextPage();
                    stage(host);
                    measure = measureText(textarea);
                }
                const room = remaining();
                const natural = measure(value);
                const count = natural <= room ? value.length : textCut(value, room, measure);
                const end = start + count;
                const piece = value.slice(0, count);
                const size = Math.min(room, Math.ceil(Math.max(minimum, measure(piece), whitespace)));
                const fragment = textFields.get(textarea);
                fragment.start = start;
                fragment.end = end;
                if (textarea.value !== piece) textarea.value = piece;
                textarea.maxLength = Math.max(piece.length, owner.maxLength - (text.length - piece.length));
                textarea.style.height = `${size}px`;
                whitespace = Math.max(0, whitespace - size);
                start = end;
                owner.visibleHeight += size;
                const more = start < text.length || whitespace > .5;
                part.querySelector('.disposition-resize').hidden = more;
                if (binding?.owner === owner) usedParts.push(textarea);
                commit(host, piece.trim() ? key : undefined, fragment.start, end);
                index++;
                if (more) nextPage();
            } while (start < text.length || whitespace > .5);
        }

        function putPhotos(view, key) {
            const geometry = photoGeometry[key]?.[0];
            const matches = geometry && view.finding.photos.every((photo, index) =>
                (photo?.media_id ?? null) === (geometry.photos[index]?.media_id ?? null));
            if (!matches) {
                if (view.numbers.some(Boolean)) printReady = false;
                put(photoFragment(view, null));
                return;
            }
            const total = Math.max(...Object.values(geometry.photos).map(photo => photo.height));
            let offset = 0;
            let index = 0;
            while (offset < total - .01) {
                const full = { ...geometry, offset, height: total - offset };
                const panel = photoFragment(view, full, index);
                stage(panel);
                const imageHeight = (total - offset) * pixelsPerPoint;
                const tools = Math.max(0, panel.offsetHeight - Math.round(imageHeight));
                const emptySlot = !view.numbers.every(Boolean) && index === 0;
                if (current.count && remaining() < tools + (emptySlot ? Math.max(16, imageHeight) : 16)) {
                    nextPage();
                    stage(panel);
                }
                const slice = Math.min(total - offset, (remaining() - tools) / pixelsPerPoint);
                photoFragment(view, { ...geometry, offset, height: slice }, index);
                commit(panel, key, offset, offset + slice);
                offset += slice;
                index++;
                if (offset < total - .01) nextPage();
            }
        }

        nextPage();
        put(reportHeader, 0, 'header');
        for (const section of sections) {
            put(section.heading, 34, `${section.key}-heading`);
            putText(section.notes, `${section.key}-notes`);
            for (const [index, view] of section.findings.entries()) {
                const key = `${section.key}-finding-${index}`;
                putText(view.head, `${key}-text`);
                if (view.numbers.some(Boolean)) put(view.reference, 32, `${key}-caption`);
                putPhotos(view, `${key}-photos`);
            }
            if (section.addFinding) put(section.addFinding);
        }
        put(reportSignature, 0, 'signature');
        pdfPages = printReady ? layout.map(sheet => sheet.printable) : undefined;

        for (const [index, { sheet, content, count }] of layout.entries()) {
            for (const extra of [...content.children].slice(count)) extra.remove();
            sheet.dataset.editorPage = index + 1;
            sheet.setAttribute('aria-label', `Report page ${index + 1} of ${layout.length}`);
            let label = sheet.querySelector('.disposition-paper-number');
            if (!label) {
                label = element('span', 'disposition-paper-number');
                label.setAttribute('aria-hidden', 'true');
                sheet.append(label);
            }
            label.textContent = `${index + 1} of ${layout.length}`;
        }
        for (const group of pages.slice(layout.length)) group.remove();

        if (caret) {
            const containsCaret = field => {
                const part = textFields.get(field);
                return caret[0] >= part.start && caret[0] <= part.end;
            };
            const field = (usedParts.includes(focus) && containsCaret(focus) ? focus : usedParts.find(containsCaret)) ?? usedParts.at(-1);
            if (field) {
                const { start, end } = textFields.get(field);
                if (document.activeElement !== field) field.focus({ preventScroll: true });
                field.setSelectionRange(Math.max(0, caret[0] - start), Math.min(end - start, caret[1] - start), caret[2]);
            }
        } else if (focus?.isConnected && document.activeElement !== focus) {
            focus.focus({ preventScroll: true });
        }
        if (!resizing && anchor?.isConnected) reportScroll.scrollTop += anchor.getBoundingClientRect().top - anchorY;
    }

    function renderFindings() {
        let number = 0;
        for (const section of sections) {
            if (!section.addFinding) continue;
            const findings = section.data.findings;
            for (const view of section.findings) {
                view.head.remove();
                view.reference.remove();
                view.photos.remove();
                for (const continuation of view.continuations.filter(Boolean)) continuation.remove();
            }
            section.findings = [];
            for (const [index, finding] of findings.entries()) {
                const node = template.content.firstElementChild.cloneNode(true);
                const text = node.querySelector('[data-finding-text]');
                configureText(text, finding);
                const slots = node.querySelector('[data-slots]');
                const numbers = [];
                for (const [slotIndex, photo] of finding.photos.entries()) {
                    numbers.push(photo ? ++number : null);
                    slots.append(renderSlot(finding, slotIndex, numbers[slotIndex]));
                }
                const reference = node.querySelector('[data-photo-reference]');
                const placed = numbers.filter(Boolean);
                reference.textContent = placed.length ? `Pic. #${placed.join(' and ')}.` : '';
                reference.remove();
                for (const move of node.querySelectorAll('[data-move]')) {
                    const next = index + Number(move.dataset.move);
                    move.disabled = !findings[next];
                    move.addEventListener('click', () => {
                        [findings[index], findings[next]] = [findings[next], findings[index]];
                        markDirty();
                        renderFindings();
                    });
                }
                node.querySelector('[data-remove-finding]').addEventListener('click', async () => {
                    if ((finding.text.trim() || finding.photos.some(Boolean)) && !await confirmChange('Remove finding', 'Remove this finding from the report?', 'Remove finding')) return;
                    findings.splice(index, 1);
                    markDirty();
                    renderFindings();
                });
                section.findings.push({
                    finding, numbers, reference,
                    head: node.querySelector('.disposition-finding-head'),
                    photos: node.querySelector('[data-finding-photos]'),
                    continuations: [],
                });
            }
            section.addFinding.disabled = findings.length >= 30;
        }
        paginateEditor();
    }

    async function request(url, method, data, signal) {
        const response = await fetch(url, {
            method,
            signal,
            ...(signal ? { spinner: false } : {}),
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
            },
            body: JSON.stringify(data),
        });
        const contentType = response.headers.get('Content-Type')?.split(';', 1)[0];
        if (response.ok && ['application/pdf', 'application/vnd.ms-excel'].includes(contentType)) return response.blob();
        const result = await response.json().catch(() => ({}));
        if (!response.ok) {
            const validation = Object.values(result.errors || {}).flat()[0];
            throw new Error(validation || (response.status < 500 ? result.message : null) || 'Unable to save the report. Please try again.');
        }
        return result;
    }

    function loadPdfJs() {
        if (pdfJs) return pdfJs;
        pdfJs = new Promise((resolve, reject) => {
            const script = document.createElement('script');
            script.src = config.pdfJsUrl;
            script.onload = () => {
                window.pdfjsLib.GlobalWorkerOptions.workerSrc = config.pdfWorkerUrl;
                resolve(window.pdfjsLib);
            };
            script.onerror = () => {
                pdfJs = null;
                script.remove();
                reject(new Error('Could not load the PDF preview.'));
            };
            document.head.append(script);
        });
        return pdfJs;
    }

    function releasePage(slot) {
        previewRenders.get(slot)?.task?.cancel();
        previewRenders.delete(slot);
        slot.replaceChildren();
    }

    async function renderPage(slot) {
        const pdf = previewDocument;
        const state = {};
        previewRenders.set(slot, state);
        try {
            const sheet = await pdf.getPage(Number(slot.dataset.page));
            if (previewRenders.get(slot) !== state) return;
            const scale = slot.clientWidth / sheet.getViewport({ scale: 1 }).width;
            const viewport = sheet.getViewport({ scale: scale * Math.min(window.devicePixelRatio, 2) });
            const canvas = element('canvas');
            canvas.width = Math.ceil(viewport.width);
            canvas.height = Math.ceil(viewport.height);
            state.task = sheet.render({ canvasContext: canvas.getContext('2d'), viewport });
            await state.task.promise;
            if (previewRenders.get(slot) === state) slot.replaceChildren(canvas);
        } catch (error) {
            if (error.name !== 'RenderingCancelledException' && previewRenders.get(slot) === state) {
                slot.textContent = `Could not display PDF page ${slot.dataset.page}.`;
            }
        }
    }

    function stopRenderingPages() {
        pageObserver.disconnect();
        for (const slot of previewRenders.keys()) releasePage(slot);
    }

    async function renderPreview() {
        previewRequest?.abort();
        previewRequest = new AbortController();
        const { signal } = previewRequest;
        stopRenderingPages();
        previewSheet.replaceChildren();
        previewStatus.textContent = 'Preparing pages…';
        try {
            const [pdf, library] = await Promise.all([request(config.previewUrl, 'POST', { draft, pages: pdfPages }, signal), loadPdfJs()]);
            if (signal.aborted) return;
            const rendered = await library.getDocument({ data: await pdf.arrayBuffer(), isEvalSupported: false }).promise;
            if (signal.aborted) {
                await rendered.destroy();
                return;
            }
            const previous = previewDocument;
            previewDocument = rendered;
            if (previous) previous.destroy().catch(() => {});
            const pages = document.createDocumentFragment();
            for (let number = 1; number <= rendered.numPages; number++) {
                const slot = element('div', 'disposition-preview-page');
                slot.dataset.page = number;
                slot.setAttribute('role', 'img');
                slot.setAttribute('aria-label', `PDF page ${number} of ${rendered.numPages}`);
                pages.append(slot);
            }
            previewSheet.replaceChildren(pages);
            previewStale = false;
            previewStatus.textContent = '';
            reportScroll.scrollTop = previewTop;
            for (const slot of previewSheet.children) pageObserver.observe(slot);
        } catch (error) {
            if (!signal.aborted) previewStatus.textContent = error.message;
        }
    }

    async function togglePreview() {
        const show = previewPanel.hidden;
        if (show) {
            previewToggle.disabled = true;
            try {
                paginateEditor();
                if (!pdfPages) await updateLayout();
                editorTop = reportScroll.scrollTop;
            } finally {
                previewToggle.disabled = false;
            }
        } else previewTop = reportScroll.scrollTop;
        editor.hidden = show;
        previewPanel.hidden = !show;
        workspace.toggleAttribute('data-preview', show);
        previewToggle.setAttribute('aria-pressed', String(show));
        previewToggle.textContent = show ? 'Back to editor' : 'Preview pages';
        if (show) {
            reportScroll.scrollTop = previewTop;
            if (previewStale) renderPreview();
            else for (const slot of previewSheet.children) pageObserver.observe(slot);
        } else {
            previewRequest?.abort();
            stopRenderingPages();
            paginateEditor();
            reportScroll.scrollTop = editorTop;
        }
    }

    async function saveReport() {
        if (!revision || dirty) {
            const result = await request(config.saveUrl, 'PUT', { revision, draft });
            revision = result.revision;
            dirty = false;
        }
        status.removeAttribute('data-dirty');
        status.textContent = 'Report saved';
    }

    async function runAction(format = '') {
        if (busy) return;
        busy = true;
        save.disabled = true;
        publish.disabled = true;
        publishXls.disabled = true;
        try {
            workspace.inert = true;
            status.textContent = format ? `Saving ${format}…` : 'Saving report…';
            await saveReport();
            if (format) {
                if (format === 'PDF' && !editor.hidden) {
                    paginateEditor();
                    if (!pdfPages) await updateLayout();
                }
                const file = await request(config.exportUrls[format], 'POST', { revision, pages: format === 'PDF' ? pdfPages : undefined });
                const url = URL.createObjectURL(file);
                const downloadLink = element('a');
                downloadLink.href = url;
                downloadLink.download = config.exportNames[format];
                downloadLink.hidden = true;
                page.append(downloadLink);
                downloadLink.click();
                downloadLink.remove();
                setTimeout(() => URL.revokeObjectURL(url), 1000);
                notify(`${format} download started.`, 'success');
            } else {
                notify('Report saved to the workorder.', 'success');
            }
        } catch (error) {
            status.textContent = dirty ? 'Unsaved changes' : (revision ? 'Report saved' : '');
            notify(error.message);
        } finally {
            workspace.inert = false;
            busy = false;
            save.disabled = false;
            publish.disabled = false;
            publishXls.disabled = false;
        }
    }

    for (const input of page.querySelectorAll('[data-draft-field]')) {
        const field = input.dataset.draftField;
        input.value = draft[field];
        input.addEventListener('input', () => { draft[field] = input.value; markDirty(); });
    }
    for (const section of sections) {
        const { data, notes, addFinding } = section;
        const text = notes.querySelector('[data-section-text]');
        configureText(text, data);
        addFinding?.addEventListener('click', () => {
            data.findings.push({ text: '', photos: [null, null] });
            markDirty();
            renderFindings();
            section.findings.at(-1)?.head.querySelector('textarea').focus();
        });
    }
    groupSelect.addEventListener('change', renderGallery);
    page.addEventListener('dragend', () => {
        dragged = null;
        for (const over of page.querySelectorAll('[data-over]')) over.removeAttribute('data-over');
    });
    function deselectArrows() {
        activeArrows = new WeakMap();
        for (const control of page.querySelectorAll('.disposition-arrow-handle, .disposition-arrow-remove')) control.remove();
        for (const picker of page.querySelectorAll('.disposition-arrow-picker')) picker.value = '';
    }

    page.addEventListener('keydown', event => {
        if (event.key !== 'Escape') return;
        setSelected(null);
        deselectArrows();
    });
    save.addEventListener('click', () => runAction());
    publish.addEventListener('click', () => runAction('PDF'));
    publishXls.addEventListener('click', () => runAction('XLS'));
    previewToggle.addEventListener('click', togglePreview);
    document.addEventListener('click', async event => {
        if (!event.target.closest('.disposition-photo-surface, .disposition-slot-actions')) deselectArrows();
        const link = event.target.closest('a[href]');
        if (!link || link.target === '_blank' || link.hasAttribute('download') || event.defaultPrevented || event.button !== 0
            || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || (!dirty && !busy)
            || !['http:', 'https:'].includes(link.protocol) || (link.pathname === location.pathname && link.hash)) return;
        event.preventDefault();
        if (!busy && await confirmChange('Unsaved changes', 'Leave this report without saving your changes?', 'Discard changes')) {
            location.assign(link.href);
        }
    });
    renderFindings();
    editorObserver.observe(editor);
    loadPictures();
    updateLayout();
})();
