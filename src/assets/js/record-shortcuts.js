(() => {
    'use strict';
    const owner = document.querySelector('[data-record-user]');
    if (!owner) return;
    const star = owner.matches('[data-record-ref]') ? owner : null;
    const key = 'moed:records:' + owner.dataset.recordUser;
    const valid = value => typeof value === 'string' && /^[a-z]+:[1-9][0-9]{0,17}$/.test(value);
    const clean = (items, limit) => Array.isArray(items) ? [...new Set(items.filter(valid))].slice(0, limit) : [];
    const read = () => {
        let data;
        try { data = JSON.parse(localStorage.getItem(key)); } catch { /* Storage is optional. */ }
        return {favorites: clean(data?.favorites, 20), recent: clean(data?.recent, 10)};
    };
    const save = data => {
        try { localStorage.setItem(key, JSON.stringify(data)); return true; }
        catch { return false; }
    };
    const paint = (button, selected) => {
        button.setAttribute('aria-pressed', String(selected));
        button.title = selected ? 'Remove from Favorites' : 'Add to Favorites';
        button.textContent = selected ? '★ Favorite' : '☆ Favorite';
    };

    if (star) {
        const ref = star.dataset.recordRef;
        if (!valid(ref)) return;
        const update = () => paint(star, read().favorites.includes(ref));
        const data = read();
        data.recent = clean([ref, ...data.recent], 10);
        if (!save(data)) return;
        update();
        star.disabled = false;
        star.addEventListener('click', () => {
            const data = read();
            if (data.favorites.includes(ref)) data.favorites = data.favorites.filter(id => id !== ref);
            else if (data.favorites.length >= 20) {
                star.textContent = '20 favorites saved · Remove one first';
                return;
            } else data.favorites.unshift(ref);
            if (save(data)) update();
            else star.textContent = 'Could not save favorite';
        });
        window.addEventListener('pageshow', update);
        window.addEventListener('storage', update);
        return;
    }

    const status = owner.querySelector('[role=status]');
    const clear = owner.querySelector('[data-clear-recent]');
    let request;
    const render = async () => {
        request?.abort();
        if (!owner.open) return;
        const lists = read();
        const refs = [...new Set([...lists.favorites, ...lists.recent])];
        let records = {};
        status.textContent = 'Loading records…';
        clear.hidden = true;
        for (const list of owner.querySelectorAll('ul')) list.replaceChildren();
        if (refs.length) {
            request = new AbortController();
            const params = new URLSearchParams({records: refs.join(','), user: owner.dataset.recordUser});
            try {
                const response = await fetch('search.php?' + params, {cache:'no-store', signal:request.signal});
                if (!response.ok || response.redirected) throw new Error();
                records = await response.json();
            } catch (error) {
                if (error.name !== 'AbortError') status.textContent = 'Could not load records. Reopen this section to retry.';
                return;
            }
        }
        status.textContent = 'Saved in this browser for your account';
        for (const list of owner.querySelectorAll('[data-record-list]')) {
            const favorites = list.dataset.recordList === 'favorites';
            for (const ref of lists[list.dataset.recordList]) {
                const record = records[ref];
                if (!record && !favorites) continue;
                const row = document.createElement('li');
                if (record) {
                    const link = document.createElement('a');
                    link.href = record.href;
                    link.textContent = record.title;
                    const type = document.createElement('span');
                    type.textContent = record.label;
                    row.append(link, type);
                } else row.textContent = 'Record unavailable';
                if (favorites) {
                    const remove = document.createElement('button');
                    remove.type = 'button';
                    remove.className = 'record-favorite';
                    remove.textContent = 'Remove';
                    remove.setAttribute('aria-label', 'Remove ' + (record?.title || 'record') + ' from Favorites');
                    remove.addEventListener('click', () => {
                        const data = read();
                        data.favorites = data.favorites.filter(id => id !== ref);
                        if (save(data)) { owner.querySelector('summary').focus(); render(); }
                    });
                    row.append(remove);
                }
                list.append(row);
            }
            if (!list.children.length) {
                const empty = document.createElement('li');
                empty.textContent = favorites ? 'Select ☆ Favorite on a record to save it here.' : 'No recently viewed records';
                list.append(empty);
            }
        }
        clear.hidden = !lists.recent.length;
    };
    clear.addEventListener('click', () => {
        if (save({...read(), recent: []})) { owner.querySelector('summary').focus(); render(); }
    });
    owner.addEventListener('toggle', render);
    window.addEventListener('pageshow', event => { if (event.persisted) render(); });
    window.addEventListener('storage', event => { if (!event.key || event.key === key) render(); });
    if (owner.open) render();
})();
