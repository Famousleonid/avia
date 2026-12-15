<script>
    window.MainPartsConfig = {
        number: @json((string) $current_workorder->number),
        loadingHtml: document.getElementById('mainPartsLoadingTemplate').innerHTML,
        partsUrl: @json(route('mains.parts', $current_workorder)),
        coverageUrl: @json(route('mains.parts', ['workorder' => $current_workorder, 'summary' => 1])),
        receiptUrl: @json(route('workorders.part-receipt.update', $current_workorder)),
        paintReceiptUrl: @json(route('workorders.part-receipt.paint', $current_workorder)),
        transferFormUrl: @json(route('transfers.transferForm', ':id')),
        transferSourcesUrl: @json(route('workorders.log-card-transfer.sources', $current_workorder)),
        transferStoreUrl: @json(route('workorders.log-card-transfer.store', $current_workorder)),
        transferDestroyUrl: @json(route('workorders.log-card-transfer.destroy', $current_workorder)),
    };
    (() => {
        const config = window.MainPartsConfig;
        const coverage = document.getElementById('mainPartsReserve' + config.number);
        if (coverage) {
            const status = coverage.querySelector('[data-main-parts-coverage-status]');
            config.updateReserve = data => {
                if (!data?.reserveRequired || !data?.reservePercentages) return false;

                coverage.querySelectorAll('[data-main-parts-reserve]').forEach(badge => {
                    const group = badge.dataset.mainPartsReserve;
                    const label = group.toUpperCase();
                    const required = data.reserveRequired[group];
                    const percent = data.reservePercentages[group];
                    const value = badge.querySelector('strong');
                    const known = Number.isFinite(percent);

                    badge.querySelector('span').textContent = required ? label : `No ${label}`;
                    value.hidden = !required;
                    value.textContent = known ? `${percent}%` : 'No data';
                    value.dataset.tone = !known ? '' : percent < 50 ? 'low' : percent <= 95 ? 'partial' : 'ready';
                    badge.hidden = false;
                });
                status.hidden = true;
                return true;
            };

            fetch(config.coverageUrl, {headers: {'Accept': 'application/json', 'X-No-Spinner': '1'}, cache: 'no-store'})
                .then(response => {
                    if (!response.ok || response.redirected) throw new Error('Could not load parts coverage.');
                    return response.json();
                })
                .then(data => {
                    if (!status.hidden && !config.updateReserve(data)) throw new Error('Invalid parts coverage response.');
                })
                .catch(() => { if (!status.hidden) status.textContent = 'Coverage unavailable'; });
        }

        let scriptPromise;
        const openParts = () => {
            const modal = document.getElementById('partsModal' + window.MainPartsConfig.number);
            if (!window.MainParts?.loaded && modal.getAttribute('aria-busy') !== 'true') {
                modal.querySelector('.modal-body').innerHTML = window.MainPartsConfig.loadingHtml;
                modal.setAttribute('aria-busy', 'true');
            }
            if (!scriptPromise) {
                scriptPromise = new Promise((resolve, reject) => {
                    const script = document.createElement('script');
                    script.src = @json(asset('js/mains/parts.js')) + '?v={{ filemtime(public_path('js/mains/parts.js')) }}';
                    script.onload = resolve;
                    script.onerror = () => { script.remove(); scriptPromise = null; reject(new Error('Could not load parts controls.')); };
                    document.head.appendChild(script);
                });
            }
            scriptPromise.then(() => window.MainParts.load()).catch(() => {
                modal.setAttribute('aria-busy', 'false');
                const body = document.querySelector('#partsModal' + window.MainPartsConfig.number + ' .modal-body');
                if (body) body.innerHTML = '<p class="text-danger" role="alert">Could not load parts.</p><button type="button" class="btn btn-outline-info" data-main-parts-retry>Retry</button>';
                window.showNotification('Could not load parts. Please retry.', 'error');
            });
        };
        document.addEventListener('show.bs.modal', event => {
            if (event.target.id === 'partsModal' + window.MainPartsConfig.number) openParts();
        });
        document.addEventListener('click', event => {
            if (event.target.closest('[data-main-parts-retry]')) openParts();
        });
    })();
</script>
