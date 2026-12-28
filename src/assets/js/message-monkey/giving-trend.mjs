export function initializeGivingTrend(showComparison = true) {
    const dialog = document.getElementById('giving-trend-gifts');
    if (!dialog) return;
    const previous = dialog.querySelector('[data-giving-previous]');
    const next = dialog.querySelector('[data-giving-next]');
    const list = dialog.querySelector('.giving-gift-list');
    const status = dialog.querySelector('[role=status]');
    const segment = dialog.querySelector('.giving-segment-unthanked');
    const body = dialog.querySelector('tbody');
    const viewport = list.querySelector('.audience-table-scroll');
    const table = body.closest('table');
    const recurring = dialog.querySelector('.giving-gift-legend .giving-recurring-badge');
    const manual = new Map(Array.from(dialog.querySelectorAll('.giving-gift-legend .giving-manual-badge'),
        icon => [icon.dataset.frequency, icon]));
    const thanked = dialog.querySelector('.giving-gift-legend .giving-thanked-badge');
    const noEmail = dialog.querySelector('.giving-gift-legend .giving-no-email-badge');
    const cleaned = dialog.querySelector('.giving-gift-legend .giving-cleaned-badge');
    let activeChart, request;

    // Gift rows can wrap, so use their actual edges before enabling the shared
    // end-of-row scroll snapping. Keep oversized cards freely scrollable.
    function fitGifts() {
        if (!dialog.open || list.hidden) return;
        viewport.style.height = '';
        const room = viewport.clientHeight;
        const top = table.getBoundingClientRect().top;
        let bottom = 0;
        if (room && viewport.scrollHeight > room) {
            for (const row of body.rows) {
                const edge = Math.ceil(row.getBoundingClientRect().bottom - top);
                if (edge > room) break;
                bottom = edge;
            }
        }
        viewport.toggleAttribute('data-mm-whole-rows', bottom > 0);
        if (bottom) viewport.style.height = bottom + (viewport.offsetHeight - room) + 'px';
    }
    const sizes = new ResizeObserver(fitGifts);

    function giftBadge(icon, label) {
        const badge = icon.cloneNode(true);
        badge.removeAttribute('aria-hidden');
        badge.setAttribute('role', 'img');
        badge.setAttribute('aria-label', label);
        badge.title = label;
        return badge;
    }

    const explanation = document.getElementById('giving-thank-you-match');
    function thanksButton(gift) {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = thanked.className;
        if (gift.cleaned) button.classList.add('giving-cleaned-badge');
        button.title = (gift.cleaned ? 'Cleaned email address · ' : '') + 'Why is this gift marked thanked?';
        button.setAttribute('aria-label', button.title);
        button.setAttribute('aria-haspopup', 'dialog');
        button.setAttribute('aria-controls', explanation.id);
        button.append((gift.cleaned ? cleaned : thanked).querySelector('svg').cloneNode(true));
        button.addEventListener('click', () => {
            const match = gift.thank_you;
            explanation.querySelector('[data-thanks-gift]').textContent = gift.name + ' · ' + match.gift;
            explanation.querySelector('[data-thanks-sent]').textContent = match.sent;
            explanation.querySelector('[data-thanks-source]').textContent = match.linked
                ? 'The email went to an approved linked connection.'
                : 'The email went to this connection.';
            explanation.querySelector('a').href = 'audience.php?view=contact&id=' + match.recipient_id + '&tab=correspondence';
            explanation.showModal();
        });
        return button;
    }

    function clearGifts() {
        request?.abort();
        sizes.disconnect();
        window.removeEventListener('resize', fitGifts);
        segment.hidden = true;
        segment.removeAttribute('href');
        list.hidden = true;
        body.replaceChildren();
    }
    dialog.addEventListener('close', () => {
        if (!dialog.open) clearGifts();
    });
    segment.addEventListener('click', () => dialog.close());
    body.addEventListener('click', event => {
        if (event.target.closest('a,button') || window.getSelection()?.type === 'Range') return;
        event.target.closest('tr')?.querySelector('a')?.click();
    });

    previous.addEventListener('click', () => loadGifts(-1));
    next.addEventListener('click', () => loadGifts(1));
    dialog.addEventListener('keydown', event => {
        if (event.defaultPrevented || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) return;
        if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') return;
        event.preventDefault();
        loadGifts(event.key === 'ArrowLeft' ? -1 : 1);
    });

    function openGifts(chart) {
        if (dialog.open) return;
        activeChart = chart;
        loadGifts(0);
    }

    async function loadGifts(offset) {
        const {bins, cursor, basis} = activeChart;
        const index = cursor.valueAsNumber + offset;
        const bin = bins[index];
        if (!bin) return;
        clearGifts();
        cursor.valueAsNumber = index;
        // Keep keyboard focus on the arrow even when it reaches the range boundary.
        previous.setAttribute('aria-disabled', String(index === 0));
        next.setAttribute('aria-disabled', String(index === bins.length - 1));
        const url = new URL(dialog.dataset.giftsUrl, location.href);
        url.searchParams.set('bin', bin.dataset.bin);
        url.searchParams.set('trend_basis', basis);
        dialog.querySelector('h2').textContent = 'Gifts · ' + bin.dataset.date;
        status.textContent = 'Loading gifts…';
        if (!dialog.open) dialog.showModal();
        request = new AbortController();
        const {signal} = request;
        try {
            const response = await fetch(url, {signal, cache:'no-store', headers:{Accept:'application/json'}});
            if (!response.ok || response.redirected) throw new Error('Gifts unavailable');
            const {gifts, net, gross, known, unthanked_url, unthanked_count} = await response.json();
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
                if (gift.thanked && gift.thank_you) name.prepend(thanksButton(gift));
                else if (gift.cleaned) name.prepend(giftBadge(cleaned, 'Cleaned email address'));
                else if (gift.no_email) name.prepend(giftBadge(noEmail, 'No Email Address'));
                if (gift.recurring) name.prepend(giftBadge(recurring, 'Recurring gift'));
                else if (manual.has(gift.manual_frequency)) {
                    const icon = manual.get(gift.manual_frequency);
                    name.prepend(giftBadge(icon, 'Manually recurring donor · ' + gift.manual_frequency));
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
            if (unthanked_url && unthanked_count > 0) {
                segment.querySelector('[data-unthanked-count]').textContent = unthanked_count.toLocaleString('en-US');
                segment.href = unthanked_url;
                segment.hidden = false;
            }
            list.hidden = false;
            viewport.scrollTop = 0;
            sizes.observe(table);
            sizes.observe(list.querySelector('.giving-gift-footer'));
            window.addEventListener('resize', fitGifts);
            fitGifts();
        } catch {
            if (!signal.aborted) status.textContent = 'Couldn’t load gifts. Close this window and try again.';
        }
    }

    const charts = Array.from(document.querySelectorAll('.giving-trend'), chart => initializeChart(chart, openGifts));
    const toggle = document.querySelector('.giving-comparison-switch');
    if (toggle) {
        const setComparison = enabled => {
            toggle.setAttribute('aria-checked', String(enabled));
            charts.forEach(chart => chart.compare(enabled));
        };
        setComparison(showComparison);
        toggle.addEventListener('click', () => {
            setComparison(toggle.getAttribute('aria-checked') !== 'true');
        });
    }
    return () => {
        clearGifts();
        if (dialog.open) dialog.close();
        charts.forEach(chart => chart.dispose());
    };
}

function initializeChart(chart, openGifts) {
    const basis = chart.closest('[data-giving-basis]').dataset.givingBasis;
    const svg = chart.querySelector('.giving-plot');
    const bins = svg.querySelectorAll('.giving-hit');
    const line = svg.querySelector('.amount-line');
    const sharedPoints = line.getAttribute('points');
    const cursor = chart.querySelector('input[type="range"]');
    const selection = {bins, cursor, basis};
    const overlay = chart.querySelector('.giving-inspect');
    const date = overlay.querySelector('[data-giving-date]');
    const gifts = overlay.querySelector('[data-giving-gifts]');
    const amount = overlay.querySelector('[data-giving-amount]');
    const comparison = overlay.querySelector('[data-giving-comparison]');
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
        const values = [date.textContent, gifts.textContent, amount.textContent];
        if (comparison && !comparison.hidden) {
            comparison.textContent = bin.dataset.comparison;
            values.push('Comparison ' + comparison.textContent);
        }
        cursor.setAttribute('aria-valuetext', values.join(', '));

        const point = line.points.getItem(index);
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
        openGifts(selection);
    });
    cursor.addEventListener('focus', () => show(cursor.valueAsNumber));
    cursor.addEventListener('input', () => show(cursor.valueAsNumber));
    cursor.addEventListener('blur', hide);
    cursor.addEventListener('keydown', event => {
        if (event.key === 'Enter' || event.key === ' ') {
            event.preventDefault();
            openGifts(selection);
        }
    });
    const onKey = event => {
        if (active && event.key === 'Escape') hide();
    };
    document.addEventListener('keydown', onKey);
    cursor.hidden = false;
    return {
        compare(enabled) {
            if (!comparison) return;
            hide();
            comparison.hidden = !enabled;
            cursor.removeAttribute('aria-valuetext');
            if (!line.dataset.soloPoints) return;
            const points = enabled ? sharedPoints : line.dataset.soloPoints;
            line.setAttribute('points', points);
            svg.querySelector('.amount-halo').setAttribute('points', points);
            svg.querySelector('.giving-single-point')?.setAttribute('cy', line.points.getItem(0).y);
        },
        dispose: () => document.removeEventListener('keydown', onKey)
    };
}
