(function () {
    'use strict';
    const form = document.getElementById('database-backup-form');
    const status = document.getElementById('database-backup-status');
    if (!form || !status || !window.fetch) return;
    const button = form.querySelector('button[type="submit"]');
    const stage = document.getElementById('database-backup-stage');
    const message = document.getElementById('database-backup-message');
    const progress = document.getElementById('database-backup-progress');
    const elapsed = document.getElementById('database-backup-elapsed');
    const download = document.getElementById('database-backup-download');
    const checksum = document.getElementById('database-backup-checksum');
    const factorDialog = document.getElementById('database-backup-factor-dialog');
    const factorForm = document.getElementById('database-backup-factor-form');
    const factorFields = document.getElementById('database-backup-factor-fields');
    const factorCode = document.getElementById('backup_admin_code');
    const useFactorDialog = factorDialog && factorForm && factorFields && factorCode
        && typeof factorDialog.showModal === 'function';
    let timer = null;
    let submitting = false;
    let failures = 0;
    let active = false;
    function pending(value) {
        active = value;
        button.disabled = value;
        form.querySelectorAll('input[type="password"], input[name="admin_code"]').forEach(function (field) {
            field.disabled = value;
        });
        if (useFactorDialog) factorCode.disabled = value;
        form.setAttribute('aria-busy', String(value));
        progress.hidden = !value;
    }
    function render(job) {
        if (!job || job.status === 'idle') { pending(false); return; }
        const working = ['queued', 'running', 'verifying'].includes(job.status);
        pending(working);
        status.hidden = false;
        status.dataset.state = working ? 'pending' : job.status === 'ready' ? 'success' : 'warning';
        stage.textContent = { queued: 'Backup Queued', running: 'Creating Your Backup', verifying: 'Verifying Your Backup', ready: 'Backup Ready', failed: 'Backup Failed' }[job.status] || 'Backup Status';
        message.textContent = job.message || '';
        const seconds = Math.max(0, Math.floor(Date.now() / 1000) - job.created_at);
        elapsed.textContent = working ? Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0') + ' elapsed'
            + (job.plaintext_size > 0 ? ' · ' + Math.floor(job.plaintext_size / 1048576) + ' MB processed' : '') : '';
        download.hidden = job.status !== 'ready';
        checksum.textContent = '';
        if (job.status === 'ready' && /^[a-f0-9]{32}$/.test(job.id)) {
            const history = document.getElementById('database-backup-last-created');
            if (history && job.ready_label) history.textContent = job.ready_label;
            download.href = 'database_backup_download.php?job=' + job.id;
            checksum.textContent = 'Available until ' + window.DnrUserTime.format(job.expires_at * 1000, {dateStyle:'medium',timeStyle:'medium'})
                + '. SHA-256: ' + job.sha256;
        }
        if (working) schedule(2000);
    }
    function schedule(delay) { window.clearTimeout(timer); timer = window.setTimeout(poll, delay); }
    async function request(url, options) {
        const controller = new AbortController();
        const timeout = window.setTimeout(function () { controller.abort(); }, 35000);
        try {
            const response = await window.fetch(url, Object.assign({ credentials: 'same-origin', cache: 'no-store', signal: controller.signal }, options));
            const result = await response.json();
            if (!response.ok) { const error = new Error(result.error || 'Unable to check backup progress.'); error.status = response.status; throw error; }
            return result;
        } finally { window.clearTimeout(timeout); }
    }
    async function poll() {
        try {
            const job = await request('database_maintenance.php?backup_status=1');
            failures = 0;
            render(job);
        } catch (error) {
            status.hidden = false;
            if ([403, 404, 410].includes(error.status)) {
                pending(false); download.hidden = true;
                stage.textContent = 'Backup Unavailable'; message.textContent = error.message;
                return;
            }
            // A failed progress request does not cancel or duplicate the server-side job.
            message.textContent = 'Progress is temporarily unavailable. Backup creation may still be running. Retrying…';
            failures += 1;
            schedule(Math.min(30000, 2000 * Math.pow(2, Math.min(failures, 4))));
        }
    }
    async function startBackup() {
        if (submitting || active) return;
        submitting = true;
        window.clearTimeout(timer);
        const data = new FormData(form);
        if (useFactorDialog) {
            data.set('admin_code', factorCode.value);
            factorCode.value = '';
            factorDialog.close();
        }
        data.set('response_format', 'json');
        pending(true); status.hidden = false; download.hidden = true;
        stage.textContent = 'Starting Your Backup'; message.textContent = 'Checking authentication and queuing your encrypted backup…';
        try {
            const job = await request(form.getAttribute('action'), { method: 'POST', body: data });
            form.querySelectorAll('input[type="password"], input[name="admin_code"]').forEach(function (field) { field.value = ''; });
            render(job);
        } catch (error) {
            message.textContent = error.message;
            if (error.status && error.status < 500) { pending(false); stage.textContent = 'Backup Not Started'; }
            else { message.textContent = 'The request was interrupted. Checking whether your backup started…'; schedule(2000); }
        } finally { submitting = false; }
    }
    if (useFactorDialog) {
        // Keep the ordinary required field usable without JavaScript. Moving it
        // into its own form makes validation run only when the dialog is shown.
        factorForm.prepend(factorFields);
        factorCode.classList.add('confirmation-dialog-input');
        factorFields.querySelector('label').classList.add('confirmation-dialog-label');
        document.getElementById('database-backup-factor-cancel').addEventListener('click', function () { factorCode.value = ''; factorDialog.close(); });
        factorDialog.addEventListener('cancel', function () { factorCode.value = ''; });
        factorForm.addEventListener('submit', async function (event) {
            event.preventDefault();
            if (!factorDialog.open || !factorForm.reportValidity() || !form.reportValidity()) return;
            await startBackup();
        });
    }
    form.addEventListener('submit', async function (event) {
        if (event.defaultPrevented) return;
        event.preventDefault();
        if (submitting || active) return;
        if (useFactorDialog) {
            if (!factorDialog.open) {
                factorCode.value = '';
                factorDialog.showModal();
                factorCode.focus();
            }
            return;
        }
        await startBackup();
    });
    try { render(JSON.parse(status.dataset.job || 'null')); } catch (error) { /* Poll authoritative server state. */ }
    if (!active) schedule(0);
    window.addEventListener('pageshow', function (event) { if (event.persisted) schedule(0); });
})();
