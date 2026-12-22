(() => {
    const root = document.getElementById('app');
    const [prefix, suffix] = (document.currentScript.dataset.easyhostPreviewRoute || '').split('__site__');
    if (!root || !prefix || !suffix) return;

    const selector = `a[href^="${CSS.escape(prefix)}"][href$="${CSS.escape(suffix)}"]`;
    const { domainTemplate } = document.currentScript.dataset;
    const sitesPath = prefix.replace(/\/$/, '');
    // Keep the actions available even if the user hides the Status column.
    const openUrls = page => new Set((page?.props?.rows?.data ?? []).map(row => row.urls?.open).filter(Boolean));
    const initial = document.querySelector('script[data-page="app"]')?.textContent || root.dataset.page;
    let available = openUrls(initial ? JSON.parse(initial) : null);
    let active, panel, opening, closing;
    const closePeek = () => {
        clearTimeout(opening);
        clearTimeout(closing);
        active?.setAttribute('aria-expanded', 'false');
        active?.removeAttribute('aria-describedby');
        panel?.remove();
        active = panel = null;
    };
    const leave = () => {
        clearTimeout(opening);
        closing = setTimeout(closePeek, 180);
    };
    const showPeek = (button, url) => {
        closePeek();
        if (!button.isConnected || url.origin === location.origin) return;
        active = button;
        button.setAttribute('aria-expanded', 'true');
        button.setAttribute('aria-describedby', 'easyhost-peek');
        const bounds = button.getBoundingClientRect();
        const space = Math.max(bounds.top, window.innerHeight - bounds.bottom);
        const width = Math.min(510, window.innerWidth - 24, Math.max(120, (space - 62) * 1.6));
        const height = width / 1.6;
        const left = Math.max(12, Math.min(bounds.left - width / 2, window.innerWidth - width - 12));
        const top = bounds.bottom + height + 62 <= window.innerHeight
            ? bounds.bottom + 8 : Math.max(12, bounds.top - height - 54);
        panel = document.createElement('div');
        panel.dataset.ehPeek = '';
        panel.id = 'easyhost-peek';
        panel.setAttribute('role', 'tooltip');
        panel.className = 'bg-card text-card-foreground rounded-xl border shadow-lg';
        Object.assign(panel.style, {
            position: 'fixed', zIndex: '1000', overflow: 'hidden', width: `${width}px`,
            left: `${left}px`, top: `${top}px`, boxShadow: '0 14px 46px #0003',
        });
        const caption = document.createElement('div');
        caption.className = 'truncate text-xs font-medium';
        caption.style.padding = '12px 16px';
        caption.textContent = url.hostname;
        const viewport = document.createElement('div');
        Object.assign(viewport.style, { height: `${height}px`, overflow: 'hidden', background: 'white', position: 'relative' });
        const frame = document.createElement('iframe');
        frame.title = `Peek: ${url.hostname}`;
        frame.tabIndex = -1;
        frame.referrerPolicy = 'no-referrer';
        frame.setAttribute('sandbox', 'allow-scripts');
        frame.setAttribute('allow', "autoplay 'none'; camera 'none'; microphone 'none'; geolocation 'none'");
        Object.assign(frame.style, {
            pointerEvents: 'none', width: '1360px', height: '850px', maxWidth: 'none', border: '0',
            transformOrigin: 'top left', transform: `scale(${(width - 2) / 1360})`,
        });
        frame.onload = () => { frame.dataset.ready = 'yes'; };
        frame.src = url.href;
        viewport.append(frame);
        panel.append(caption, viewport);
        panel.onpointerenter = () => clearTimeout(closing);
        panel.onpointerleave = leave;
        document.body.append(panel);
    };
    document.addEventListener('keydown', event => { if (event.key === 'Escape') closePeek(); });
    document.addEventListener('pointerdown', event => {
        if (!active?.contains(event.target) && !panel?.contains(event.target)) closePeek();
    }, true);
    window.addEventListener('scroll', closePeek, true);
    window.addEventListener('resize', closePeek);
    document.addEventListener('inertia:start', closePeek);
    document.addEventListener('inertia:navigate', event => {
        available = openUrls(event.detail.page);
        requestAnimationFrame(linkDomains);
    });

    const actions = (url) => {
        const group = document.createElement('div');
        group.dataset.ehActions = '';
        group.className = 'flex items-center gap-2 text-xs font-medium';
        group.style.marginTop = '6px';
        const preview = document.createElement('a');
        preview.href = url.href;
        preview.target = '_blank';
        preview.rel = 'noopener noreferrer';
        preview.setAttribute('aria-label', 'Preview');
        preview.className = 'rounded-md hover:underline';
        Object.assign(preview.style, { backgroundColor: '#2563eb', color: '#fff', padding: '5px 10px' });
        preview.textContent = 'Preview ↗';
        const button = document.createElement('button');
        button.type = 'button';
        button.textContent = 'Peek';
        button.className = 'rounded-md border hover:bg-accent';
        button.style.padding = '4px 10px';
        button.setAttribute('aria-expanded', 'false');
        button.onpointerenter = event => {
            if (event.pointerType !== 'mouse') return;
            clearTimeout(closing);
            clearTimeout(opening);
            if (active !== button) opening = setTimeout(() => showPeek(button, url), 240);
        };
        button.onpointerleave = event => { if (event.pointerType === 'mouse') leave(); };
        button.onclick = () => active === button ? closePeek() : showPeek(button, url);
        button.setAttribute('aria-controls', 'easyhost-peek');
        button.onblur = () => { if (active === button) closePeek(); };
        group.append(preview, button);
        return group;
    };

    const linkDomains = () => {
        if (active && !active.isConnected) closePeek();
        if (location.pathname.replace(/\/$/, '') !== sitesPath || !domainTemplate) return;
        const base = new URL(domainTemplate);
        const ending = base.hostname.slice('preview'.length);
        for (const header of root.querySelectorAll('table thead th')) {
            if (header.textContent.trim() !== 'Domain' || !header.querySelector('button')) continue;
            const table = header.closest('table');
            const status = [...header.parentElement.cells].find(th => th.textContent.trim() === 'Status');
            for (const row of table.querySelectorAll('tbody tr')) {
                const cell = row.cells[header.cellIndex]?.firstElementChild;
                if (!cell || row.hasAttribute('aria-hidden')) continue;
                let link = cell.querySelector('a[data-eh-domain]');
                const host = (link || cell).textContent.trim();
                if (!host.endsWith(ending) || !/^[a-z0-9][a-z0-9-]{0,62}$/.test(host.slice(0, -ending.length))) continue;
                const preview = new URL(base);
                preview.hostname = host;
                if (!link && !cell.childElementCount) {
                    link = document.createElement('a');
                    link.dataset.ehDomain = '';
                    link.target = '_blank';
                    link.rel = 'noopener noreferrer';
                    link.className = 'text-primary underline underline-offset-4';
                    cell.style.whiteSpace = 'normal';
                    cell.style.overflowWrap = 'anywhere';
                    link.append(cell.firstChild);
                    cell.append(link);
                }
                if (!link) continue;
                if (link.href !== preview.href) link.href = preview.href;
                const group = cell.querySelector('[data-eh-actions]');
                const live = status ? row.cells[status.cellIndex]?.textContent.trim() === 'Live'
                    : available.has(preview.origin) || available.has(preview.href);
                if (group && (!live || group.firstChild.href !== preview.href)) group.remove();
                if (live && !group?.isConnected) cell.append(actions(preview));
            }
        }
    };
    const setPreviewTargets = () => {
        linkDomains();
        for (const link of root.querySelectorAll(selector)) {
            const site = link.getAttribute('href').slice(prefix.length, -suffix.length);
            if (!/^\d+$/.test(site)) continue;
            link.target = '_blank';
            link.relList.add('noopener', 'noreferrer');
        }
    };

    // Sunrice's card links do not expose a target. Setting it on the real anchor
    // lets Inertia defer to the browser on both mouse and keyboard activation.
    new MutationObserver(setPreviewTargets).observe(root, {
        childList: true,
        subtree: true,
        attributes: true,
        attributeFilter: ['href'],
    });
    setPreviewTargets();
})();