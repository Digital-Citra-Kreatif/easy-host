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

    // Use the shell nonce so the mobile layout works under the existing panel CSP.
    const styles = document.createElement('style');
    styles.nonce = document.currentScript.nonce;
    styles.textContent = `
        [data-eh-actions] {display:flex;align-items:center;gap:6px;margin-top:4px;width:max-content;white-space:nowrap;overflow-wrap:normal}
        [data-eh-actions] > * {display:inline-flex;align-items:center;justify-content:center;flex:none;white-space:nowrap;min-height:30px;border-radius:7px;cursor:pointer}
        [data-eh-actions] a {color:#1d4ed8;font-weight:600;padding:0 5px}
        .dark [data-eh-actions] a {color:#93c5fd}
        [data-eh-actions] button {width:32px;color:var(--muted-foreground)}
        [data-eh-actions] > :is(:hover,:focus-visible,[aria-expanded=true]) {background:var(--accent);color:var(--foreground)}
        @media(max-width: 1023px) {
            table[data-eh-sites], table[data-eh-sites] :is(thead,tbody) {display:block;width:100%;min-width:0}
            [data-eh-sites] thead tr {display:flex;align-items:center;gap:8px;padding:4px 14px;flex-wrap:wrap}
            [data-eh-sites] th {display:none;height:auto;padding:0;width:auto;font-size:12px}
            [data-eh-sites] th:is([data-eh-col=select],[data-eh-col=name],[data-eh-col=domain],[data-eh-col=updated]) {display:flex;align-items:center}
            [data-eh-sites] th button:not([role=checkbox]) {padding:0 3px;margin:0;gap:3px;min-height:36px}
            [data-eh-sites] tbody tr {display:grid;grid-template-columns:auto minmax(0,1fr) auto;align-items:center;gap:6px 10px;padding:12px 14px 14px}
            [data-eh-sites] tbody td {display:block;grid-column:1/-1;width:auto;min-width:0;padding:0;white-space:normal;text-align:left}
            [data-eh-sites] td>div {max-width:none;white-space:normal;overflow-wrap:anywhere}
            [data-eh-sites] td[data-eh-col=select] {grid-column:1;grid-row:1;display:flex}
            [data-eh-sites] td[data-eh-col=name] {grid-column:1/3;grid-row:1;font-size:16px;line-height:1.3}
            [data-eh-sites] td[data-eh-col=select] ~ td[data-eh-col=name] {grid-column:2}
            [data-eh-sites] td[data-eh-col=name] a {font-weight:600}
            [data-eh-sites] td[data-eh-col=actions] {grid-column:3;grid-row:1;text-align:right}
            [data-eh-sites] td[data-eh-col=domain] {grid-row:2;font-size:13px}
            [data-eh-sites] [data-eh-domain] {color:var(--muted-foreground);text-decoration:none;overflow-wrap:anywhere}
            [data-eh-sites] td:is([data-eh-col=author],[data-eh-col=workspace],[data-eh-col=updated]) {display:flex;align-items:baseline;justify-content:space-between;gap:10px;font-size:13px;text-align:right}
            [data-eh-sites] td:is([data-eh-col=author],[data-eh-col=workspace],[data-eh-col=updated])::before {content:attr(data-eh-label);color:var(--muted-foreground);flex-shrink:0}
            [data-eh-sites] td[data-eh-col=status] {justify-self:end;align-self:center;pointer-events:none}
            [data-eh-sites] tr:has([data-eh-actions]) td[data-eh-col=status] {grid-row:2;align-self:end;margin-bottom:11px}
            [data-eh-sites] [data-eh-actions] {margin:8px 0 0 -6px;gap:3px;font-size:14px}
            [data-eh-actions] > * {min-height:44px}
            [data-eh-actions] button {width:44px}
            [data-eh-actions] a {padding:0 6px}
        }
    `;
    document.head.append(styles);

    const actions = (url) => {
        const group = document.createElement('div');
        group.dataset.ehActions = '';
        group.className = 'flex items-center gap-2 text-xs font-medium';
        const preview = document.createElement('a');
        preview.href = url.href;
        preview.target = '_blank';
        preview.rel = 'noopener noreferrer';
        preview.setAttribute('aria-label', 'Preview');
        preview.textContent = 'Preview ↗';
        const button = document.createElement('button');
        button.type = 'button';
        button.setAttribute('aria-label', 'Peek');
        const eye = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
        for (const [key, value] of Object.entries({width:18,height:18,viewBox:'0 0 24 24',fill:'none',stroke:'currentColor','stroke-width':1.8,'aria-hidden':true})) eye.setAttribute(key, value);
        const path = document.createElementNS(eye.namespaceURI, 'path');
        path.setAttribute('d', 'M2 12Q5.5 5 12 5T22 12Q18.5 19 12 19T2 12ZM15 12a3 3 0 1 1-6 0 3 3 0 1 1 6 0');
        eye.append(path);
        button.append(eye);
        button.setAttribute('aria-expanded', 'false');
        button.onpointerenter = event => {
            if (event.pointerType !== 'mouse') return;
            clearTimeout(closing);
            clearTimeout(opening);
            if (active !== button) opening = setTimeout(() => showPeek(button, url), 240);
        };
        button.onpointerleave = event => { if (event.pointerType === 'mouse') leave(); };
        button.onclick = () => active === button ? closePeek() : showPeek(button, url);

        button.onblur = () => { if (active === button) closePeek(); };
        group.append(preview, button);
        return group;
    };

    const linkDomains = () => {
        if (active && !active.isConnected) closePeek();
        if (location.pathname.replace(/\/$/, '') !== sitesPath || !domainTemplate) return;
        const base = new URL(domainTemplate);
        const ending = base.hostname.slice('preview'.length);
        for (const table of root.querySelectorAll('table[data-slot="table"]')) {
            const heads = [...(table.tHead?.rows[0]?.cells ?? [])];
            const header = heads.find(th => th.textContent.trim() === 'Domain' && th.querySelector('button'));
            const status = heads.find(th => th.textContent.trim() === 'Status');
            if (!heads.length || heads.some(th => th.textContent.trim() === 'Deleted')) {
                delete table.dataset.ehSites;
                continue;
            }
            table.dataset.ehSites = '';
            for (const th of heads) {
                const column = th.querySelector('[role=checkbox]') ? 'select' : th.textContent.trim().toLowerCase();
                th.dataset.ehCol = column;
            }
            for (const row of table.querySelectorAll('tbody tr')) {
                if (row.hasAttribute('aria-hidden') || row.cells.length !== heads.length) continue;
                for (const td of row.cells) {
                    const th = heads[td.cellIndex];
                    if (!th) continue;
                    td.dataset.ehCol = th.dataset.ehCol;
                    td.dataset.ehLabel = th.textContent.trim();
                }
                const cell = header && row.cells[header.cellIndex]?.firstElementChild;
                if (!cell) continue;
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