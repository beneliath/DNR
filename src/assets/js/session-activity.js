// Keep drafts in their original tab. Never copy form contents or credentials to storage.
(() => {
    const config = JSON.parse(document.querySelector('meta[name="session-limits"]').content);
    const url = new URL('session_activity.php', location.href);
    let nextActivity = 0, pending = false, deadline, maximum, timer;
    const warning = document.createElement('dialog');
    warning.setAttribute('aria-labelledby', 'session-warning');
    const message = document.createElement('p');
    message.id = 'session-warning';
    const stay = document.createElement('button');
    stay.type = 'button';
    stay.textContent = 'Stay signed in';
    const signIn = document.createElement('a');
    signIn.href = 'login.php';
    signIn.target = '_blank';
    signIn.rel = 'noopener';
    signIn.textContent = 'Sign in in another tab';
    const close = document.createElement('button');
    close.type = 'button';
    close.textContent = 'Return to draft';
    close.onclick = () => warning.close();
    stay.onclick = () => refresh(true);
    warning.append(message, stay, ' ', signIn, ' ', close);
    document.body.append(warning);

    function update(limits) {
        const now = Date.now();
        deadline = now + limits.remaining * 1000;
        maximum = now + limits.maximum * 1000;
        clearTimeout(timer);
        if (limits.remaining > 120) {
            warning.close();
            timer = setTimeout(() => refresh(false), deadline - now - 120000);
            return;
        }
        stay.hidden = limits.maximum <= 120 || !limits.remaining;
        message.textContent = !limits.remaining
            ? 'Your session may have expired. Keep this tab open to copy unsaved work before reloading.'
            : 'Your session expires within two minutes. Save your changes now.';
        if (!warning.open) warning.showModal();
        if (limits.remaining) timer = setTimeout(() => refresh(false), deadline - now + 500);
    }

    async function refresh(active) {
        if (pending) return;
        pending = true;
        try {
            const response = await fetch(url, {method:'POST', cache:'no-store', redirect:'error',
                body:new URLSearchParams({csrf_token:config.csrf, activity:active ? '1' : '0'})});
            if (!response.ok) throw new Error('Session check failed');
            update(await response.json());
        } catch {
            if (Date.now() >= deadline - 120000) update({remaining:0, maximum:0});
        } finally {
            pending = false;
        }
    }
    function activity(event) {
        if (!event.isTrusted || document.hidden || warning.open || Date.now() < nextActivity) return;
        nextActivity = Date.now() + 30000;
        refresh(true);
    }
    for (const type of ['pointerdown','keydown','wheel','touchstart']) {
        document.addEventListener(type, activity, {capture:true, passive:true});
    }
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden && Date.now() >= deadline - 120000) refresh(false);
    });
    update(config);
})();
