(() => {
    for (const form of document.querySelectorAll('form[data-passkey]')) {
        const start = form.querySelector('[data-passkey-start]');
        if (!window.PublicKeyCredential || !window.isSecureContext) continue;
        start.hidden = false;
        const decode = text => Uint8Array.from(atob(text.replace(/-/g, '+').replace(/_/g, '/')), c => c.charCodeAt(0));
        const encode = buffer => btoa(String.fromCharCode(...new Uint8Array(buffer)));
        form.addEventListener('submit', async event => {
            if (event.submitter?.value === 'remove_passkey' || form.elements.passkey.value) return;
            event.preventDefault();
            start.disabled = true;
            try {
                const publicKey = JSON.parse(form.dataset.passkey);
                publicKey.challenge = decode(publicKey.challenge);
                if (publicKey.user) publicKey.user.id = decode(publicKey.user.id);
                for (const entry of publicKey.allowCredentials || publicKey.excludeCredentials || []) entry.id = decode(entry.id);
                const key = publicKey.user ? await navigator.credentials.create({publicKey}) : await navigator.credentials.get({publicKey});
                const payload = {rawId: encode(key.rawId)};
                for (const field of ['clientDataJSON', 'attestationObject', 'authenticatorData', 'signature', 'userHandle']) {
                    if (key.response[field]) payload[field] = encode(key.response[field]);
                }
                form.elements.passkey.value = JSON.stringify(payload);
                start.disabled = false;
                form.requestSubmit(start);
            } catch {
                form.querySelector('[role=status]').textContent = 'Passkey unavailable or canceled. Try again or use your authenticator.';
                start.disabled = false;
            }
        });
    }
})();
