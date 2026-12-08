/* Presentation only: responsive navigation, table access and status colours. */
(() => {
    'use strict';
    if (!document.body.classList.contains('bbl-admin')) return;
    const main = document.querySelector('.main');
    if (main && !main.id) main.id = 'admin-content';
    if (main && !main.hasAttribute('tabindex')) main.setAttribute('tabindex', '-1');
    const skipLink = document.querySelector('.admin-skip-link');
    if (main && skipLink) skipLink.setAttribute('href', `#${main.id}`);

    const menu = document.querySelector('.bbl-admin-menu');
    const mobile = window.matchMedia('(max-width: 900px)');
    if (menu) {
        const setMenuMode = () => { menu.open = !mobile.matches; };
        setMenuMode();
        mobile.addEventListener('change', setMenuMode);
        menu.addEventListener('toggle', () => {
            if (!mobile.matches && !menu.open) menu.open = true;
        });
    }

    document.querySelectorAll('.main table').forEach((table, index) => {
        let region = table.parentElement;
        if (!region.matches('.table-container, .table-wrap, .table-scroll, .bbl-admin-table-scroll')) {
            region = document.createElement('div');
            table.before(region);
            region.append(table);
        }
        region.classList.add('bbl-admin-table-scroll');
        region.tabIndex = 0;
        region.setAttribute('role', 'region');
        if (!region.hasAttribute('aria-label') && !region.hasAttribute('aria-labelledby')) {
            const heading = table.closest('.card, .panel, .table-card')?.querySelector('h2, h3');
            region.setAttribute('aria-label', (table.caption?.textContent.trim() || heading?.textContent.trim() || `Data table ${index + 1}`) + ' — scroll horizontally for more columns');
        }
        const columns = table.rows[0]?.cells.length || 0;
        table.dataset.adminColumns = columns > 5 ? 'wide' : columns > 3 ? 'medium' : 'compact';
    });

    const tones = {
        success: ['active', 'in stock', 'confirmed', 'approved', 'paid', 'completed', 'delivered', 'accepted', 'live', 'in'],
        attention: ['pending', 'awaiting payment', 'awaiting approval', 'pending payment', 'payment pending', 'low stock', 'low', 'quoted', 'scheduled', 'paused', 'requested', 'awaiting customer'],
        info: ['processing', 'ready for delivery', 'shipped', 'replied', 'ready', 'booked', 'submitted'],
        danger: ['cancelled', 'canceled', 'rejected', 'failed', 'out of stock', 'out', 'expired', 'unpaid'],
        neutral: ['inactive', 'disabled', 'ended', 'closed', 'draft']
    };
    document.querySelectorAll('.main .status, .main .badge, .main .state').forEach((status) => {
        const label = status.textContent.trim().toLowerCase().replace(/\s+/g, ' ');
        for (const [tone, values] of Object.entries(tones)) {
            if (values.includes(label)) {
                status.dataset.adminTone = tone;
                break;
            }
        }
    });
})();
