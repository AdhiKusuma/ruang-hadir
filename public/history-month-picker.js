(() => {
    const picker = document.querySelector('[data-history-month-picker]');
    if (!picker) return;
    const year = picker.querySelector('[data-history-year]');
    const update = () => {
        picker.querySelectorAll('[data-history-month]').forEach(link => {
            const value = `${year.value}-${link.dataset.historyMonth.padStart(2, '0')}`;
            const future = value > picker.dataset.currentMonth;
            const selected = value === picker.dataset.selectedMonth;
            const url = new URL(picker.dataset.dashboardUrl, window.location.href);
            url.searchParams.set('history_month', value);
            url.hash = 'history';
            link.href = url.href;
            link.classList.toggle('is-future', future);
            link.classList.toggle('is-selected', selected);
            if (future) { link.setAttribute('aria-disabled', 'true'); link.tabIndex = -1; }
            else { link.removeAttribute('aria-disabled'); link.removeAttribute('tabindex'); }
            if (selected) link.setAttribute('aria-current', 'date');
            else link.removeAttribute('aria-current');
        });
    };
    year.addEventListener('change', update);
    picker.addEventListener('click', event => {
        if (event.target.closest('[aria-disabled="true"]')) event.preventDefault();
    });
    document.addEventListener('click', event => {
        if (!picker.contains(event.target)) picker.open = false;
    });
    document.addEventListener('keydown', event => {
        if (event.key === 'Escape' && picker.open) {
            picker.open = false;
            picker.querySelector('summary').focus();
        }
    });
    update();
})();
