import {initializeGivingTrend} from './giving-trend.mjs';

async function showThankYouEmail(row, request) {
    const dialog = document.getElementById('giving-email-reader');
    if (!dialog || dialog.open) return;
    const url = new URL(dialog.dataset.emailUrl, location.href);
    url.searchParams.set('id', row.dataset.thankYouEmail);
    const subject = dialog.querySelector('h2');
    const status = dialog.querySelector('[role=status]');
    const article = dialog.querySelector('article');
    // A previous close event can arrive after the next letter has opened.
    dialog.onclose = () => {
        if (dialog.open) return;
        request.abort();
        // Escape can leave the pointer on the same row. Keep keyboard focus and
        // wait for a new hover before shading that row again.
        if (row.matches(':hover')) {
            row.classList.add('email-reader-closed');
            row.addEventListener('pointerleave', () => row.classList.remove('email-reader-closed'), {once:true});
        }
    };
    article.hidden = true;
    subject.textContent = 'Thank You Email';
    status.textContent = 'Loading email…';
    row.querySelector('[aria-haspopup=dialog]').focus({preventScroll:true});
    dialog.showModal();
    dialog.scrollTop = 0;
    try {
        const response = await fetch(url, {signal:request.signal, cache:'no-store', headers:{Accept:'application/json'}});
        if (!response.ok || response.redirected) throw new Error('Email unavailable');
        const email = await response.json();
        if (request.signal.aborted) return;
        subject.textContent = email.subject;
        const contactId = Number(email.contact_id);
        for (const field of article.querySelectorAll('[data-email-field]')) {
            const name = field.dataset.emailField;
            if (name === 'recipient' && Number.isSafeInteger(contactId) && contactId > 0) {
                const profile = document.createElement('a');
                profile.href = `audience.php?view=contact&id=${contactId}`;
                profile.target = '_blank';
                profile.rel = 'noopener';
                profile.title = 'Open Connection Profile in a new tab';
                profile.textContent = email.recipient;
                field.replaceChildren(profile);
            } else {
                field.textContent = email[name];
            }
        }
        status.textContent = '';
        article.hidden = false;
    } catch {
        if (!request.signal.aborted) status.textContent = 'Couldn’t open this email. Close this window and try again.';
    }
}

