// Connections is the single pagination pattern for MessageMonkey, including async lists.
export const audiencePageSizes = [10, 25, 50, 100, 200];
const preferenceKey = label => {
  const identity = document.body?.dataset.audienceKey;
  if (!identity) return '';
  const url = new URL(location.href), view = url.searchParams.get('view') || 'contacts';
  return `mm-page-size:${identity}:${view}:${label}`;
};

function rememberedSize(key) {
  try { const size = Number(localStorage.getItem(key));return audiencePageSizes.includes(size) ? size : null; }
  catch { return null; }
}

// Keep each preview at its own natural height. Choose the number of complete
// previews that comes closest to the usual 10px padding above and below.
function previewPadding(previews, height) {
  let used = 0, best = null;
  for (let i = 0; i < previews.length; i++) {
    used += Math.max(34, previews[i].getBoundingClientRect().height) + 1; // Avatar or text, plus divider.
    const padding = (height - used) / (2 * (i + 1));
    if (padding < 6) break;
    if (i === previews.length - 1 && padding >= 10) return null;
    if (best === null || Math.abs(padding - 10) < Math.abs(best - 10)) best = padding;
    if (padding <= 10) break;
  }
  return best;
}

// Distribute spare room across complete rows without moving the pager.
// Short lists and phone layouts keep their natural content height.
function fitListRows(host) {
  const inbox = host.matches('.inbox-thread-list');
  let viewport, table, previews;
  const measure = () => {
    if (!viewport) return;
    const height = viewport.clientHeight; // Excludes any horizontal scrollbar.
    if (inbox) {
      const padding = height && getComputedStyle(host.closest('.inbox-layout')).display === 'grid'
        ? previewPadding(previews, height) : null;
      viewport.style.setProperty('--inbox-row-padding', padding === null ? '' : padding + 'px');
      viewport.toggleAttribute('data-mm-whole-rows', padding !== null);
    } else {
      let count = 0;
      const heading = table.tHead.getBoundingClientRect().height;
      const room = height - heading;
      // Single-line Connections rows normally match the column header height.
      if (heading && room >= heading * 0.85 && viewport.scrollHeight > height && getComputedStyle(viewport).overflowY === 'auto') {
        count = Math.min(Math.round(room / heading), Math.floor(room / (heading * 0.85)));
      }
      viewport.style.setProperty('--mm-row-height', count ? room / count + 'px' : '');
      viewport.style.scrollPaddingTop = count ? heading + 'px' : '';
      viewport.toggleAttribute('data-mm-whole-rows', count > 0);
    }
  };
  // Only observe the available space and intrinsic content, never the padded
  // rows. Fit during resize delivery, before paint, without an extra frame.
  const sizes = new ResizeObserver(measure);
  const observe = () => {
    sizes.disconnect();
    table = host.querySelector('[data-people-table]');
    viewport = inbox ? host : table?.parentElement;
    if (!viewport) return;
    sizes.observe(viewport);
    if (inbox) {
      previews = viewport.querySelectorAll('.inbox-thread-copy');
      for (const copy of previews) sizes.observe(copy);
    } else {
      sizes.observe(table.tHead);
    }
    measure();
  };
  // Filtering swaps the Connections table. Inbox adds adjacent pages in place.
  new MutationObserver(observe).observe(host, {childList: true});
  observe();
}

export function wireAudiencePagination(root = document) {
  if ('ResizeObserver' in window) {
    root.querySelectorAll('.audience-connections-mode [data-audience-results], .inbox-thread-list').forEach(fitListRows);
  }
  root.addEventListener('change', event => {
    if (event.target.matches('[data-mm-page-size]')) event.target.closest('form')?.requestSubmit();
  });
}

export function renderAudiencePagination(host, {total, page = 1, pageSize = 25, onChange, label = 'Results Pages'}) {
  const key = preferenceKey(label);
  if (key && host.dataset.mmPageSizePreference !== key) {
    host.dataset.mmPageSizePreference = key;
    const size = rememberedSize(key);
    if (size && size !== pageSize) { onChange({page: 1, pageSize: size});return; }
  }
  const pages = Math.max(1, Math.ceil(total / pageSize));
  page = Math.max(1, Math.min(pages, page));
  const node = (tag, text, className) => {
    const element = document.createElement(tag);
    if (text !== undefined) element.textContent = text;
    if (className) element.className = className;
    return element;
  };
  host.replaceChildren();host.classList.add('mm-pagination');host.dataset.mmPagination = '';
  host.setAttribute('role', 'navigation');host.setAttribute('aria-label', label);
  const size = node('div', undefined, 'mm-pagination-size'), sizeLabel = node('label', 'Items Per Page '), select = node('select');
  [...new Set([...audiencePageSizes, pageSize])].sort((a,b)=>a-b).forEach(value => {
    const option = node('option', String(value));option.value = value;option.selected = value === pageSize;select.append(option);
  });
  select.addEventListener('change', () => {
    const size = Number(select.value);
    if (key && audiencePageSizes.includes(size)) { try { localStorage.setItem(key, String(size)); } catch { /* Storage may be disabled. */ } }
    onChange({page: 1, pageSize: size});
  });
  sizeLabel.append(select);size.append(sizeLabel);
  const format = value => value.toLocaleString('en-US');
  const range = node('span', `${total ? format((page-1)*pageSize+1)+'–'+format(Math.min(page*pageSize,total)) : '0'} of ${format(total)}`, 'mm-pagination-range');
  range.setAttribute('aria-live', 'polite');
  const controls = node('div', undefined, 'mm-pagination-controls');
  for (const [name, iconPath, target, enabled] of [['Previous Page','M20 12H4m7-7-7 7 7 7',page-1,page>1],['Next Page','M4 12h16m-7-7 7 7-7 7',page+1,page<pages]]) {
    if (name === 'Next Page') controls.append(node('span', `${page} / ${pages}`, 'mm-pagination-page'));
    const button = node('button', undefined, 'mm-pagination-arrow');button.type = 'button';button.disabled = !enabled;
    const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    svg.setAttribute('viewBox', '0 0 24 24');svg.setAttribute('aria-hidden', 'true');svg.setAttribute('focusable', 'false');
    const path = document.createElementNS(svg.namespaceURI, 'path');path.setAttribute('d', iconPath);svg.append(path);button.append(svg);
    button.setAttribute('aria-label', name);button.dataset.tooltip = name;
    button.addEventListener('click', () => onChange({page: target, pageSize}));controls.append(button);
  }
  host.append(size, range, controls);
}
