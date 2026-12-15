export function initializeGivingTrend() {
    const chart = document.querySelector('.giving-trend');
    if (!chart) return;

    const svg = chart.querySelector('.giving-plot');
    const bins = svg.querySelectorAll('.giving-hit');
    const bars = svg.querySelectorAll('.giving-bar');
    const points = svg.querySelector('.amount-line').points;
    const cursor = chart.querySelector('input[type="range"]');
    const overlay = chart.querySelector('.giving-inspect');
    const tooltip = overlay.querySelector('.giving-tooltip');
    const legend = chart.parentElement.querySelectorAll('.giving-key:first-of-type span');
    const date = overlay.querySelector('[data-giving-date]');
    const gifts = overlay.querySelector('[data-giving-gifts]');
    const net = overlay.querySelector('[data-giving-net]');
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
        net.textContent = bin.dataset.net + ' net';
        cursor.setAttribute('aria-valuetext', [date.textContent, gifts.textContent, net.textContent].join(', '));

        // The bar and line have independent scales. Anchor above the higher of the two.
        const point = points.getItem(index);
        const {width, height} = svg.viewBox.baseVal;
        overlay.style.setProperty('--bin-x', 100 * point.x / width + '%');
        overlay.style.setProperty('--bin-line', 100 * point.y / height + '%');
        overlay.style.setProperty('--bin-top', 100 * Math.min(point.y, bars[index].y.baseVal.value) / height + '%');
        overlay.hidden = false;

        // At a peak, make room for the readout without leaving a partly covered label.
        const box = tooltip.getBoundingClientRect();
        for (const label of legend) {
            const rect = label.getBoundingClientRect();
            label.classList.toggle('is-covered', box.top < rect.bottom + 4 &&
                box.left < rect.right + 4 && box.right > rect.left - 4);
        }
    }

    function hide() {
        active?.classList.remove('is-active');
        for (const label of legend) label.classList.remove('is-covered');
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
    document.addEventListener('keydown', event => {
        if (active && event.key === 'Escape') hide();
    });
    cursor.hidden = false;
}
