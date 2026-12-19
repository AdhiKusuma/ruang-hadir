(() => {
    const announcements = [...document.querySelectorAll('[data-announcement]')];
    const update = () => announcements.forEach(article => {
        const body = article.querySelector('.announcement-body');
        const button = article.querySelector('[data-announcement-toggle]');
        if (!body || !button || !body.getClientRects().length) return;
        button.hidden = button.getAttribute('aria-expanded') !== 'true' && body.scrollHeight <= body.clientHeight + 1;
    });
    announcements.forEach(article => {
        const button = article.querySelector('[data-announcement-toggle]');
        button?.addEventListener('click', () => {
            const expanded = button.getAttribute('aria-expanded') !== 'true';
            article.classList.toggle('is-expanded', expanded);
            button.setAttribute('aria-expanded', String(expanded));
            button.textContent = expanded ? 'Tampilkan ringkas' : 'Baca selengkapnya';
            update();
        });
    });
    window.addEventListener('resize', update);
    window.addEventListener('hashchange', () => requestAnimationFrame(update));
    document.fonts?.ready.then(update);
    requestAnimationFrame(() => {
        update();
        const id = new URLSearchParams(window.location.search).get('announcement');
        if (!id || !/^\d+$/.test(id)) return;
        const article = document.getElementById(`announcement-${id}`);
        if (!article || !article.getClientRects().length) return;
        const button = article.querySelector('[data-announcement-toggle]');
        article.classList.add('is-expanded', 'is-notification-target');
        if (button) {
            button.hidden = false;
            button.setAttribute('aria-expanded', 'true');
            button.textContent = 'Tampilkan ringkas';
        }
        article.focus({ preventScroll: true });
        article.scrollIntoView({ block: 'center', behavior: 'auto' });
    });
})();
