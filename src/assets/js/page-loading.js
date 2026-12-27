(() => {
    'use strict';
    const delay = 500;
    const jobs = new Map();
    let indicator;
    let finishNavigation;
    let mousePosition;

    const rememberPointer = event => {
        mousePosition = event.pointerType === 'mouse' ? {x: event.clientX, y: event.clientY} : null;
    };
    const forgetPointer = () => { mousePosition = null; };
    window.addEventListener('pointermove', rememberPointer, {capture: true, passive: true});
    window.addEventListener('pointerdown', rememberPointer, {capture: true, passive: true});
    window.addEventListener('keydown', forgetPointer, {capture: true});
    document.documentElement.addEventListener('pointerleave', forgetPointer);
    window.addEventListener('blur', forgetPointer);

    function loadingPill(doc) {
        const pill = doc.createElement('div');
        pill.className = 'page-loading-indicator';
        pill.setAttribute('role', 'status');
        pill.textContent = 'Loading';
        return pill;
    }

    function show() {
        if (indicator) return;
        indicator = loadingPill(document);
        if (indicator.showPopover) indicator.setAttribute('popover', 'manual');
        (document.body || document.documentElement).append(indicator);
        indicator.showPopover?.();
        if (mousePosition) {
            const gap = 16;
            const margin = 12;
            const {width, height} = indicator.getBoundingClientRect();
            const left = mousePosition.x + gap + width <= innerWidth - margin
                ? mousePosition.x + gap : mousePosition.x - gap - width;
            const top = mousePosition.y + gap + height <= innerHeight - margin
                ? mousePosition.y + gap : mousePosition.y - gap - height;
            indicator.style.left = `${Math.max(margin, Math.min(left, innerWidth - width - margin))}px`;
            indicator.style.top = `${Math.max(margin, Math.min(top, innerHeight - height - margin))}px`;
            indicator.style.transform = 'none';
        }
    }

    function begin(wait = delay) {
        const job = {visible: false};
        const finish = () => {
            clearTimeout(job.timer);
            jobs.delete(finish);
            if (indicator && !Array.from(jobs.values()).some(other => other.visible)) {
                indicator.remove();
                indicator = null;
            }
        };
        job.timer = setTimeout(() => {
            job.visible = true;
            show();
        }, wait);
        jobs.set(finish, job);
        return finish;
    }

    // Page fragments share the indicator, even when a newer request cancels an older one.
    window.DnrPageLoading = Object.freeze({begin: () => begin()});
    if (document.readyState !== 'complete' && performance.getEntriesByType('paint').length === 0) {
        const painted = begin(Math.max(0, delay - performance.now()));
        if (window.PerformanceObserver?.supportedEntryTypes?.includes('paint')) {
            const observer = new PerformanceObserver(() => {
                painted();
                observer.disconnect();
            });
            observer.observe({type: 'paint', buffered: true});
            window.addEventListener('pagehide', () => observer.disconnect(), {once: true});
        } else {
            // Older browsers can clear the indicator once the parsed page has had a rendering frame.
            const afterPaint = () => requestAnimationFrame(() => requestAnimationFrame(painted));
            if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', afterPaint, {once: true});
            else afterPaint();
        }
    }
    const reset = () => {
        for (const finish of jobs.keys()) finish();
        finishNavigation = null;
        forgetPointer();
    };
    window.addEventListener('pagehide', reset);
    window.addEventListener('pageshow', event => { if (event.persisted) reset(); });

    function pageDestination(url) {
        return url.origin === location.origin && /^https?:$/.test(url.protocol)
            && !url.searchParams.has('download') && !url.searchParams.has('export')
            && !url.searchParams.has('_download_feedback') && !window.DnrButtonFeedback?.isDownload?.(url.href);
    }
    function startNavigation() {
        finishNavigation?.();
        finishNavigation = begin(0);
        return finishNavigation;
    }

    // The initial document of a new tab is normally white until the server
    // responds. Paint it synchronously, before requesting the real page once.
    function openPageTab(event, url) {
        const tab = window.open('', '_blank');
        if (!tab) return; // Leave the original link alone if the browser declined the popup.
        tab.opener = null;
        event.preventDefault();
        const finish = begin(0);
        tab.addEventListener('pagehide', finish, {once: true});
        try {
            const doc = tab.document;
            const root = doc.documentElement;
            const theme = getComputedStyle(document.body);
            doc.title = 'Loading…';
            root.style.colorScheme = document.documentElement.classList.contains('dark-mode') ? 'dark' : 'light';
            root.style.backgroundColor = theme.getPropertyValue('--audience-canvas') || theme.getPropertyValue('--app-bg') || 'Canvas';
            for (const name of ['surface', 'text', 'border', 'primary']) {
                root.style.setProperty('--' + name, theme.getPropertyValue('--audience-' + name) || theme.getPropertyValue('--' + name));
            }
            const css = document.querySelector('link[rel="stylesheet"][href*="/page-loading."]');
            // Starting a navigation can cancel requests made by the initial
            // document. Reuse the already-loaded pill styles without a fetch.
            if (css?.sheet && tab.CSSStyleSheet?.prototype.replaceSync) {
                const sheet = new tab.CSSStyleSheet();
                sheet.replaceSync(Array.from(css.sheet.cssRules, rule => rule.cssText).join('\n'));
                doc.adoptedStyleSheets = [sheet];
            } else if (css) {
                const copy = css.cloneNode();
                copy.href = css.href;
                doc.head.append(copy);
            }
            doc.body.append(loadingPill(doc));
        } finally {
            // Give the new document a paint before navigation. A background
            // tab may not receive animation frames, so bound the wait.
            const navigate = () => {
                if (!timer || tab.closed) return;
                tab.clearTimeout(timer);
                timer = null;
                tab.location.replace(url.href);
            };
            let timer = tab.setTimeout(navigate, 100);
            tab.requestAnimationFrame(() => tab.requestAnimationFrame(navigate));
        }
    }

    const sameTab = target => !target || target === '_self' || (window === window.top && (target === '_parent' || target === '_top'));
    window.addEventListener('click', event => {
        if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        const link = event.target.closest?.('a[href]');
        if (!link || link.hasAttribute('download')) return;
        const target = link.getAttribute('target') || document.querySelector('base[target]')?.target;
        if (target === '_blank') {
            // Only handle ordinary application pages in this account. Keep native
            // behavior for files, external sites and links with referrer rules.
            if (link.relList.contains('noreferrer') || link.hasAttribute('referrerpolicy')) return;
            const url = new URL(link.getAttribute('href'), document.baseURI);
            if (pageDestination(url) && new URL('.', url).href === new URL('.', location.href).href
                && url.pathname.endsWith('.php') && !url.searchParams.has('api')) openPageTab(event, url);
        } else if (!window.navigation && sameTab(target)) {
            const url = new URL(link.getAttribute('href'), document.baseURI);
            if (url.hash && url.pathname === location.pathname && url.search === location.search) return;
            follow(event, url);
        }
    });
    function follow(event, url) {
        if (pageDestination(url)) setTimeout(() => { if (!event.defaultPrevented) startNavigation(); }, 0);
    }
    if (window.navigation) {
        window.navigation.addEventListener('navigate', event => {
            if (event.defaultPrevented || event.destination.sameDocument || event.downloadRequest != null
                || !pageDestination(new URL(event.destination.url))) {
                finishNavigation?.();
                return;
            }
            const finish = startNavigation();
            event.signal.addEventListener('abort', finish, {once: true});
            // Another listener can cancel this navigation after ours has run.
            setTimeout(() => { if (event.defaultPrevented || event.signal.aborted) finish(); }, 0);
        });
    } else {
        // Older browsers expose ordinary same-tab links and form submissions.
        window.addEventListener('submit', event => {
            const form = event.target;
            const target = event.submitter?.getAttribute('formtarget') ?? form.getAttribute('target') ?? document.querySelector('base[target]')?.target;
            const method = event.submitter?.getAttribute('formmethod') ?? form.getAttribute('method');
            if (event.defaultPrevented || !sameTab(target) || method?.toLowerCase() === 'dialog') return;
            const action = event.submitter?.getAttribute('formaction') ?? form.getAttribute('action');
            follow(event, new URL(action || location.href, document.baseURI));
        });
        window.addEventListener('keydown', event => { if (event.key === 'Escape') finishNavigation?.(); });
    }
})();
