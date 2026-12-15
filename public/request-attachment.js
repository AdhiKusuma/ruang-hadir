(() => {
    const minimumBytes = 1024 * 1024;
    const maximumEdge = 3200;
    const maximumBytes = Number(document.currentScript?.dataset.maxBytes) || 5 * minimumBytes;

    const formatSize = (bytes) => `${(bytes / minimumBytes).toLocaleString('id-ID', { maximumFractionDigits: 1 })} MB`;

    async function optimizePhoto(file) {
        // A PDF or PNG may contain fine text and is often compressed already.
        // Keep those files and small JPEGs exactly as supplied.
        if (file.type !== 'image/jpeg' || file.size < minimumBytes || typeof createImageBitmap !== 'function') {
            return file;
        }

        const bitmap = await createImageBitmap(file);
        const scale = Math.min(1, maximumEdge / Math.max(bitmap.width, bitmap.height));
        const canvas = document.createElement('canvas');
        canvas.width = Math.max(1, Math.round(bitmap.width * scale));
        canvas.height = Math.max(1, Math.round(bitmap.height * scale));

        try {
            const context = canvas.getContext('2d', { alpha: false });
            if (!context) return file;

            context.imageSmoothingQuality = 'high';
            context.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
            const blob = await new Promise((resolve) => canvas.toBlob(resolve, 'image/jpeg', 0.9));
            // Re-encoding is useful only when it makes a material difference.
            if (!blob || blob.size >= file.size * 0.8) return file;

            return new File([blob], file.name, { type: 'image/jpeg', lastModified: file.lastModified });
        } finally {
            bitmap.close();
            canvas.width = 0;
            canvas.height = 0;
        }
    }

    document.querySelectorAll('#request-sheet input[name="attachment"], #correction-sheet input[name="attachment"], #edit-request-sheet input[name="attachment"]').forEach((input) => {
        const form = input.form;
        const pickerLabel = input.closest('.file-picker')?.querySelector('[data-file-name]');
        const status = pickerLabel || document.createElement('small');
        if (!pickerLabel) {
            status.className = 'muted';
            input.insertAdjacentElement('afterend', status);
        }
        status.setAttribute('aria-live', 'polite');

        let pending = null;
        let selection = 0;

        input.addEventListener('change', () => {
            const original = input.files?.[0];
            const currentSelection = ++selection;
            if (!original) {
                status.textContent = pickerLabel ? 'Belum ada file dipilih' : '';
                return;
            }

            status.textContent = original.type === 'image/jpeg' && original.size >= minimumBytes
                ? 'Menyiapkan foto…'
                : `${original.name} · ${formatSize(original.size)}`;

            const task = optimizePhoto(original).then((result) => {
                if (currentSelection !== selection || input.files?.[0] !== original) return;
                if (result !== original) {
                    try {
                        const transfer = new DataTransfer();
                        transfer.items.add(result);
                        input.files = transfer.files;
                    } catch (_) {
                        result = original;
                    }
                }
                status.textContent = result === original
                    ? `${original.name} · ${formatSize(original.size)}`
                    : `${original.name} · ${formatSize(result.size)} (semula ${formatSize(original.size)})`;
            }).catch(() => {
                if (currentSelection === selection) status.textContent = `${original.name} · ${formatSize(original.size)}`;
            });

            pending = task;
            task.finally(() => { if (pending === task) pending = null; });
        });

        form?.addEventListener('submit', async (event) => {
            if (!pending && (!input.files?.[0] || input.files[0].size <= maximumBytes)) return;
            event.preventDefault();
            const submitter = event.submitter;
            while (pending) await pending;
            if (input.files?.[0]?.size > maximumBytes) {
                status.textContent = `Berkas masih melebihi ${formatSize(maximumBytes)}. Pilih berkas yang lebih kecil.`;
                input.focus();
                return;
            }
            form.requestSubmit(submitter || undefined);
        });
    });
})();
