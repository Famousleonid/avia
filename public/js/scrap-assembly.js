// Both forms send the order seen by the user. The server rechecks availability under lock.
window.updateScrapAssembly = function (form) {
    const fields = form.elements;
    const select = fields.assembly_id;
    const active = fields.decision.value === 'order_new' && select.options.length > 0;
    select.disabled = form.querySelector('[data-scrap-assembly]').hidden = !active;
    const option = active && select.value ? select.selectedOptions[0].dataset : {};
    const order = Number(option.order || 0);
    const archived = order && option.archived === '1';
    const partial = option.partial === '1';
    const expected = fields.expected_order_id;
    expected.disabled = !active || !select.value;
    expected.value = String(order);
    const verify = fields.confirm_archived_order;
    if (!archived || verify.value !== String(order)) verify.checked = false;
    verify.value = String(order);
    verify.disabled = form.querySelector('[data-archive-confirm]').hidden = !archived;
    const note = form.querySelector('[data-existing-assy]');
    note.hidden = option.existing !== '1';
    note.classList.toggle('text-warning-emphasis', !!archived || partial);
    if (partial) {
        note.textContent = 'Only part of this quantity is available. Check Parts List before scrapping.';
    } else if (archived) {
        note.textContent = 'Order #' + order + ' references an archived part. Verify it before reuse.';
    } else if (order) {
        note.textContent = 'Use existing order #' + order + '. Quantity will stay the same.';
    } else {
        note.textContent = 'All ordered units are already assigned. A new order will be added for this part.';
    }
    select.setCustomValidity(partial ? note.textContent : '');
    return !!order || partial;
};
