// Runs at the start of the workspace body, before navigation and table cells are parsed.
import {audienceMobileQuery} from './audience-mobile.mjs';

const body = document.body;
const inbox = body.dataset.mmWorkspace === 'inbox';
const desktop = !matchMedia(audienceMobileQuery).matches;
try {
    if (inbox) {
        const width = Number(localStorage.getItem('moed:inbox:list-width:' + body.dataset.audienceKey));
        if (width >= 280 && width <= 840) body.style.setProperty('--inbox-list-width', width + 'px');
    } else if (desktop && localStorage.getItem('moed:audience:sidebar-collapsed') === '1') {
        body.classList.add('audience-sidebar-collapsed');
    }
    const historyKey = body.dataset.mmHistoryKey;
    if (historyKey && (localStorage.getItem(historyKey) || JSON.parse(localStorage.getItem(historyKey+'-hidden'))?.length)) {
        body.setAttribute('data-mm-pending-history','');
    }
    if (body.hasAttribute('data-mm-campaign-list')) {
        const columns = JSON.parse(localStorage.getItem('campaign-columns:' + body.dataset.audienceKey));
        if (Array.isArray(columns)) body.dataset.mmHiddenColumns = columns.filter(key => typeof key === 'string').join(' ');
    }
} catch { /* Use the default layout when browser storage is unavailable. */ }

// Keep the region in layout while deferred scripts apply saved columns and fit
// the rows. A slow or unavailable font must never prevent access to the list.
if (desktop && (inbox || body.classList.contains('audience-connections-mode'))) {
    body.setAttribute('data-mm-list-pending', '');
    const parsed = new Promise(resolve => document.addEventListener('DOMContentLoaded', resolve, {once: true}));
    const font = document.fonts?.load('16px Inter').catch(() => {});
    const reveal = () => body.removeAttribute('data-mm-list-pending');
    const fallback = setTimeout(reveal, 1500);
    Promise.all([parsed, font]).then(() => {
        clearTimeout(fallback);
        reveal();
    });
}

// Native scroll restoration can move several times while the HTML is arriving.
// Reveal a reloaded Brand Kit only after the full layout and scroll position settle.
if (document.body.hasAttribute('data-mm-brand-kit')) {
    const reloading = performance.navigation?.type === 1 || performance.getEntriesByType('navigation')[0]?.type === 'reload';
    if (reloading) {
        body.setAttribute('data-mm-brand-scroll-restoring', '');
        const reveal = () => requestAnimationFrame(() => requestAnimationFrame(() => body.removeAttribute('data-mm-brand-scroll-restoring')));
        if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', reveal, {once: true});
        else reveal();
    }
}
