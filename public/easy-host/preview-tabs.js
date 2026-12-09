(() => {
    const root = document.getElementById('app');
    const [prefix, suffix] = (document.currentScript.dataset.easyhostPreviewRoute || '').split('__site__');
    if (!root || !prefix || !suffix) return;

    const selector = `a[href^="${CSS.escape(prefix)}"][href$="${CSS.escape(suffix)}"]`;
    const setPreviewTargets = () => {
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
