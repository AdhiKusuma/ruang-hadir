(() => {
    const form = document.querySelector('.attendance-report-screen .admin-report-filters');
    const branch = form?.querySelector('[data-report-branch]');
    const type = form?.querySelector('[data-report-type]');
    const office = form?.querySelector('[data-report-office]');
    if (!branch || !type || !office) return;

    const refreshOffices = () => {
        const selectedType = type.value.toLocaleLowerCase('id');
        for (const option of office.options) {
            if (option.value === '') continue;
            option.hidden = (branch.value !== '' && option.dataset.branchId !== branch.value)
                || (selectedType !== '' && option.dataset.officeType?.toLocaleLowerCase('id') !== selectedType);
        }
        if (office.selectedOptions[0]?.hidden) office.value = '';
        office.dispatchEvent(new Event('change', { bubbles: true }));
    };

    branch.addEventListener('change', () => {
        if (branch.value && ['Kantor pusat', 'Kantor wilayah'].includes(type.value)) {
            type.value = '';
            type.dispatchEvent(new Event('change', { bubbles: true }));
        }
        refreshOffices();
    });
    type.addEventListener('change', () => {
        if (['Kantor pusat', 'Kantor wilayah'].includes(type.value) && branch.value) {
            branch.value = '';
            branch.dispatchEvent(new Event('change', { bubbles: true }));
        }
        refreshOffices();
    });
    refreshOffices();
})();
