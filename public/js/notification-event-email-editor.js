(() => {
    'use strict';

    const fontKeywords = ['x-small', 'small', 'medium', 'large', 'x-large', 'xx-large', 'xxx-large'];
    const selectionHandlers = new WeakMap();

    document.addEventListener('selectionchange', () => {
        const selection = window.getSelection();
        if (!selection?.rangeCount) return;
        const node = selection.anchorNode;
        const editor = (node?.nodeType === Node.ELEMENT_NODE ? node : node?.parentElement)?.closest('[data-email-body]');
        if (editor?.contains(selection.focusNode)) selectionHandlers.get(editor)?.(selection.getRangeAt(0));
    });

    function colorValue(value) {
        if (/^#[0-9a-f]{6}$/i.test(value)) return value.toLowerCase();

        const channels = /^rgb\(\s*(\d+),\s*(\d+),\s*(\d+)\s*\)$/.exec(value);
        return channels ? '#' + channels.slice(1).map(channel => Number(channel).toString(16).padStart(2, '0')).join('') : null;
    }

    function readRuns(editor, sizes) {
        const runs = [];
        const unstyled = { color: null, size: null, bold: false };

        function append(text, style) {
            if (!text) return;
            const last = runs.at(-1);
            if (last && last.color === style.color && last.size === style.size && last.bold === style.bold) {
                last.text += text;
            } else {
                runs.push({ text, ...style });
            }
        }

        function walk(parent, inherited) {
            let previousWasBlock = false;
            for (const child of parent.childNodes) {
                const block = child.nodeName === 'DIV' || child.nodeName === 'P';
                if (child.previousSibling && (block || previousWasBlock)) append('\n', inherited);
                previousWasBlock = block;

                if (child.nodeType === Node.TEXT_NODE) {
                    append(child.data.replaceAll('\u00a0', ' '), inherited);
                    continue;
                }
                if (child.nodeType !== Node.ELEMENT_NODE) continue;
                if (child.nodeName === 'BR') {
                    if (parent.childNodes.length > 1) append('\n', inherited);
                    continue;
                }

                const style = child.style;
                const fontSize = style.fontSize;
                const size = sizes[fontKeywords.indexOf(fontSize)] ?? Number.parseInt(fontSize, 10);
                const legacySize = child.nodeName === 'FONT' ? sizes[Number(child.getAttribute('size')) - 1] : null;
                const color = colorValue(style.color || child.getAttribute('color') || '');
                const bold = style.fontWeight
                    ? style.fontWeight === 'bold' || Number(style.fontWeight) >= 600
                    : child.matches('b, strong') || inherited.bold;
                walk(child, {
                    color: color ?? inherited.color,
                    size: sizes.includes(size) ? size : legacySize ?? inherited.size,
                    bold,
                });
            }
        }

        walk(editor, unstyled);
        return runs;
    }

    function initialize(dialog) {
        const form = dialog.closest('form');
        const editor = dialog.querySelector('[data-email-body]');
        const plain = dialog.querySelector('[data-email-plain]');
        const rich = dialog.querySelector('[data-email-rich]');
        const subject = form.elements.email_subject_template;
        const bold = dialog.querySelector('[data-email-bold]');
        const size = dialog.querySelector('[data-email-size]');
        const color = dialog.querySelector('[data-email-color]');
        const variable = dialog.querySelector('[data-email-variable]');
        const preview = dialog.querySelector('[data-email-preview]');
        const paper = dialog.querySelector('[data-email-paper]');
        const error = dialog.querySelector('[data-email-error]');
        const sizes = Array.from(size.options).slice(1).map(option => Number.parseInt(option.textContent, 10));
        let savedRange;
        let lastMarkup;
        let revision = 0;

        function paintBold() {
            const active = document.queryCommandState('bold');
            bold.classList.toggle('active', active);
            bold.setAttribute('aria-pressed', String(active));
        }

        function invalidatePreview() {
            revision += 1;
            paper.hidden = true;
            error.hidden = true;
        }

        function restoreDraft() {
            let runs;
            try {
                runs = JSON.parse(rich.value || 'null');
            } catch (_) {
                runs = null;
            }
            if (Array.isArray(runs) && runs.every(run => typeof run?.text === 'string')) {
                editor.replaceChildren(...runs.map(run => {
                    const span = document.createElement('span');
                    span.textContent = run.text;
                    if (colorValue(run.color || '')) span.style.color = run.color;
                    if (sizes.includes(Number(run.size))) span.style.fontSize = Number(run.size) + 'px';
                    if (run.bold) span.style.fontWeight = '700';
                    return span;
                }));
            } else {
                editor.textContent = plain.value || plain.placeholder;
            }
            lastMarkup = editor.innerHTML;
            savedRange = null;
            bold.classList.remove('active');
            bold.setAttribute('aria-pressed', 'false');
            invalidatePreview();
        }

        function sync() {
            if (editor.innerHTML === lastMarkup) return;
            lastMarkup = editor.innerHTML;
            const runs = readRuns(editor, sizes);
            plain.value = runs.map(run => run.text).join('');
            rich.value = runs.some(run => run.color || run.size || run.bold) ? JSON.stringify(runs) : '';
            invalidatePreview();
            plain.dispatchEvent(new Event('input', { bubbles: true }));
        }

        function command(name, value = null) {
            editor.focus({ preventScroll: true });
            const range = savedRange && editor.contains(savedRange.commonAncestorContainer)
                ? savedRange.cloneRange()
                : document.createRange();
            if (range.startContainer === document) {
                range.selectNodeContents(editor);
                range.collapse(false);
            }
            const selection = window.getSelection();
            selection.removeAllRanges();
            selection.addRange(range);
            document.execCommand('styleWithCSS', false, true);
            document.execCommand(name, false, value);
            if (selection.rangeCount) savedRange = selection.getRangeAt(0).cloneRange();
            sync();
            paintBold();
        }

        selectionHandlers.set(editor, range => {
            savedRange = range.cloneRange();
            paintBold();
        });
        bold.addEventListener('mousedown', event => event.preventDefault());
        bold.addEventListener('click', () => command('bold'));
        for (const [control, action] of [[size, 'fontSize'], [color, 'foreColor'], [variable, 'insertText']]) {
            control?.addEventListener('change', () => {
                if (control.value) command(action, control.value);
                control.value = '';
            });
        }
        editor.addEventListener('input', sync);
        editor.addEventListener('paste', event => {
            event.preventDefault();
            if (event.clipboardData) command('insertText', event.clipboardData.getData('text/plain'));
        });
        editor.addEventListener('drop', event => event.preventDefault());
        subject.addEventListener('input', invalidatePreview);
        form.addEventListener('reset', () => queueMicrotask(restoreDraft));

        preview.addEventListener('click', async () => {
            sync();
            const requestedRevision = revision;
            preview.disabled = true;
            paper.hidden = true;
            error.hidden = true;
            const fields = ['event_key', 'title_template', 'message_template', 'email_subject_template',
                'email_body_template', 'email_body_rich_template'];
            const data = Object.fromEntries(fields.map(name => [name, form.elements.namedItem(name).value]));
            try {
                const response = await fetch(dialog.dataset.previewUrl, {
                    method: 'POST',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': form.elements._token.value,
                    },
                    body: JSON.stringify(data),
                    spinner: false,
                });
                const result = await response.json();
                if (!response.ok) throw new Error(result.message || 'Could not generate the preview.');
                if (requestedRevision !== revision) return;
                dialog.querySelector('[data-email-preview-subject]').textContent = result.subject;
                dialog.querySelector('[data-email-preview-body]').innerHTML = result.html;
                paper.hidden = false;
                if (window.matchMedia('(max-width: 767.98px)').matches) paper.scrollIntoView({ block: 'nearest' });
            } catch (failure) {
                if (requestedRevision !== revision) return;
                error.textContent = failure instanceof SyntaxError ? 'Could not generate the preview.' : failure.message;
                error.hidden = false;
            } finally {
                preview.disabled = false;
            }
        });

        restoreDraft();
        plain.hidden = true;
        editor.hidden = false;
        dialog.querySelector('[data-email-tools]').hidden = false;
    }

    document.querySelectorAll('[data-event-email-editor]').forEach(initialize);
})();
