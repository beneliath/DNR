'use strict';

import {wireAudiencePagination} from './audience-pagination.mjs';
import {wireAudienceMobile} from './audience-mobile.mjs';
import {wireMessageMonkeyUiStandards} from './audience-ui-standards.mjs';
import {initializeWorkspaceControls} from './message-monkey/workspace.mjs';
import {createFormConfirmations} from './message-monkey/dialogs.mjs';
import {initializeConnectionsWorkspace} from './message-monkey/connections.mjs';
import {initializeRecentCampaigns, initializeCampaignWorkspace} from './message-monkey/campaigns.mjs';
import {initializeContentWorkspace} from './message-monkey/content.mjs';
import {initializeAudienceDefaults} from './message-monkey/settings.mjs';
import {initializeGivingTrend} from './message-monkey/giving-trend.mjs';

wireMessageMonkeyUiStandards();
wireAudiencePagination();
initializeGivingTrend();

const givingSummary = document.getElementById('giving-summary');
if (givingSummary) {
    const heading = document.querySelector('.audience-sticky-heading');
    const height = heading && getComputedStyle(heading).position === 'sticky' ? heading.offsetHeight : 0;
    givingSummary.style.setProperty('--analytics-heading-height', `${height}px`);
}

for (const givingFilters of document.querySelectorAll('[data-giving-filters]')) {
    const apply = givingFilters.querySelector('button[type="submit"]');
    const fields = Array.from(givingFilters.querySelectorAll('select, input[type="date"]'));
    const applied = fields.map(field => field.tagName === 'SELECT'
        ? Array.from(field.options).find(option => option.defaultSelected)?.value ?? field.options[0]?.value
        : field.defaultValue);
    const period = givingFilters.elements.namedItem('range');
    let selectedPeriod = period?.value;
    const updateReminder = event => {
        if (event?.target === period) selectedPeriod = period.value;
        if (period && event?.target?.type === 'date') {
            // Preset ranges ignore dates. Restore the chosen preset if both edits are undone.
            period.value = fields.some(field => field.type === 'date' && field.value !== field.defaultValue)
                ? 'custom' : selectedPeriod;
        }
        const pending = fields.some((field, index) => field.value !== applied[index]);
        apply.classList.toggle('content-filter-apply-reminder', pending);
        if (pending) apply.setAttribute('aria-description', 'Changed filters are ready to apply.');
        else apply.removeAttribute('aria-description');
    };
    givingFilters.addEventListener('input', updateReminder);
    givingFilters.addEventListener('change', updateReminder);
    givingFilters.addEventListener('reset', () => queueMicrotask(() => {
        selectedPeriod = period?.value;
        updateReminder();
    }));
    givingFilters.addEventListener('submit', () => {
        apply.classList.remove('content-filter-apply-reminder');
        apply.removeAttribute('aria-description');
    });
    window.addEventListener('pageshow', updateReminder);
}

for (const button of document.querySelectorAll('.giving-disclosure button[aria-controls]')) {
    const panel = document.getElementById(button.getAttribute('aria-controls'));
    if (!panel) continue;
    button.addEventListener('click', () => {
        panel.hidden = !panel.hidden;
        button.setAttribute('aria-expanded', String(!panel.hidden));
    });
}

(() => {
    const {config, show} = initializeWorkspaceControls();
    initializeRecentCampaigns(config);
    const confirmations = createFormConfirmations();
    initializeConnectionsWorkspace(config, show);
    initializeCampaignWorkspace(show, confirmations);
    initializeContentWorkspace(show);
    initializeAudienceDefaults();
    wireAudienceMobile();
})();
