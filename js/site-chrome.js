/* Progressive enhancement: native details menus also work without this script. */
(() => {
    const menus = [...document.querySelectorAll('[data-bbl-menu]')];
    menus.forEach((menu) => {
        menu.addEventListener('toggle', () => {
            if (menu.open) menus.forEach((other) => { if (other !== menu) other.open = false; });
        });
    });
    document.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape') return;
        menus.forEach((menu) => {
            if (!menu.open) return;
            menu.open = false;
            menu.querySelector('summary').focus();
        });
    });
    document.addEventListener('click', (event) => {
        menus.forEach((menu) => { if (!menu.contains(event.target)) menu.open = false; });
    });
    window.matchMedia('(min-width: 901px)').addEventListener('change', () => {
        menus.forEach((menu) => { menu.open = false; });
    });

    const header = document.querySelector('.bbl-header');
    const main = header?.querySelector('.bbl-header-main');
    if (!header || !main) return;

    const desktop = window.matchMedia('(min-width: 901px)');
    let previousY = window.scrollY;
    let travel = 0;
    let pointerNearTop = false;
    const reveal = () => header.classList.remove('bbl-header-collapsed');
    const protectedInteraction = () => pointerNearTop
        || header.contains(document.activeElement)
        || menus.some(menu => menu.open);

    // A negative sticky offset releases space without changing document height.
    const measure = () => {
        const offset = desktop.matches ? main.offsetHeight : header.offsetHeight;
        header.style.setProperty('--bbl-header-hide-offset', `${offset}px`);
        reveal();
    };
    new ResizeObserver(measure).observe(main);
    desktop.addEventListener('change', measure);
    measure();

    window.addEventListener('scroll', () => {
        const y = Math.max(0, window.scrollY);
        const delta = y - previousY;
        previousY = y;
        if (y < header.offsetHeight || protectedInteraction()) {
            travel = 0;
            reveal();
            return;
        }
        // Ignore small changes in direction to avoid a flickering header.
        if (Math.sign(delta) !== Math.sign(travel)) travel = 0;
        travel += delta;
        if (travel > 24) header.classList.add('bbl-header-collapsed');
        if (travel < -12) reveal();
    }, { passive: true });

    document.addEventListener('pointermove', event => {
        if (event.pointerType !== 'mouse') return;
        if (event.clientY <= 32) {
            pointerNearTop = true;
            reveal();
        } else if (event.clientY > header.getBoundingClientRect().bottom) {
            pointerNearTop = false;
        }
    }, { passive: true });
    document.addEventListener('pointerleave', () => { pointerNearTop = false; });
    header.addEventListener('focusin', reveal);
    menus.forEach(menu => menu.addEventListener('toggle', () => { if (menu.open) reveal(); }));
})();
