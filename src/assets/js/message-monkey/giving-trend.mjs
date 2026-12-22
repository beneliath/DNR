export function initializeGivingTrend() {
    const disposers = Array.from(document.querySelectorAll('.giving-trend'), initializeChart);
    return () => disposers.forEach(dispose => dispose());
}

function initializeChart(chart) {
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
    cursor.addEventListener('focus', () => show(cursor.valueAsNumber));
    cursor.addEventListener('input', () => show(cursor.valueAsNumber));
    cursor.addEventListener('blur', hide);
    const onKey = event => {
        if (active && event.key === 'Escape') hide();
    };
    document.addEventListener('keydown', onKey);
    cursor.hidden = false;
    return () => document.removeEventListener('keydown', onKey);
}
