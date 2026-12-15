(() => {
    document.querySelectorAll('[data-report-range]').forEach((root) => {
        const from = root.querySelector('[data-range-from]');
        const to = root.querySelector('[data-range-to]');
        const popover = root.querySelector('[data-range-popover]');
        const toggle = root.querySelector('[data-range-toggle]');
        const days = root.querySelector('[data-range-days]');
        const monthLabel = root.querySelector('[data-range-month]');
        const summary = root.querySelector('[data-range-summary]');
        const hint = root.querySelector('[data-range-hint]');
        const parse = (value) => { const [y, m, d] = value.split('-').map(Number); return new Date(y, m - 1, d, 12); };
        const iso = (date) => [date.getFullYear(), String(date.getMonth() + 1).padStart(2, '0'), String(date.getDate()).padStart(2, '0')].join('-');
        const display = (value) => value.split('-').reverse().join('/');
        let visible = from.value ? parse(from.value) : parse(root.dataset.today);
        let choosingEnd = false;
        let dragStart = null;
        let dragEnd = null;
        let dragged = false;
        let suppressClick = false;
        const isApprovalRange = Boolean(root.closest('.approval-filter-grid'));
        const popoverMarker = isApprovalRange ? document.createComment('date-range-popover') : null;
        if (popoverMarker) popover.parentNode.insertBefore(popoverMarker, popover);
        const paint = (start = from.value, end = choosingEnd ? from.value : to.value) => {
            const low = start <= end ? start : end;
            const high = start <= end ? end : start;
            days.querySelectorAll('.report-range-day').forEach((button) => {
                const value = button.dataset.date;
                const weekday = Number(button.dataset.weekday);
                const selected = Boolean(low && high) && value >= low && value <= high;
                button.setAttribute('aria-pressed', String(selected));
                button.classList.toggle('in-range', selected);
                button.classList.toggle('is-edge', selected && (value === low || value === high));
                button.classList.toggle('range-row-start', selected && (value === low || weekday === 0));
                button.classList.toggle('range-row-end', selected && (value === high || weekday === 6));
            });
        };
        const updateSummary = () => { summary.textContent = from.value && to.value ? `${display(from.value)} – ${display(to.value)}` : 'Semua tanggal'; };
        const commit = (start, end) => {
            from.value = start <= end ? start : end;
            to.value = start <= end ? end : start;
            choosingEnd = false;
            hint.textContent = root.dataset.completeMessage;
            updateSummary();
            paint();
        };
        const render = () => {
            monthLabel.textContent = new Intl.DateTimeFormat('id-ID', { month: 'long', year: 'numeric' }).format(visible);
            days.replaceChildren();
            const first = new Date(visible.getFullYear(), visible.getMonth(), 1, 12);
            const count = new Date(visible.getFullYear(), visible.getMonth() + 1, 0).getDate();
            for (let i = 0; i < first.getDay(); i++) days.append(document.createElement('span'));
            for (let day = 1; day <= count; day++) {
                const date = new Date(visible.getFullYear(), visible.getMonth(), day, 12);
                const value = iso(date);
                const button = document.createElement('button');
                button.type = 'button';
                button.dataset.date = value;
                button.dataset.weekday = String(date.getDay());
                button.className = 'report-range-day';
                button.setAttribute('aria-label', display(value));
                const number = document.createElement('span');
                number.textContent = day;
                button.append(number);
                button.addEventListener('click', () => {
                    if (suppressClick) { suppressClick = false; return; }
                    if (choosingEnd) commit(from.value, value);
                    else {
                        from.value = value;
                        to.value = value;
                        choosingEnd = true;
                        hint.textContent = 'Pilih tanggal akhir atau seret untuk memilih rentang';
                        updateSummary();
                        paint();
                    }
                });
                days.append(button);
            }
            paint();
        };
        const dayAt = (event) => document.elementFromPoint(event.clientX, event.clientY)?.closest('.report-range-day');
        days.addEventListener('pointerdown', (event) => {
            const button = event.target.closest('.report-range-day');
            if (!button) return;
            dragStart = button.dataset.date;
            dragEnd = dragStart;
            dragged = false;
        });
        document.addEventListener('pointermove', (event) => {
            if (!dragStart) return;
            const button = dayAt(event);
            if (!button || !days.contains(button)) return;
            dragEnd = button.dataset.date;
            if (dragEnd !== dragStart) dragged = true;
            if (dragged) paint(dragStart, dragEnd);
        });
        document.addEventListener('pointerup', (event) => {
            if (!dragStart) return;
            const button = dayAt(event);
            const end = button && days.contains(button) ? button.dataset.date : dragEnd;
            if (dragged && end) {
                commit(dragStart, end);
                suppressClick = true;
                setTimeout(() => { suppressClick = false; }, 0);
            }
            dragStart = null;
            dragEnd = null;
            dragged = false;
        });
        root.querySelector('[data-range-clear]')?.addEventListener('click', () => {
            from.value = ''; to.value = ''; choosingEnd = false;
            hint.textContent = 'Klik tanggal awal, lalu tanggal akhir';
            updateSummary(); paint(); close();
        });
        document.addEventListener('pointercancel', () => { dragStart = null; dragEnd = null; dragged = false; paint(); });
        const placeApprovalPopover = () => {
            if (!isApprovalRange || popover.hidden) return;
            const triggerRect = toggle.getBoundingClientRect();
            const gutter = 12;
            const width = Math.min(340, window.innerWidth - (gutter * 2));
            const height = Math.min(popover.scrollHeight, window.innerHeight - (gutter * 2));
            const left = Math.min(Math.max(gutter, triggerRect.left), window.innerWidth - width - gutter);
            const below = triggerRect.bottom + 8;
            const above = triggerRect.top - height - 8;
            const top = below + height <= window.innerHeight - gutter || above < gutter ? below : above;
            popover.style.width = `${width}px`;
            popover.style.left = `${left}px`;
            popover.style.top = `${Math.max(gutter, top)}px`;
        };
        const openApprovalPopover = () => {
            if (!isApprovalRange) return;
            document.body.appendChild(popover);
            popover.classList.add('is-portal');
        };
        const restoreApprovalPopover = () => {
            if (!isApprovalRange || !popoverMarker?.parentNode) return;
            popoverMarker.parentNode.insertBefore(popover, popoverMarker.nextSibling);
            popover.classList.remove('is-portal');
            popover.removeAttribute('style');
        };
        const close = () => {
            popover.hidden = true;
            toggle.setAttribute('aria-expanded', 'false');
            choosingEnd = false;
            paint();
            restoreApprovalPopover();
        };
        root.closest('form')?.addEventListener('submit', close);
        toggle.addEventListener('click', () => {
            const opening = popover.hidden;
            if (opening) openApprovalPopover();
            popover.hidden = !opening;
            toggle.setAttribute('aria-expanded', String(opening));
            if (opening) {
                render();
                placeApprovalPopover();
            } else close();
        });
        root.querySelector('[data-range-prev]').addEventListener('click', () => { visible = new Date(visible.getFullYear(), visible.getMonth() - 1, 1, 12); render(); });
        root.querySelector('[data-range-next]').addEventListener('click', () => { visible = new Date(visible.getFullYear(), visible.getMonth() + 1, 1, 12); render(); });
        root.querySelector('[data-range-close]').addEventListener('click', close);
        document.addEventListener('pointerdown', (event) => { if (!root.contains(event.target) && !popover.contains(event.target)) close(); });
        document.addEventListener('keydown', (event) => { if (event.key === 'Escape' && !popover.hidden) { close(); toggle.focus(); } });
        window.addEventListener('resize', placeApprovalPopover);
        window.addEventListener('scroll', placeApprovalPopover, true);
        updateSummary();
    });
})();
