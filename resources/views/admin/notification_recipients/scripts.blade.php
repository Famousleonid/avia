            const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
            const openFrame = { transform: 'none', opacity: 1 };
            let activePicker = null;

            function updateRecipientList(panel, labels) {
                const list = panel.querySelector('[data-selected-recipients]');
                const items = Array.from(labels, label => {
                    const item = document.createElement('li');
                    item.textContent = label;
                    item.title = label;
                    return item;
                });
                list.replaceChildren(...items);
                list.hidden = items.length === 0;
                panel.querySelector('[data-no-recipients]').hidden = items.length !== 0;
            }

            function buttonFrame(picker, trigger) {
                const pickerBounds = picker.getBoundingClientRect();
                const buttonBounds = trigger.getBoundingClientRect();
                const x = buttonBounds.left - pickerBounds.left;
                const y = buttonBounds.top - pickerBounds.top;
                const scaleX = buttonBounds.width / pickerBounds.width;
                const scaleY = buttonBounds.height / pickerBounds.height;

                return { transform: 'translate(' + x + 'px, ' + y + 'px) scale(' + scaleX + ', ' + scaleY + ')', opacity: .4 };
            }

            function openPicker(trigger) {
                const picker = document.getElementById(trigger.getAttribute('aria-controls'));
                picker.showModal();
                activePicker = { picker, trigger, animation: null, closing: false, backdropPress: false };

                if (!reducedMotion.matches) {
                    const animation = picker.animate([buttonFrame(picker, trigger), openFrame], {
                        duration: 280, easing: 'ease-out', fill: 'both'
                    });
                    activePicker.animation = animation;
                    animation.onfinish = () => animation.cancel();
                }
            }

            function closePicker() {
                if (!activePicker || activePicker.closing) return;

                const state = activePicker;
                const { picker, trigger, animation } = state;
                const style = getComputedStyle(picker);
                const visibleFrame = { transform: style.transform, opacity: style.opacity };
                animation?.cancel();

                function finishClose() {
                    state.animation?.cancel();
                    activePicker = null;
                    picker.close();
                    trigger.focus({ preventScroll: true });
                }

                if (reducedMotion.matches || !trigger.getClientRects().length) {
                    finishClose();
                    return;
                }

                state.closing = true;
                state.animation = picker.animate([visibleFrame, buttonFrame(picker, trigger)], {
                    duration: 200, easing: 'ease-in', fill: 'both'
                });
                state.animation.onfinish = finishClose;
            }

            function isPickerBackdrop(event) {
                if (event.target !== activePicker?.picker) return false;

                const { left, right, top, bottom } = event.target.getBoundingClientRect();
                return event.clientX < left || event.clientX >= right || event.clientY < top || event.clientY >= bottom;
            }

            accordion.addEventListener('pointerdown', event => {
                if (activePicker) activePicker.backdropPress = event.button === 0 && isPickerBackdrop(event);
            });

            accordion.addEventListener('click', event => {
                if (activePicker?.backdropPress && isPickerBackdrop(event)) {
                    closePicker();
                    return;
                }

                const { target } = event;
                const trigger = target.closest('[data-open-recipients]');
                if (trigger) {
                    openPicker(trigger);
                    return;
                }

                if (target.closest('[data-close-recipients]')) closePicker();
            });

            accordion.addEventListener('cancel', event => {
                if (event.target !== activePicker?.picker) return;

                event.preventDefault();
                closePicker();
            }, true);

            function refreshAppRecipients(form) {
                const labels = Array.from(form.querySelectorAll('[data-recipient-label]:checked'), checkbox => checkbox.dataset.recipientLabel);
                updateRecipientList(form.querySelector('[data-recipient-summary="app"]'), labels);
            }

            accordion.addEventListener('change', ({ target }) => {
                if (target.matches('[data-recipient-label]')) refreshAppRecipients(target.form);
            });

            accordion.addEventListener('input', ({ target }) => {
                if (!target.matches('[data-recipient-search]')) return;

                const picker = target.closest('dialog');
                const query = target.value.trim().toLowerCase();
                let hasMatches = false;

                picker.querySelectorAll('.recipient-option').forEach(option => {
                    option.hidden = !option.textContent.trim().toLowerCase().includes(query);
                    hasMatches ||= !option.hidden;
                });
                picker.querySelector('[data-no-matching-people]').hidden = hasMatches;
                picker.querySelector('.recipient-options').scrollTop = 0;
            });

            accordion.addEventListener('keydown', event => {
                if (event.key === 'Escape' && activePicker && activePicker.picker.contains(event.target)) {
                    event.preventDefault();
                    closePicker();
                } else if (event.key === 'Enter' && event.target.matches('[data-no-picker-submit]')) {
                    event.preventDefault();
                }
            });
