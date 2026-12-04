export function enableDialogBackdropDismissal(root) {
    let pressedDialog = null;

    function backdropDialog(event) {
        const dialog = event.target;
        if (!(dialog instanceof HTMLDialogElement) || !dialog.matches(':modal:not([closedby="none" i])')) {
            return null;
        }

        const {left, right, top, bottom} = dialog.getBoundingClientRect();
        const {clientX, clientY} = event;
        return clientX < left || clientX >= right || clientY < top || clientY >= bottom ? dialog : null;
    }

    root.addEventListener('pointerdown', event => {
        if (event.isPrimary) pressedDialog = event.button === 0 ? backdropDialog(event) : null;
    }, true);
    root.addEventListener('pointercancel', event => {
        if (event.isPrimary) pressedDialog = null;
    }, true);
    root.addEventListener('click', event => {
        const dialog = pressedDialog;
        pressedDialog = null;
        // Both ends of the gesture must be on the same backdrop.
        if (!event.detail || !dialog || dialog !== backdropDialog(event)) return;

        event.preventDefault();
        event.stopPropagation();
        if (typeof dialog.requestClose === 'function') {
            dialog.requestClose('cancel');
        } else if (dialog.dispatchEvent(new Event('cancel', {cancelable: true}))) {
            dialog.close('cancel');
        }
    }, true);
}
