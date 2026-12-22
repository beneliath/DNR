import {initializeInputModality} from '../input-modality.mjs';
import {$, $$} from './dom.mjs';
import {initializeMessageMonkeyShell} from './shell.mjs';
import {initializeWorkspaceTooltips} from '../workspace-tooltips.mjs';
import {createWorkspaceDialogs} from './dialogs.mjs';
import {initializeWorkspaceSearch} from './search.mjs';

// Shared navigation and account controls for both Home and the editing workspaces.
export function initializeWorkspaceControls() {
    initializeInputModality();
    initializeMessageMonkeyShell();
    initializeWorkspaceTooltips(
        '[data-audience-tooltip], #audience-sidebar [data-tooltip], .action-icon-button[data-tooltip], .audience-account-tools>[data-tooltip]',
        'audience'
    );
    const config = JSON.parse($('#audience-config')?.textContent || '{}');
    document.addEventListener('admin-unlock-changed', event => {
        if (typeof event.detail?.csrf_token === 'string') config.csrf = event.detail.csrf_token;
    });
    $$('[data-audience-admin-unlock]').forEach(button => button.addEventListener('click', () => window.DnrAdminUnlock?.request()));
    document.addEventListener('click', event => {
        $$('details.audience-menu[open], details.audience-filter[open]').forEach(menu => {
            if (!menu.contains(event.target)) menu.open = false;
        });
    });
    const show = createWorkspaceDialogs();
    initializeWorkspaceSearch(config);
    return {config, show};
}
