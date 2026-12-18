(() => {
    document.querySelectorAll('[data-correction-calendar]').forEach(root => {
        const values = Object.fromEntries([...root.querySelectorAll('[data-correction-value]')].map(input => [input.dataset.correctionValue, input]));
        const panel = root.querySelector('[data-correction-panel]');
        const days = root.querySelector('[data-correction-days]');
        const heading = root.querySelector('[data-correction-month]');
        const hint = root.querySelector('[data-correction-hint]');
        const next = root.querySelector('[data-correction-next]');
        const max = root.dataset.maxDate;
        const parse = value => /^\d{4}-\d{2}-\d{2}$/.test(value) ? new Date(`${value}T12:00:00`) : null;
        const iso = date => `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
        const display = value => value ? value.split('-').reverse().join('/') : 'Pilih tanggal';
        let active = 'attendance_date';
        let visible = parse(values.attendance_date.value) || parse(max);
        visible = new Date(visible.getFullYear(), visible.getMonth(), 1, 12);
        const close = () => {
            panel.hidden = true;
            root.querySelectorAll('[data-correction-open]').forEach(button => button.setAttribute('aria-expanded', 'false'));
        };
        const render = () => {
            root.querySelectorAll('[data-correction-label]').forEach(label => { label.textContent = display(values[label.dataset.correctionLabel].value); });
            root.querySelectorAll('[data-correction-open]').forEach(button => button.setAttribute('aria-expanded', String(!panel.hidden && button.dataset.correctionOpen === active)));
            heading.textContent = new Intl.DateTimeFormat('id-ID', { month: 'long', year: 'numeric' }).format(visible);
            hint.textContent = active === 'attendance_date' ? 'Pilih tanggal awal koreksi' : 'Pilih tanggal akhir koreksi';
            next.disabled = iso(visible).slice(0, 7) >= max.slice(0, 7);
            days.replaceChildren();
            const start = values.attendance_date.value;
            const end = values.end_date.value;
            for (let i = 0; i < visible.getDay(); i++) days.append(document.createElement('span'));
            const count = new Date(visible.getFullYear(), visible.getMonth() + 1, 0).getDate();
            for (let day = 1; day <= count; day++) {
                const date = new Date(visible.getFullYear(), visible.getMonth(), day, 12);
                const value = iso(date);
                const button = document.createElement('button');
                button.type = 'button';
                button.textContent = day;
                button.disabled = value > max;
                button.classList.toggle('is-edge', value === start || value === end);
                button.classList.toggle('is-range', Boolean(start && end && value > start && value < end));
                button.classList.toggle('is-today', value === max);
                button.setAttribute('aria-label', new Intl.DateTimeFormat('id-ID', { dateStyle: 'full' }).format(date));
                button.setAttribute('aria-pressed', String(value === values[active].value));
                button.addEventListener('click', () => choose(value));
                days.append(button);
            }
        };
        const choose = value => {
            if (value > max) return;
            values[active].value = value;
            if (active === 'attendance_date') {
                if (!values.end_date.value || values.end_date.value < value) values.end_date.value = value;
                active = 'end_date';
            } else {
                if (!values.attendance_date.value || value < values.attendance_date.value) values.attendance_date.value = value;
                close();
            }
            render();
        };
        root.querySelectorAll('[data-correction-open]').forEach(button => button.addEventListener('click', () => {
            active = button.dataset.correctionOpen;
            const date = parse(values[active].value) || parse(max);
            visible = new Date(date.getFullYear(), date.getMonth(), 1, 12);
            panel.hidden = false;
            render();
        }));
        root.querySelector('[data-correction-prev]').addEventListener('click', () => { visible.setMonth(visible.getMonth() - 1); render(); });
        next.addEventListener('click', () => { if (!next.disabled) { visible.setMonth(visible.getMonth() + 1); render(); } });
        root.querySelector('[data-correction-today]').addEventListener('click', () => { visible = parse(max); visible.setDate(1); choose(max); });
        root.querySelector('[data-correction-close]').addEventListener('click', close);
        root.addEventListener('keydown', event => {
            if (event.key === 'Escape' && !panel.hidden) { event.preventDefault(); event.stopPropagation(); close(); root.querySelector(`[data-correction-open="${active}"]`).focus(); }
        });
        root.closest('dialog')?.addEventListener('close', close);
        document.addEventListener('click', event => { if (!root.contains(event.target)) close(); });
        render();
    });
})();
