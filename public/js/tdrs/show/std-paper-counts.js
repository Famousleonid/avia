(() => {
    if (typeof BroadcastChannel !== 'function') return;
    const channel = new BroadcastChannel(`avia.std-papers.${window.currentWorkorderId}`);
    let pending = false;
    let request = null;

    async function refreshCounts() {
        const papers = document.getElementById('tdr-std-paper-group');
        if (!papers?.dataset.stdPapersUrl) return;

        request?.abort();
        const currentRequest = new AbortController();
        request = currentRequest;
        pending = true;
        try {
            const response = await fetch(papers.dataset.stdPapersUrl, {
                headers: { Accept: 'application/json' },
                cache: 'no-store',
                signal: currentRequest.signal,
            });
            if (!response.ok) return;
            const { std } = await response.json();
            if (currentRequest.signal.aborted || !papers.isConnected) return;
            const freshPapers = new DOMParser().parseFromString(std, 'text/html').getElementById(papers.id);
            if (!freshPapers) return;

            for (const tile of papers.querySelectorAll('[data-std-paper]')) {
                const currentBadge = tile.querySelector('.badge');
                const freshBadge = freshPapers.querySelector(`[data-std-paper="${tile.dataset.stdPaper}"] .badge`);
                if (freshBadge && currentBadge) currentBadge.replaceWith(freshBadge);
                else if (freshBadge) tile.append(freshBadge);
                else currentBadge?.remove();
            }
            pending = false;
        } catch {
            // Retry the read on return to TDR; the form update has already been saved.
        } finally {
            if (request === currentRequest) request = null;
        }
    }

    channel.addEventListener('message', (event) => {
        if (event.data === 'saved') void refreshCounts();
    });
    window.addEventListener('focus', () => {
        if (pending && !request) void refreshCounts();
    });
})();
