/**
 * PdfBadgeHandler - управление бейджем с количеством PDF файлов
 * Обновляет бейдж с количеством загруженных PDF файлов для рабочего заказа
 */

const PdfBadgeHandler = {
    setCount(count) {
        const badge = document.getElementById('pdfCountBadge');
        if (!badge) return;
        badge.textContent = count > 0 ? count : '';
        badge.classList.toggle('d-none', count === 0);
    },
    /**
     * Обновляет бейдж с количеством PDF файлов
     * @param {number|string} workorderId - ID рабочего заказа
     */
    async updatePdfCountBadge(workorderId) {
        const pdfBadge = document.getElementById('pdfCountBadge');
        if (!pdfBadge) {
            return;
        }

        try {
            const response = await fetch(`/workorders/${workorderId}/pdfs`);
            if (!response.ok) {
                return;
            }

            const data = await response.json();
            const pdfCount = Array.isArray(data.pdfs) ? data.pdfs.length : 0;

            this.setCount(pdfCount);
        } catch (error) {
            console.error('Failed to load PDF count:', error);
        }
    },

    /**
     * Инициализирует бейдж при загрузке страницы
     * @param {number|string} workorderId - ID рабочего заказа
     */
    init(workorderId) {
        if (document.getElementById('pdfCountBadge')?.dataset.countLoaded === '1') return;
        if (workorderId) {
            this.updatePdfCountBadge(workorderId);
        }
    }
};