export function initializeGivingDashboard() {
    const dashboard = document.querySelector('.giving-dashboard');
    if (!dashboard) return;
    function centerNoon() {
        const noon = dashboard.querySelector('[data-giving-noon]');
        if (!noon) return;
        // Scroll just the hour list, leaving the dashboard and other cards in place.
        const hours = noon.parentElement;
        const row = noon.getBoundingClientRect();
        const viewport = hours.getBoundingClientRect();
        hours.scrollTop += row.top - viewport.top + (row.height - viewport.height) / 2;
    }
    if (document.readyState === 'complete') centerNoon();
    else window.addEventListener('pageshow', centerNoon, {once:true});

    // A fresh donor or pager link still opens its destination. Reloads and old
    // goal-save URLs should show the period controls at the top of the page.
    const reload = performance.getEntriesByType('navigation')[0]?.type === 'reload' || performance.navigation?.type === 1;
    if (reload || location.hash === '#giving-goals') {
        if (location.hash) history.replaceState(history.state, '', location.pathname + location.search);
        const restoration = history.scrollRestoration;
        history.scrollRestoration = 'manual';
        window.addEventListener('pageshow', () => {
            window.scrollTo({top:0, behavior:'instant'});
            requestAnimationFrame(() => { history.scrollRestoration = restoration; });
        }, {once:true});
    }
    // Delegate so switching the giving scope also works with the new chart.
    for (const type of ['pointerover', 'pointerout', 'focusin', 'focusout']) {
        dashboard.addEventListener(type, event => {
            const link = event.target.closest('[data-giving-method]');
            if (!link || link.contains(event.relatedTarget)) return;
            const chart = link.closest('.giving-method-chart');
            const leaving = type === 'pointerout' || type === 'focusout';
            const active = leaving ? chart.querySelector(type === 'pointerout' ? 'a:focus-visible' : 'a:hover') : link;
            for (const item of chart.querySelectorAll('[data-giving-method]')) {
                const highlighted = item.dataset.givingMethod === active?.dataset.givingMethod;
                if (highlighted && item.ownerSVGElement) {
                    // The HTML callout moves by the same chart units as the SVG slice and connector.
                    const {e, f} = item.querySelector('g').transform.baseVal.getItem(0).matrix;
                    chart.style.setProperty('--method-dx', e);
                    chart.style.setProperty('--method-dy', f);
                }
                item.classList.toggle('is-highlighted', highlighted);
            }
        });
    }
    let disposeTrend = initializeGivingTrend();
    const heading = document.querySelector('.audience-sticky-heading');
    const height = heading && getComputedStyle(heading).position === 'sticky' ? heading.offsetHeight : 0;
    dashboard.style.setProperty('--analytics-heading-height', `${height}px`);

    // Mobile table rows inside each section have their own disclosure controls.
    const sections = '.giving-disclosure > header button[aria-controls]';
    let emailRequest;
    const donors = dashboard.querySelector('#giving-donor-list');
    const disclosure = dashboard.querySelector('[aria-controls="giving-donor-list"]');
    // Explicit card and pager links open the list. Reloading a bookmarked selection starts folded.
    const linkedList = ['#giving-donors', '#giving-donor-list'].includes(location.hash);
    if (donors && !linkedList) {
        donors.hidden = true;
        disclosure.setAttribute('aria-expanded', 'false');
    }
    function revealDonors(list) {
        if (list.getBoundingClientRect().top > window.innerHeight / 2) {
            list.scrollIntoView({block:'start'});
            list.querySelector('[aria-current]')?.focus({preventScroll:true});
        }
    }
    dashboard.addEventListener('submit', event => {
        if (event.target.matches('#giving-donor-list .mm-pagination-size')) event.target.action = 'audience.php#giving-donor-list';
    });
    // Keep both what-if choices across scope changes, using the new scope's totals.
    let includeManual = true;
    let manualFrequency;
    function updateProjections() {
        const select = dashboard.querySelector('#giving-manual-frequency');
        if (!select) return;
        if (manualFrequency) select.value = manualFrequency;
        const option = select.selectedOptions[0].dataset;
        const card = select.closest('.giving-manual-recurring');
        const link = card.querySelector('.giving-segment');
        link.href = option.href;
        link.querySelector('strong').textContent = option.count;
        const info = card.querySelector('[data-giving-info]');
        info.dataset.givingInfo = option.info;
        info.dataset.dates = option.dates;
        const button = card.querySelector('.giving-projection-switch');
        button.disabled = !option.contribution;
        button.setAttribute('aria-checked', String(includeManual));
        const projections = dashboard.querySelector('#giving-projections');
        for (const amount of projections.querySelectorAll('[data-scheduled]')) {
            amount.textContent = includeManual ? option[amount.dataset.projection] : amount.dataset.scheduled;
        }
        const contribution = projections.querySelector('[data-manual-contribution]');
        contribution.textContent = option.contribution;
        contribution.hidden = !includeManual || !option.contribution;
    }
    dashboard.addEventListener('change', event => {
        if (event.target.id !== 'giving-manual-frequency') return;
        manualFrequency = event.target.value;
        updateProjections();
    });
    dashboard.addEventListener('click', event => {
        if (event.target.closest('.giving-projection-switch:enabled')) {
            includeManual = !includeManual;
            updateProjections();
            return;
        }
        const info = event.target.closest('[data-giving-info]');
        if (info) {
            const dialog = dashboard.querySelector('#giving-card-info');
            dialog.querySelector('h2').textContent = info.dataset.givingTitle;
            const description = dialog.querySelector('#giving-info-description');
            description.textContent = info.dataset.givingInfo;
            const details = info.parentElement.querySelector('template[data-giving-info-details]');
            if (details) description.append(details.content.cloneNode(true));
            dialog.querySelector('#giving-info-dates').textContent = info.dataset.dates;
            dialog.showModal();
            description.parentElement.scrollTop = 0;
            return;
        }
        const row = event.target.closest('[data-thank-you-email]');
        if (row && !event.target.closest('.mm-mobile-details-toggle')) {
            emailRequest?.abort();
            emailRequest = new AbortController();
            showThankYouEmail(row, emailRequest);
            return;
        }
        // Both the summary links and the detail filters can reopen the loaded list.
        const cohort = event.target.closest('[data-giving-cohort]');
        if (cohort && !event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey
            && cohort.dataset.givingCohort === dashboard.querySelector('.giving-list-filters [aria-current]')?.dataset.givingCohort) {
            event.preventDefault();
            const list = dashboard.querySelector('#giving-donor-list');
            if (list.hidden) dashboard.querySelector('[aria-controls="giving-donor-list"]').click();
            else revealDonors(list);
            return;
        }
        const button = event.target.closest(sections);
        const panel = button && document.getElementById(button.getAttribute('aria-controls'));
        if (!panel) return;
        panel.hidden = !panel.hidden;
        button.setAttribute('aria-expanded', String(!panel.hidden));
        if (!panel.hidden && panel.id === 'giving-donor-list') revealDonors(panel);
    });

    const toggle = dashboard.querySelector('.giving-scope');
    if (!toggle) return;
    const apply = toggle.form.querySelector('.primary');
    const results = dashboard.querySelector('.giving-results');
    const note = dashboard.querySelector('.giving-scope-note');
    const goals = dashboard.querySelector('#giving-goals');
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
    const statusParams = {hideNoEmail:'hide_no_email', hideCleaned:'hide_cleaned'};
    const statusSwitch = key => results.querySelector(`[data-follow-up-filter="${key}"]`);
    const selectScope = scope => {
        toggle.setAttribute('aria-checked', String(scope === 'audience'));
        toggle.value = scope === 'audience' ? 'subsplash' : 'audience';
        apply.value = scope;
    };

    // Leave native GET submission as the fallback without JS. Keep the live form
    // mounted so focus, pending date edits and the switch label never change.
    toggle.type = 'button';
    toggle.addEventListener('click', () => updateFilters(toggle.value));
    results.addEventListener('click', event => {
        const button = event.target.closest('[data-follow-up-filter]');
        if (button) updateFilters(apply.value, button);
    });
    async function updateFilters(scope, changed) {
        request?.abort();
        error.hidden = true;
        selectScope(scope);
        if (changed) changed.setAttribute('aria-checked', String(changed.getAttribute('aria-checked') !== 'true'));
        // Read both live choices so a second click during a request keeps the first choice.
        const filters = Object.entries(statusParams).map(([key, param]) => ({
            key, param, value:statusSwitch(key)?.getAttribute('aria-checked') === 'false' ? '0' : '1',
        }));
        if (scope === results.dataset.givingScope && filters.every(({key,value}) => results.dataset[key] === value)) return;

        const url = new URL(location.href);
        url.searchParams.set('scope', scope);
        // Keep temporary switch choices out of the address bar and full-page links.
        for (const {param} of filters) url.searchParams.delete(param);
        setBasisParams(url);
        url.hash = '';
        const requestUrl = new URL(url);
        for (const {param,value} of filters) if (value === '0') requestUrl.searchParams.set(param, value);
        request = new AbortController();
        const {signal} = request;
        const finishLoading = window.DnrPageLoading?.begin();
        results.setAttribute('aria-busy', 'true');
        try {
            const response = await fetch(requestUrl, {signal, cache:'no-store', headers:{Accept:'text/html'}});
            if (!response.ok || response.redirected) throw new Error('Giving dashboard unavailable');
            const parsed = new DOMParser().parseFromString(await response.text(), 'text/html');
            if (signal.aborted) return;
            const next = parsed.querySelector('.giving-results');
            const nextNote = parsed.querySelector('.giving-scope-note');
            const nextGoals = parsed.querySelector('#giving-goals');
            if (next?.dataset.givingScope !== scope || !nextNote || !nextGoals
                || filters.some(({key,value}) => next.dataset[key] !== value)) throw new Error('Missing giving results');
            for (const button of results.querySelectorAll(sections)) {
                const id = button.getAttribute('aria-controls');
                const expanded = button.getAttribute('aria-expanded');
                next.querySelector(`[aria-controls="${id}"]`).setAttribute('aria-expanded', expanded);
                parsed.getElementById(id).hidden = expanded !== 'true';
            }
            // The user can still change the sliders while the new scope loads.
            const basis = setBasisParams(url);
            history.replaceState(history.state, '', url);
            const compare = results.querySelector('.giving-comparison-switch')?.getAttribute('aria-checked') !== 'false';
            disposeTrend?.();
            const editor = goals.querySelector('.giving-goal-settings[open]');
            const nextEditor = nextGoals.querySelector('.giving-goal-settings');
            if (editor && nextEditor) {
                // Keep unsaved targets and the original version check when changing the giving scope.
                // The hidden input named "action" shadows the form's action property.
                editor.querySelector('form').setAttribute('action', nextEditor.querySelector('form').getAttribute('action'));
                nextEditor.replaceWith(editor);
            }
            goals.replaceChildren(...nextGoals.childNodes);
            const refocus = document.activeElement?.dataset.followUpFilter;
            results.replaceChildren(...next.childNodes);
            if (refocus) statusSwitch(refocus)?.focus({preventScroll:true});
            centerNoon();
            syncBasis(basis);
            updateProjections();
            results.dataset.givingScope = scope;
            for (const {key,value} of filters) results.dataset[key] = value;
            note.replaceChildren(...nextNote.childNodes);
            // Use the applied dates and scope, even while the filter form has pending edits.
            const tools = dashboard.closest('.analytics-report-layout')?.querySelector('.analytics-ai-tools');
            const nextTools = parsed.querySelector('.analytics-ai-tools');
            if (tools && nextTools) tools.replaceChildren(...nextTools.childNodes);
            disposeTrend = initializeGivingTrend(compare);
        } catch {
            if (!signal.aborted) {
                selectScope(results.dataset.givingScope);
                for (const {key} of filters) statusSwitch(key)?.setAttribute('aria-checked', String(results.dataset[key] === '1'));
                error.hidden = false;
            }
        } finally {
            finishLoading?.();
            if (request.signal === signal) results.removeAttribute('aria-busy');
        }
    }
}
