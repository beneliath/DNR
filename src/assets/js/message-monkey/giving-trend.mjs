export function initializeGivingTrend() {
    const dialog = document.getElementById('giving-trend-gifts');
    if (!dialog) return;
    const list = dialog.querySelector('.giving-gift-list');
    const status = dialog.querySelector('[role=status]');
    const body = dialog.querySelector('tbody');
    let request;

    function clearGifts() {
        request?.abort();
        list.hidden = true;
        body.replaceChildren();
    }
    dialog.addEventListener('close', () => {
        if (!dialog.open) clearGifts();
    });
    body.addEventListener('click', event => {
        if (event.target.closest('a,button') || window.getSelection()?.type === 'Range') return;
        event.target.closest('tr')?.querySelector('a')?.click();
    });

    async function openGifts(bin, basis) {
        if (dialog.open) return;
        clearGifts();
        const url = new URL(dialog.dataset.giftsUrl, location.href);
        url.searchParams.set('bin', bin.dataset.bin);
        url.searchParams.set('trend_basis', basis);
        dialog.querySelector('h2').textContent = 'Gifts · ' + bin.dataset.date;
        status.textContent = 'Loading gifts…';
        dialog.showModal();
        request = new AbortController();
        const {signal} = request;
        try {
            const response = await fetch(url, {signal, cache:'no-store', headers:{Accept:'application/json'}});
            if (!response.ok || response.redirected) throw new Error('Gifts unavailable');
            const {gifts, net, gross, known} = await response.json();
            if (signal.aborted || !dialog.open) return;
            if (!Array.isArray(gifts)) throw new Error('Missing gifts');
            if (!gifts.length) {
                status.textContent = 'No gifts in this period.';
                return;
            }
            const rows = document.createDocumentFragment();
            for (const gift of gifts) {
                const row = document.createElement('tr');
                const name = row.insertCell();
                if (Number.isSafeInteger(gift.contact_id) && gift.contact_id > 0) {
                    const profile = document.createElement('a');
                    profile.href = `audience.php?view=contact&id=${gift.contact_id}&tab=giving`;
                    if (Number.isSafeInteger(gift.donation_id) && gift.donation_id > 0) {
                        profile.href += `&donation=${gift.donation_id}#giving-gift-${gift.donation_id}`;
                    }
                    profile.target = '_blank';
                    profile.rel = 'noopener';
                    profile.title = 'Open Giving History in a new tab';
                    profile.textContent = gift.name;
                    name.append(profile);
                } else if (gift.unmatched) {
                    const label = document.createElement('span');
                    label.className = 'giving-unmatched-donor';
                    label.textContent = gift.name;
                    name.append(label);
                } else {
                    name.textContent = gift.name;
                }
                if (gift.recurring) {
                    const badge = document.createElement('span');
                    badge.className = 'giving-recurring-badge';
                    badge.setAttribute('role', 'img');
                    badge.setAttribute('aria-label', 'Recurring gift');
                    badge.title = 'Recurring gift';
                    name.prepend(badge);
                }
                for (const key of ['timestamp','method','net','gross','lifetime']) {
                    row.insertCell().textContent = gift[key];
                }
                rows.append(row);
            }
            body.replaceChildren(rows);
            const count = gifts.length.toLocaleString('en-US') + (gifts.length === 1 ? ' gift' : ' gifts');
            const coverage = known < gifts.length ? ` (${known} of ${gifts.length})` : '';
            const grossTotal = known ? gross + ' gross' + coverage : 'Gross unavailable';
            status.textContent = count + ' · ' + net + ' net · ' + grossTotal;
            list.hidden = false;
            list.querySelector('.audience-table-scroll').scrollTop = 0;
        } catch {
            if (!signal.aborted) status.textContent = 'Couldn’t load gifts. Close this window and try again.';
        }
    }

    const disposers = Array.from(document.querySelectorAll('.giving-trend'), chart => initializeChart(chart, openGifts));
    return () => {
        clearGifts();
        if (dialog.open) dialog.close();
        disposers.forEach(dispose => dispose());
    };
}

function initializeChart(chart, openGifts) {
    const basis = chart.closest('[data-giving-basis]').dataset.givingBasis;
    const svg = chart.querySelector('.giving-plot');
    const bins = svg.querySelectorAll('.giving-hit');
    const points = svg.querySelector('.amount-line').points;
    const cursor = chart.querySelector('input[type="range"]');
    const overlay = chart.querySelector('.giving-inspect');
    const date = overlay.querySelector('[data-giving-date]');
    const gifts = overlay.querySelector('[data-giving-gifts]');
    const amount = overlay.querySelector('[data-giving-amount]');
    let active;

    function show(index) {
        const bin = bins[index];
        if (active === bin) return;
        active?.classList.remove('is-active');
        active = bin;
        active.classList.add('is-active');
        cursor.valueAsNumber = index;
        date.textContent = bin.dataset.date;
        gifts.textContent = bin.dataset.gifts;
        amount.textContent = bin.dataset.amount;
        cursor.setAttribute('aria-valuetext', [date.textContent, gifts.textContent, amount.textContent].join(', '));

        const point = points.getItem(index);
        const {width, height} = svg.viewBox.baseVal;
        overlay.style.setProperty('--bin-x', 100 * point.x / width + '%');
        overlay.style.setProperty('--bin-line', 100 * point.y / height + '%');
        overlay.hidden = false;
    }

    function hide() {
        active?.classList.remove('is-active');
        active = null;
        overlay.hidden = true;
    }

    function inspect(event) {
        const bounds = svg.getBoundingClientRect();
        const index = Math.floor((event.clientX - bounds.left) / bounds.width * bins.length);
        show(Math.max(0, Math.min(index, bins.length - 1)));
    }

    chart.addEventListener('pointerenter', inspect);
    chart.addEventListener('pointermove', inspect);
    chart.addEventListener('pointerdown', event => {
        if (event.button !== 0) return;
        event.preventDefault();
        inspect(event);
        cursor.focus({preventScroll: true});
    });
    chart.addEventListener('pointerleave', event => {
        if (event.pointerType !== 'touch') hide();
    });
    chart.addEventListener('pointercancel', hide);
    chart.addEventListener('click', event => {
        inspect(event);
        openGifts(active, basis);
    });
    cursor.addEventListener('focus', () => show(cursor.valueAsNumber));
    cursor.addEventListener('input', () => show(cursor.valueAsNumber));
    cursor.addEventListener('blur', hide);
    cursor.addEventListener('keydown', event => {
        if (event.key === 'Enter' || event.key === ' ') {
            event.preventDefault();
            openGifts(bins[cursor.valueAsNumber], basis);
        }
    });
    const onKey = event => {
        if (active && event.key === 'Escape') hide();
    };
    document.addEventListener('keydown', onKey);
    cursor.hidden = false;
    return () => document.removeEventListener('keydown', onKey);
}
