            function installNotificationDraftGuard(sectionParameter, refreshDraftRecipients = refreshAppRecipients, applySavedRule = null) {
                const snapshot = form => JSON.stringify(Array.from(new FormData(form)));
                const originalForms = new Map(Array.from(accordion.querySelectorAll('[data-notification-draft]'), form => [form, snapshot(form)]));
                const dirtyForms = new Set();
                let decidingNavigation = false;
                let replayingNavigation = false;
                let savingForm = null;

                const saveButton = form => Array.from(form.elements).find(element => element.matches('[data-notification-save]'));

                function updateSaveState(form) {
                    const dirty = form.hasAttribute('data-restored-draft') || snapshot(form) !== originalForms.get(form);
                    if (dirty) dirtyForms.add(form);
                    else dirtyForms.delete(form);

                    const button = saveButton(form);
                    button.classList.toggle('btn-warning', dirty);
                    button.classList.toggle('btn-outline-primary', !dirty);
                }

                originalForms.forEach((_, form) => updateSaveState(form));

                async function saveDraft(form) {
                    if (savingForm) return null;

                    const button = saveButton(form);
                    const restoreFocus = document.activeElement === button;
                    savingForm = form;
                    button.disabled = true;
                    form.inert = true;
                    try {
                        const response = await fetch(form.action, {
                            method: 'POST',
                            headers: { Accept: 'application/json' },
                            body: new FormData(form),
                            spinner: false,
                        });
                        const result = await response.json();
                        if (!response.ok || !result.saved) {
                            throw new Error(response.status === 422 ? result.message : 'Unable to save the notification.');
                        }
                        return result;
                    } catch (error) {
                        const message = document.createElement('span');
                        message.textContent = error instanceof SyntaxError ? 'Unable to save the notification.' : error.message;
                        window.showNotification?.(message.innerHTML, 'error');
                        return null;
                    } finally {
                        form.inert = false;
                        button.disabled = false;
                        savingForm = null;
                        if (restoreFocus && document.activeElement === document.body) {
                            button.focus({ preventScroll: true });
                        }
                    }
                }

                function markDraftSaved(form) {
                    for (const field of form.elements) {
                        if (!field.name) continue;
                        if (field.matches('input[type="checkbox"], input[type="radio"]')) {
                            field.defaultChecked = field.checked;
                        } else if (field.matches('input:not([type="file"]), textarea')) {
                            field.defaultValue = field.value;
                        } else if (field instanceof HTMLSelectElement) {
                            const selected = new Set(field.selectedOptions);
                            for (const option of field.options) option.defaultSelected = selected.has(option);
                        }
                    }
                    form.removeAttribute('data-restored-draft');
                    originalForms.set(form, snapshot(form));
                    updateSaveState(form);
                }

                if (applySavedRule) {
                    accordion.addEventListener('submit', async event => {
                        const form = event.target;
                        if (!form.matches('[data-notification-draft]')) return;

                        event.preventDefault();
                        const result = await saveDraft(form);
                        if (!result) return;

                        applySavedRule(form, result);
                        markDraftSaved(form);
                    });
                }

                document.addEventListener('click', async event => {
                    if (replayingNavigation || (!dirtyForms.size && !savingForm) || event.defaultPrevented || event.button !== 0
                        || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;

                    const sectionToggle = event.target.closest('[data-notification-section]');
                    const link = event.target.closest('a[href]:not([download]):not([data-bs-toggle])');
                    const sameTabLink = link && (!link.target || link.target === '_self')
                        && /^https?:$/.test(link.protocol) && !link.getAttribute('href').startsWith('#');
                    if (!sectionToggle && !sameTabLink) return;

                    event.preventDefault();
                    event.stopImmediatePropagation();
                    if (decidingNavigation || savingForm) return;
                    if (typeof window.confirmDialog !== 'function') {
                        window.showNotification?.('Unable to confirm leaving with unsaved changes.', 'error');
                        return;
                    }

                    const form = dirtyForms.values().next().value;
                    decidingNavigation = true;
                    try {
                        const choice = await window.confirmDialog({
                            title: 'Unsaved changes',
                            message: 'Save your changes before leaving this notification?',
                            okText: 'Save and continue',
                            discardText: 'Leave without saving',
                            cancelText: 'Keep editing',
                        });
                        if (!choice) return;
                        if (choice === true && !await saveDraft(form)) return;

                        if (sectionToggle && (choice === true || form.hasAttribute('data-restored-draft'))) {
                            const destination = new URL(window.location.href);
                            if (sectionToggle.getAttribute('aria-expanded') === 'true') destination.searchParams.delete(sectionParameter);
                            else destination.searchParams.set(sectionParameter, sectionToggle.dataset.notificationSection);
                            window.location.assign(destination);
                            return;
                        }

                        if (choice === 'discard') {
                            form.reset();
                            form.removeAttribute('data-restored-draft');
                            form.querySelector('[data-recipient-search]').dispatchEvent(new Event('input', { bubbles: true }));
                            refreshDraftRecipients(form);
                        } else {
                            form.removeAttribute('data-restored-draft');
                            originalForms.set(form, snapshot(form));
                        }
                        updateSaveState(form);
                        replayingNavigation = true;
                        (sectionToggle || link).click();
                    } finally {
                        replayingNavigation = false;
                        decidingNavigation = false;
                    }
                }, true);

                accordion.addEventListener('change', ({ target }) => {
                    const form = target.closest('[data-notification-draft]');
                    if (!form || !target.name) return;
                    updateSaveState(form);
                });

                accordion.addEventListener('input', ({ target }) => {
                    const form = target.closest('[data-notification-draft]');
                    if (form && target.name) {
                        updateSaveState(form);
                    }
                });
            }
