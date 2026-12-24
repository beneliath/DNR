import {initializeTooltipDismissal} from './tooltip-dismissal.mjs';

export const iconTooltipCaretLeft = (rect, tooltipLeft, tooltipWidth) =>
    Math.max(6, Math.min(tooltipWidth - 20, rect.left + rect.width / 2 - tooltipLeft - 7));

// Render outside the scrollable sidebar so help can extend over the page.
export function initializeWorkspaceTooltips(selector, prefix) {
    let openTooltip = null;
    const dismiss = () => {
        if (!openTooltip) return;
        openTooltip.hidePopover();
        openTooltip.hidden = true;
        openTooltip = null;
    };
    const tooltipDisplays = new WeakMap();
    initializeTooltipDismissal({
        onDismiss: dismiss,
        onPointerReentry: target => tooltipDisplays.get(target)?.(),
    });
    const targets = document.querySelectorAll(selector);
    if (!targets.length) return;
    targets.forEach((target, index) => {
        const icon = target.matches('.action-icon-button, .audience-account-tools>[data-tooltip]');
        const text = () => {
            if (target.matches('.audience-sidebar-collapsed #audience-sidebar [aria-label]') && !target.closest('.audience-subnav')) {
                return target.querySelector('.theme-label')?.textContent || target.getAttribute('aria-label');
            }
            return target.dataset.audienceTooltip || target.dataset.tooltip;
        };
        if (!text()?.trim()) return;
        const tooltip = document.createElement('div');
        tooltip.id = `${prefix}-tooltip-${index}`;
        tooltip.className = `workspace-tooltip ${prefix}-tooltip${icon ? ' audience-icon-tooltip' : ''}`;
        tooltip.setAttribute('role', 'tooltip');
        tooltip.setAttribute('popover', 'manual');
        tooltip.hidden = true;
        tooltip.textContent = text();
        document.body.append(tooltip);
        target.setAttribute('aria-describedby', tooltip.id);
        let timer;
        const display = () => {
            if (target.hasAttribute('data-tooltip-dismissed')) return;
            window.clearTimeout(timer);
            if (openTooltip === tooltip) return;
            dismiss();
            // Keep the active flyout accessible when the sidebar only shows icons.
            if (target.matches('.audience-sidebar-collapsed .audience-nav-item.selected')
                && target.nextElementSibling?.matches('.audience-subnav:not([hidden])')) return;
            tooltip.textContent = text();
            tooltip.hidden = false;
            tooltip.showPopover();
            openTooltip = tooltip;
            const rect = target.getBoundingClientRect(), box = tooltip.getBoundingClientRect();
            const right = target.closest('#app-sidebar')?.getBoundingClientRect().right ?? rect.right;
            const beside = !icon && right + box.width + 20 <= innerWidth;
            const above = !beside && !target.closest('.admin-unlock-banner, .audience-account-tools')
                && (icon || rect.bottom + box.height + 16 > innerHeight) && rect.top >= box.height + 16;
            tooltip.classList.toggle('tooltip-below', !beside && !above);
            tooltip.classList.toggle('tooltip-above', above);
            const left = beside ? right + 12 : Math.max(8, Math.min(rect.left, innerWidth - box.width - 8));
            tooltip.style.left = `${left}px`;
            if (!beside) tooltip.style.setProperty('--tooltip-caret-left', `${iconTooltipCaretLeft(rect, left, box.width)}px`);
            const top = beside ? rect.top + (rect.height - box.height) / 2 : above ? rect.top - box.height - 8 : rect.bottom + 8;
            tooltip.style.top = `${Math.max(8, Math.min(top, innerHeight - box.height - 8))}px`;
        };
        const hideLater = () => {
            window.clearTimeout(timer);
            timer = window.setTimeout(() => {
                // Restored dialog focus must not keep a later hover open. Fresh focus cancels this timer.
                if (openTooltip === tooltip && !target.matches(':hover') && !tooltip.matches(':hover')) dismiss();
            }, 140);
        };
        tooltipDisplays.set(target, display);
        target.addEventListener('mouseenter', display); target.addEventListener('focus', display);
        target.addEventListener('mouseleave', hideLater); target.addEventListener('blur', hideLater);
        tooltip.addEventListener('mouseenter', () => window.clearTimeout(timer)); tooltip.addEventListener('mouseleave', hideLater);
    });
    document.addEventListener('keydown', event => { if (event.key === 'Escape') dismiss(); });
    window.addEventListener('scroll', dismiss, true);
    window.addEventListener('resize', dismiss);
    // A visitor may already be hovering over the sidebar when the deferred script runs.
    const initialTarget = document.querySelector(':is(#app-sidebar, #audience-sidebar) :is([data-tooltip], [data-audience-tooltip]):is(:hover, :focus-visible)');
    if (initialTarget) tooltipDisplays.get(initialTarget)?.();
}
