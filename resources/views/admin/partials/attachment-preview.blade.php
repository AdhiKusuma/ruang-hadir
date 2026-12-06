<dialog id="attachment-preview-dialog" class="attachment-preview-dialog" aria-labelledby="attachment-preview-title">
    <div class="attachment-preview-heading"><h2 id="attachment-preview-title">Lampiran pengajuan</h2><button type="button" class="admin-reset-close" data-preview-close aria-label="Tutup preview">×</button></div>
    <p data-preview-status role="status">Memuat lampiran…</p>
    <div class="attachment-preview-content" data-preview-content></div>
    <div class="attachment-preview-footer"><a data-preview-open target="_blank" rel="noopener">Buka di tab baru</a><button type="button" class="button button-secondary" data-preview-close>Tutup</button></div>
</dialog>
<script>
(() => {
    const dialog = document.querySelector('#attachment-preview-dialog');
    const content = dialog.querySelector('[data-preview-content]');
    const status = dialog.querySelector('[data-preview-status]');
    let pending;
    let objectUrl;
    const clear = () => {
        pending?.abort();
        content.replaceChildren();
        if (objectUrl) URL.revokeObjectURL(objectUrl);
        objectUrl = null;
    };
    document.querySelectorAll('a[href*="/requests/"][href*="/attachment"]').forEach(link => {
        link.addEventListener('click', async event => {
            event.preventDefault();
            clear();
            const url = new URL(link.href);
            url.searchParams.set('preview', '1');
            dialog.querySelector('[data-preview-open]').href = url.href;
            status.textContent = 'Memuat lampiran…';
            dialog.showModal();
            const controller = new AbortController();
            pending = controller;
            try {
                const response = await fetch(url, { signal: controller.signal, headers: { Accept: 'image/jpeg,image/png,application/pdf' } });
                if (!response.ok) throw new Error();
                const blob = await response.blob();
                if (controller.signal.aborted) return;
                if (!['image/jpeg', 'image/png', 'application/pdf'].includes(blob.type)) throw new Error();
                objectUrl = URL.createObjectURL(blob);
                const frame = document.createElement(blob.type === 'application/pdf' ? 'iframe' : 'img');
                if (frame.tagName === 'IMG') frame.alt = 'Lampiran pengajuan pegawai';
                else frame.title = 'Preview lampiran PDF';
                frame.src = objectUrl;
                content.appendChild(frame);
                status.textContent = blob.type === 'application/pdf' ? 'Jika PDF tidak tampil, gunakan Buka di tab baru.' : '';
            } catch (error) {
                if (error.name !== 'AbortError') status.textContent = 'Lampiran tidak dapat dimuat. Coba buka di tab baru atau ulangi beberapa saat lagi.';
            }
        });
    });
    dialog.querySelectorAll('[data-preview-close]').forEach(button => button.addEventListener('click', () => dialog.close()));
    dialog.addEventListener('close', clear);
})();
</script>
