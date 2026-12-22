// Build an email fragment from the displayed answer at click time. Tables may
// have changed pages since the reply arrived. Never copy application markup,
// hidden contacts, internal links or other turns in the conversation.
function responseFormats(answer, recommendations, series) {
  const element = (tag, style, text) => {
    const el = document.createElement(tag);
    if (style) el.style.cssText = style;
    if (text !== undefined) el.textContent = text;
    return el;
  };
  const html = element('div', 'font:14px/1.5 Arial,sans-serif;color:#202538;background:#fff');
  const plain = [];
  function paragraph(text, style = '') {
    if (!text) return;
    html.append(element('p', 'margin:0 0 12px;white-space:pre-wrap;' + style, text));
    plain.push(text);
  }
  function title(text) {
    html.append(element('h3', 'margin:0 0 8px;font-size:16px', text));
    plain.push(text);
  }
  function table(headers, rows) {
    const grid = element('table', 'border-collapse:collapse;margin:0 0 16px;font:13px/1.4 Arial,sans-serif;color:#202538');
    const header = grid.createTHead(), body = grid.createTBody();
    for (const [index, values] of [headers, ...rows].entries()) {
      const row = (index ? body : header).insertRow();
      const background = !index ? '#e9e9f7' : index % 2 ? '#fff' : '#f6f7fb';
      for (const value of values) {
        const cell = element(index ? 'td' : 'th', 'border:1px solid #d5d8e3;text-align:left;padding:6px 9px;vertical-align:top;background:' + background, value);
        if (!index) cell.scope = 'col';
        row.append(cell);
      }
    }
    html.append(grid);
    plain.push([headers, ...rows].map(row => row.join('\t')).join('\n'));
  }
  function reportTable(grid) {
    if (!grid?.tHead?.rows.length) return;
    const values = row => Array.from(row.cells, cell => cell.textContent);
    paragraph(grid.caption?.textContent, 'font-weight:bold');
    table(values(grid.tHead.rows[0]), Array.from(grid.tBodies[0].rows, values));
  }

  title(answer.querySelector('h3').textContent);
  for (const block of answer.children) {
    if (block.hidden || block.getAttribute('role') === 'status') continue;
    if (block.matches('p')) {
      // Observation links are local navigation controls.
      const text = Array.from(block.childNodes).filter(child => child.nodeType === Node.TEXT_NODE).map(child => child.textContent).join('').trim();
      paragraph(text, block.matches('.ai-scope') ? 'font-size:13px;color:#525973' : '');
    } else if (block.matches('.analytics-ai-table-scroll')) {
      reportTable(block.querySelector('table'));
    } else if (block.matches('.analytics-ai-source-contacts')) {
      paragraph(block.querySelector('.ai-scope').textContent);
      reportTable(block.querySelector('table'));
    } else if (block.matches('.ai-facts')) {
      table(['Metric', 'Value', 'Comparison'], Array.from(block.children, item => Array.from(item.children, field => field.textContent)));
    } else if (block.matches('.ai-chart')) {
      // Email clients commonly omit SVG charts. Keep the underlying values.
      table(['Period (UTC)', 'Accepted email'], series.map(row => [row.until ? `${row.day} – ${row.until}` : row.day, row.accepted]));
    } else if (block.matches('.analytics-ai-sources[open]')) {
      title(block.querySelector('summary').textContent);
      for (const line of block.querySelectorAll('p')) paragraph(line.textContent);
    }
  }
  const steps = recommendations.querySelectorAll('li');
  if (steps.length) {
    title(recommendations.querySelector('h3').textContent);
    const list = element('ul', 'margin:0;padding-left:22px');
    for (const step of steps) list.append(element('li', '', step.textContent));
    html.append(list);
    plain.push(Array.from(steps, step => '• ' + step.textContent).join('\n'));
  }
  return {html: html.outerHTML, text: plain.join('\n\n')};
}

export async function copyAnalyticsResponse(answer, recommendations, series) {
  const {html, text} = responseFormats(answer, recommendations, series);
  if (!navigator.clipboard?.write || typeof ClipboardItem !== 'function' || ClipboardItem.supports?.('text/html') === false) {
    await navigator.clipboard.writeText(text);
    return 'Copied as Text';
  }
  await navigator.clipboard.write([new ClipboardItem({
    'text/html': new Blob([html], {type: 'text/html'}),
    'text/plain': new Blob([text], {type: 'text/plain'}),
  })]);
  return 'Copied';
}
