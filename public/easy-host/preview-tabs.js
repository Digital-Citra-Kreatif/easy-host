(() => {
    const root = document.getElementById('app');
    const [prefix, suffix] = (document.currentScript.dataset.easyhostPreviewRoute || '').split('__site__');
    if (!root || !prefix || !suffix) return;

    const selector = `a[href^="${CSS.escape(prefix)}"][href$="${CSS.escape(suffix)}"]`;
    const { domainTemplate } = document.currentScript.dataset;
    const sitesPath = prefix.replace(/\/$/, '');
    const linkDomains = () => {
        if (location.pathname.replace(/\/$/, '') !== sitesPath || !domainTemplate) return;
        const preview = new URL(domainTemplate);
        const ending = preview.hostname.slice('preview'.length);
        for (const header of root.querySelectorAll('table thead th')) {
            if (header.textContent.trim() !== 'Domain' || !header.querySelector('button')) continue;
            for (const row of header.closest('table').querySelectorAll('tbody tr')) {
                const cell = row.cells[header.cellIndex]?.firstElementChild;
                if (!cell || cell.childElementCount) continue;
                const host = cell.textContent.trim();
                if (!host.endsWith(ending) || !/^[a-z0-9][a-z0-9-]{0,62}$/.test(host.slice(0, -ending.length))) continue;
                const link = document.createElement('a');
                preview.hostname = host;
                link.href = preview.href;
                link.target = '_blank';
                link.rel = 'noopener noreferrer';
                link.className = 'text-primary underline underline-offset-4';
                cell.style.whiteSpace = 'normal';
                cell.style.overflowWrap = 'anywhere';
                link.append(cell.firstChild);
                cell.append(link);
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
