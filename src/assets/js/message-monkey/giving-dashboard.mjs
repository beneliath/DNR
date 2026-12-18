import {initializeGivingTrend} from './giving-trend.mjs';

export function initializeGivingDashboard() {
    const dashboard = document.querySelector('.giving-dashboard');
    if (!dashboard) return;
    let disposeTrend = initializeGivingTrend();
    const heading = document.querySelector('.audience-sticky-heading');
    const height = heading && getComputedStyle(heading).position === 'sticky' ? heading.offsetHeight : 0;
    dashboard.style.setProperty('--analytics-heading-height', `${height}px`);

    // Mobile table rows inside each section have their own disclosure controls.
    const sections = '.giving-disclosure > header button[aria-controls]';
    dashboard.addEventListener('click', event => {
        const button = event.target.closest(sections);
        const panel = button && document.getElementById(button.getAttribute('aria-controls'));
        if (!panel) return;
        panel.hidden = !panel.hidden;
        button.setAttribute('aria-expanded', String(!panel.hidden));
    });

    const toggle = dashboard.querySelector('.giving-scope');
    if (!toggle) return;
    const apply = toggle.form.querySelector('.primary');
    const results = dashboard.querySelector('.giving-results');
    const note = dashboard.querySelector('.giving-scope-note');
    const error = dashboard.querySelector('[data-giving-error]');
    // Each card keeps its own keyboard-accessible radio group. Both show the same amounts.
    const basisFields = ['trend_basis', 'payment_basis'];
    const syncBasis = value => {
        for (const field of basisFields) toggle.form.elements.namedItem(field).value = value;
    };
    results.addEventListener('change', event => {
        if (event.target.matches('.giving-basis-toggle input')) syncBasis(event.target.value);
    });
    const setBasisParams = url => {
        const basis = toggle.form.elements.trend_basis.value;
        for (const field of basisFields) {
            if (basis === 'gross') url.searchParams.set(field, basis);
            else url.searchParams.delete(field);
        }
        return basis;
    };
    let request;
    const selectScope = scope => {
        toggle.setAttribute('aria-checked', String(scope === 'audience'));
        toggle.value = scope === 'audience' ? 'subsplash' : 'audience';
        apply.value = scope;
    };

    // Leave native GET submission as the fallback without JS. Keep the live form
    // mounted so focus, pending date edits and the switch label never change.
    toggle.type = 'button';
    toggle.addEventListener('click', async () => {
        request?.abort();
        error.hidden = true;
        const scope = toggle.value;
        selectScope(scope);
        if (scope === results.dataset.givingScope) return;

        const url = new URL(location.href);
        url.searchParams.set('scope', scope);
        setBasisParams(url);
        url.hash = '';
        request = new AbortController();
        const {signal} = request;
        const finishLoading = window.DnrPageLoading?.begin();
        results.setAttribute('aria-busy', 'true');
        try {
            const response = await fetch(url, {signal, cache:'no-store', headers:{Accept:'text/html'}});
            if (!response.ok || response.redirected) throw new Error('Giving dashboard unavailable');
            const parsed = new DOMParser().parseFromString(await response.text(), 'text/html');
            if (signal.aborted) return;
            const next = parsed.querySelector('.giving-results');
            const nextNote = parsed.querySelector('.giving-scope-note');
            if (next?.dataset.givingScope !== scope || !nextNote) throw new Error('Missing giving results');
            for (const button of results.querySelectorAll(sections)) {
                const id = button.getAttribute('aria-controls');
                const expanded = button.getAttribute('aria-expanded');
                next.querySelector(`[aria-controls="${id}"]`).setAttribute('aria-expanded', expanded);
                parsed.getElementById(id).hidden = expanded !== 'true';
            }
            // The user can still change the sliders while the new scope loads.
            const basis = setBasisParams(url);
            history.replaceState(history.state, '', url);
            disposeTrend?.();
            results.replaceChildren(...next.childNodes);
            syncBasis(basis);
            results.dataset.givingScope = scope;
            note.replaceChildren(...nextNote.childNodes);
            // Use the applied dates and scope, even while the filter form has pending edits.
            const tools = dashboard.closest('.analytics-report-layout')?.querySelector('.analytics-ai-tools');
            const nextTools = parsed.querySelector('.analytics-ai-tools');
            if (tools && nextTools) tools.replaceChildren(...nextTools.childNodes);
            disposeTrend = initializeGivingTrend();
        } catch {
            if (!signal.aborted) {
                selectScope(results.dataset.givingScope);
                error.hidden = false;
            }
        } finally {
            finishLoading?.();
            if (request.signal === signal) results.removeAttribute('aria-busy');
        }
    });
}
