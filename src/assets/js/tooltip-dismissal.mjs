// Keep restored dialog focus from reviving help for an action already activated.
export function initializeTooltipDismissal({onDismiss = () => {}, onPointerReentry = () => {}} = {}) {
    const controlFor = node => node?.closest?.('[data-tooltip], [data-audience-tooltip]');
    let pointerControl = null, tabbing = false;
    const dismiss = event => {
        tabbing = false;
        const control = controlFor(event.target);
        if (!control) return;
        control.setAttribute('data-tooltip-dismissed', '');
        onDismiss(control);
    };
    // Capture runs before action handlers open dialogs, including delegated actions.
    document.addEventListener('pointerdown', event => {
        pointerControl = controlFor(event.target);
        dismiss(event);
    }, true);
    document.addEventListener('click', dismiss, true);
    document.addEventListener('keydown', event => {
        tabbing = event.key === 'Tab';
        if (event.key === 'Enter' || event.key === ' ') dismiss(event);
    }, true);
    document.addEventListener('keyup', () => { tabbing = false; }, true);
    document.addEventListener('focus', event => {
        if (tabbing) controlFor(event.target)?.removeAttribute('data-tooltip-dismissed');
        tabbing = false;
    }, true);
    // Modal removal can generate mouseenter without any pointer movement. Only
    // deliberate movement back onto a control starts another hover interaction.
    document.addEventListener('pointermove', event => {
        if (event.pointerType === 'touch') return;
        const control = controlFor(event.target);
        if (control !== pointerControl && control?.hasAttribute('data-tooltip-dismissed')) {
            control.removeAttribute('data-tooltip-dismissed');
            onPointerReentry(control);
        }
        pointerControl = control;
    }, true);
}
