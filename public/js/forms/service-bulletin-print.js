(function () {
    'use strict';

    function refresh() {
        const form = document.querySelector('.sb-log-form');
        const pages = Array.from(form?.querySelectorAll('.sb-form-page') || []);
        if (!pages.length) return;
        pages.forEach(page => page.querySelectorAll('.sb-blank-row').forEach(row => row.remove()));
        const rows = pages.flatMap(page => Array.from(page.querySelector('.sb-table tbody').rows))
            .filter(row => !row.classList.contains('sb-notes-row'));
        const pairs = rows.map(row => ({row, notes: row.nextElementSibling?.classList.contains('sb-notes-row') ? row.nextElementSibling : null}));
        const firstPage = pages[0];
        const template = firstPage.cloneNode(true);
        template.querySelector('.sb-table tbody').replaceChildren();
        template.querySelectorAll('.system-print-qr, script, style').forEach(element => element.remove());
        const measure = template.cloneNode(true);
        measure.classList.add('sb-print-measure');
        measure.setAttribute('aria-hidden', 'true');
        document.body.append(measure);
        const table = measure.querySelector('.sb-table');
        const body = table.tBodies[0];
        const style = getComputedStyle(measure);
        // Letter landscape: actual sheet height, less margins, header, table heading and footer.
        const capacity = 8.5 * 96 - parseFloat(style.paddingTop) - parseFloat(style.paddingBottom)
            - measure.querySelector('.sb-page-header').getBoundingClientRect().height
            - measure.querySelector('.sb-page-footer').getBoundingClientRect().height
            - table.tHead.getBoundingClientRect().height - 4;
        const baseFont = parseFloat(getComputedStyle(document.documentElement).getPropertyValue('--sb-table-font-size'));
        const groups = [[]];
        let used = 0;
        pairs.forEach(pair => {
            pair.row.style.removeProperty('--sb-table-font-size');
            const copy = pair.row.cloneNode(true);
            body.replaceChildren(copy);
            let height = copy.getBoundingClientRect().height;
            // An exceptionally long individual bulletin must also fit without being cut off.
            let font = baseFont;
            while (height > capacity && font > 1) {
                font = Math.max(1, font - 0.25);
                copy.style.setProperty('--sb-table-font-size', font + 'pt');
                height = copy.getBoundingClientRect().height;
            }
            if (font !== baseFont) pair.row.style.setProperty('--sb-table-font-size', font + 'pt');
            let group = groups[groups.length - 1];
            if (group.length && (used + height > capacity || group.length >= (groups.length === 1 ? 10 : 9))) {
                groups.push([]);
                group = groups[groups.length - 1];
                used = 0;
            }
            group.push({...pair, height});
            used += height;
        });
        measure.remove();
        pages.slice(1).forEach(page => page.remove());
        firstPage.querySelector('.sb-table tbody').replaceChildren();
        let previous = firstPage;
        groups.forEach((group, index) => {
            const page = index === 0 ? firstPage : template.cloneNode(true);
            if (index) previous.after(page);
            previous = page;
            const tbody = page.querySelector('.sb-table tbody');
            group.forEach(pair => { tbody.append(pair.row); if (pair.notes) tbody.append(pair.notes); });
            page.querySelector('.sb-page-footer div:nth-child(2)').textContent = (index + 1) + ' of ' + groups.length;
            // Presentation-only filler rows: no names or inputs, never saved as records.
            const available = capacity - group.reduce((sum, pair) => sum + pair.height, 0);
            const count = Math.floor(available / 52);
            for (let i = 0; i < count; i++) {
                const row = tbody.insertRow();
                row.className = 'sb-blank-row';
                row.setAttribute('aria-hidden', 'true');
                for (let column = 0; column < 12; column++) row.insertCell().style.height = Math.floor(available / count) + 'px';
            }
        });
    }

    window.ServiceBulletinPrintLayout = {refresh};
})();
