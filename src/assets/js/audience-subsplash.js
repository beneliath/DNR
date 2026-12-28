/* Live progress never replaces the settings form or sends credentials. */
(function () {
  'use strict';

  function createEstimator() {
    let key = '', samples = [], changedAt = 0, lastDone = null;
    return function estimate(progress, now = Date.now()) {
      const nextKey = `${progress.generation}:${progress.phase}:${progress.total}`;
      if (key !== nextKey || (lastDone !== null && progress.done < lastDone)) {
        key = nextKey; samples = []; lastDone = null;
      }
      if (!progress.downloading || progress.total === null) {
        samples = []; lastDone = null;
        if (progress.phase === 'queued') return 'Waiting for the download to start.';
        return progress.phase === 'publish' ? 'Finishing validation and saving.' : 'Waiting for the download total…';
      }
      if (progress.done !== lastDone) changedAt = now;
      lastDone = progress.done;
      samples.push({time: now, done: progress.done});
      samples = samples.filter(sample => now - sample.time <= 60000);
      if (progress.done >= progress.total) return 'Download complete; preparing the next step.';
      if (now - changedAt >= 30000) return 'Waiting for more records; the time estimate will update when downloading resumes.';
      const first = samples[0], elapsed = (now - first.time) / 1000, completed = progress.done - first.done;
      if (elapsed < 10 || completed <= 0) return 'Estimating time remaining…';
      const seconds = (progress.total - progress.done) * elapsed / completed;
      const duration = seconds < 60 ? 'less than a minute' : seconds < 3600 ? `${Math.ceil(seconds / 60)} minutes` : `${Math.ceil(seconds / 3600)} hours`;
      return `About ${duration} remaining in this step.`;
    };
  }

  if (typeof module !== 'undefined' && module.exports) module.exports = {createEstimator};
  if (typeof document === 'undefined') return;
  const root = document.querySelector('[data-subsplash-initial]');
  if (!root) return;
  const find = selector => root.querySelector(selector);
  const text = (selector, value) => { const node = find(selector); if (node && node.textContent !== value) node.textContent = value; };
  let state = JSON.parse(root.dataset.subsplashInitial), timer, request, stopped = false, issueKey = '';
  let estimate = createEstimator();
  let chartRevision = '';

  function createDonationChart() {
    const plot = find('.subsplash-donation-plot');
    const svg = plot.querySelector('svg'), cursor = plot.querySelector('input');
    const detail = find('[data-donations-detail]'), empty = find('[data-donations-empty]');
    const timeZone = window.DnrUserTime.timeZone;
    const date = new Intl.DateTimeFormat('en-US', {timeZone, month:'short', day:'numeric'});
    const fullDate = new Intl.DateTimeFormat('en-US', {timeZone, weekday:'short', month:'short', day:'numeric', year:'numeric'});
    const usd = new Intl.NumberFormat('en-US', {style:'currency', currency:'USD'});
    const axisUsd = new Intl.NumberFormat('en-US', {style:'currency', currency:'USD', minimumFractionDigits:0, maximumFractionDigits:2});
    // Both axes use the same grid. Round up to whole gifts or whole cents.
    function tickStep(peak, intervals) {
      const target = Math.max(1, peak / intervals);
      const magnitude = 10 ** Math.floor(Math.log10(target));
      const multiple = [1, 1.5, 2, 2.5, 3, 4, 5, 6, 8, 10].find(n => magnitude * n >= target);
      return Math.ceil(magnitude * multiple);
    }
    const label = value => {
      const span = document.createElement('span');
      span.textContent = value;
      return span;
    };
    function shape(tag, attributes) {
      const node = document.createElementNS(svg.namespaceURI, tag);
      for (const [key, value] of Object.entries(attributes)) node.setAttribute(key, value);
      return node;
    }
    const marker = shape('rect', {class:'interval-marker', width:10, height:100});
    let bins, days, cents, summary;
    function inspect(show) {
      const index = cursor.valueAsNumber;
      const count = bins[index];
      const value = fullDate.format(days[index] * 1000) + ' · ' +
        count.toLocaleString('en-US') + (count === 1 ? ' donation' : ' donations') +
        (index === bins.length - 1 ? ' so far' : '') + ' totaling ' + usd.format(cents[index] / 100);
      cursor.setAttribute('aria-valuetext', value);
      marker.setAttribute('x', index * 10);
      marker.toggleAttribute('hidden', !show);
      detail.textContent = show ? value : summary;
    }
    cursor.addEventListener('input', () => inspect(true));
    cursor.addEventListener('focus', () => inspect(true));
    cursor.addEventListener('blur', () => inspect(false));
    // Native slider thumbs shorten the track. Map the full plot width to the bars.
    function inspectPointer(event) {
      if (cursor.hidden) return;
      const bounds = plot.getBoundingClientRect();
      cursor.value = Math.floor((event.clientX - bounds.left) / bounds.width * bins.length);
      inspect(true);
    }
    plot.addEventListener('pointerdown', event => {
      if (cursor.hidden || event.button !== 0) return;
      event.preventDefault();
      cursor.focus({preventScroll:true});
      plot.setPointerCapture(event.pointerId);
      inspectPointer(event);
    });
    plot.addEventListener('pointermove', inspectPointer);
    plot.addEventListener('pointerleave', () => inspect(document.activeElement === cursor));

    return (data, managed) => {
      if (!data) return;
      const firstRender = !bins;
      ({bins, days, cents} = data);
      cursor.max = bins.length - 1;
      if (firstRender) cursor.value = cursor.max;
      const width = bins.length * 10;
      svg.setAttribute('viewBox', '0 0 ' + width + ' 100');
      const total = bins.reduce((sum, n) => sum + n, 0);
      text('[data-donations-total]', data.total_label);
      summary = 'Daily totals · Today through ' + window.DnrUserTime.format(data.until * 1000, {hour:'numeric', minute:'2-digit'});
      empty.hidden = total > 0;
      empty.textContent = managed === false ? 'Waiting for the first successful sync' : 'No synced donations in this period';
      cursor.hidden = !total;
      find('.subsplash-donation-legend').hidden = !total;
      const peak = Math.max(1, ...bins);
      const step = tickStep(peak, 4);
      const intervals = Math.ceil(peak / step);
      const amountStep = tickStep(Math.max(...cents), intervals);
      const ticks = Array.from({length: intervals + 1}, (_, i) => intervals - i);
      const y = tick => 100 * (1 - tick / intervals);
      find('.subsplash-donation-scale').replaceChildren(...ticks.map(n => label((n * step).toLocaleString('en-US'))));
      const amountScale = find('.amount-scale');
      amountScale.hidden = !total;
      amountScale.replaceChildren(...ticks.map(n => label(axisUsd.format(n * amountStep / 100))));
      find('.subsplash-donation-times').replaceChildren(...[0, 1, 2, 3, 4].map(tick => {
        const index = Math.round(tick * (days.length - 1) / 4);
        return label(date.format(days[index] * 1000));
      }));
      svg.replaceChildren(
        ...ticks.map(n => shape('line', {x1:0, x2:width, y1:y(n), y2:y(n)})),
        marker,
        ...bins.map((count, i) => {
          const height = count ? Math.max(1, 100 - y(count / step)) : 0;
          return shape('rect', {x:i * 10 + 1, y:100 - height, width:8, height, rx:1});
        })
      );
      if (total) {
        // Center each daily amount on its bar, including zero-gift days.
        const points = cents.map((value, i) => (i * 10 + 5) + ',' + y(value / amountStep)).join(' ');
        svg.append(shape('polyline', {class:'amount-halo', points}), shape('polyline', {class:'amount-line', points}));
      }
      inspect(total > 0 && (document.activeElement === cursor || plot.matches(':hover')));
      find('.subsplash-donation-chart').hidden = false;
      chartRevision = data.revision;
    };
  }
  function wireApiChart() {
    const plot = find('.subsplash-api-plot');
    if (!plot) return;
    const bins = plot.querySelectorAll('g[data-hour]');
    const cursor = plot.querySelector('input');
    const tip = plot.querySelector('.subsplash-api-tip');
    let active;
    function show() {
      const index = cursor.valueAsNumber;
      const bin = bins[index];
      if (bin === active) return;
      active?.classList.remove('is-active');
      active = bin;
      bin.classList.add('is-active');
      const {hour, count, issues} = bin.dataset;
      tip.querySelector('strong').textContent = hour;
      tip.querySelector('span').textContent = count;
      tip.querySelector('small').textContent = issues;
      cursor.setAttribute('aria-valuetext', [hour, count, issues].filter(Boolean).join(', '));
      tip.hidden = false;
    }
    function hide() {
      active?.classList.remove('is-active');
      active = null;
      tip.hidden = true;
    }
    function inspect(event) {
      const box = plot.getBoundingClientRect();
      cursor.value = Math.floor((event.clientX - box.left) * bins.length / box.width);
      show();
    }
    plot.addEventListener('pointerenter', inspect);
    plot.addEventListener('pointermove', inspect);
    plot.addEventListener('pointerdown', event => {
      if (event.button !== 0) return;
      event.preventDefault();
      inspect(event);
      cursor.focus({preventScroll:true});
    });
    plot.addEventListener('pointerleave', event => { if (event.pointerType !== 'touch') hide(); });
    plot.addEventListener('pointercancel', hide);
    cursor.addEventListener('input', show);
    cursor.addEventListener('focus', show);
    cursor.addEventListener('blur', hide);
    cursor.hidden = false;
    return hide;
  }
  // Compare the server markup before the slider and tooltip change the DOM.
  let apiMarkup = find('.subsplash-api')?.outerHTML;
  let hideApiTip = wireApiChart();
  document.addEventListener('keydown', event => { if (event.key === 'Escape') hideApiTip?.(); });
  const renderDonations = createDonationChart();
  if (!root.dataset.subsplashStatusUrl) {
    renderDonations(state.donations);
    return;
  }

  const syncButton = find('.subsplash-actions [value="subsplash_sync"]');
  const settingsVersion = find('#subsplash-settings-form [name="version"]');
  let submitting = false;

  function render(progress, connection, issues) {
    const completed = progress.phase === 'idle' && !progress.error && progress.completed_at
      && progress.completed_at !== state.completed_at;
    state = progress;
    renderDonations(progress.donations, progress.managed);
    syncButton.disabled = !progress.enabled || progress.active;
    text('[data-subsplash-activity]', completed ? 'Sync complete' : progress.activity);
    find('.subsplash-download-spinner').hidden = !progress.active;
    find('.subsplash-progress').hidden = !progress.active || progress.phase === 'test';
    text('[data-subsplash-step]', progress.step);
    const bar = find('.subsplash-progress progress');
    bar.hidden = !progress.downloading && progress.phase !== 'queued';
    if (progress.total === null) bar.removeAttribute('value');
    else { bar.max = Math.max(1, progress.total); bar.value = Math.min(progress.done, progress.total); }
    const count = progress.done.toLocaleString('en-US');
    const percent = progress.total > 0 ? ` · ${Math.min(100, Math.floor(progress.done / progress.total * 100))}%` : '';
    text('[data-subsplash-count]', progress.downloading ? (progress.total === null ? `${count} downloaded` : `${count} of ${progress.total.toLocaleString('en-US')}${percent}`) : '');
    text('[data-subsplash-eta]', estimate(progress));
    text('[data-subsplash-verified]', progress.verified_at);
    text('[data-subsplash-success]', progress.last_success);
    text('[data-subsplash-next]', progress.next_run);
    text('[data-subsplash-error]', progress.error);
    find('[data-subsplash-error]').hidden = !progress.error;
    text('.subsplash-counts', progress.counts);
    find('.subsplash-counts').hidden = !progress.counts;
    text('[data-subsplash-skipped-count]', `(${progress.skipped.toLocaleString('en-US')})`);
    text('.subsplash-status-pill', progress.schedule);
    find('.subsplash-status-pill').classList.toggle('enabled', progress.enabled);
    if (progress.managed && find('.subsplash-safeguards')) find('.subsplash-safeguards').hidden = true;
    if (connection) {
      const result = find('#subsplash-connection-result');
      result.classList.toggle('success', connection[0] === 'success');
      result.classList.toggle('error', connection[0] === 'error');
      text('#subsplash-connection-result strong', connection[1]);
      text('#subsplash-connection-result p', connection[2]);
    }
    if (issues && JSON.stringify(issues) !== issueKey) {
      issueKey = JSON.stringify(issues);
      const body = find('.subsplash-issues tbody');
      body.replaceChildren(...issues.map(issue => {
        const row = document.createElement('tr');
        for (const value of [issue.remote_id, issue.reason]) {
          const cell = document.createElement('td'); cell.textContent = value; row.append(cell);
        }
        return row;
      }));
      find('.subsplash-issues').hidden = issues.length === 0;
    }
  }

  function schedule(delay) {
    clearTimeout(timer);
    if (!stopped && !document.hidden && delay > 0) timer = setTimeout(poll, delay);
  }
  async function poll(force = false, submission = null) {
    if (submitting || document.hidden || stopped || (request && !submission)) return;
    clearTimeout(timer);
    if (submission) {
      // Supersede an idle poll so it cannot overwrite the new job's progress.
      request?.abort();
      submitting = true;
      syncButton.disabled = true;
      text('[data-subsplash-activity]', 'Starting sync');
      find('.subsplash-download-spinner').hidden = false;
      find('[data-subsplash-live-note]').hidden = true;
      find('[data-subsplash-error]').hidden = true;
    }
    const controller = new AbortController(); request = controller;
    const timeout = setTimeout(() => controller.abort(), 15000);
    let delay = state.poll_ms;
    try {
      const url = new URL(root.dataset.subsplashStatusUrl, location.href);
      if (!force && chartRevision) url.searchParams.set('chart', chartRevision);
      const response = await fetch(url, {
        method:submission ? 'POST' : 'GET', body:submission,
        credentials:'same-origin', cache:'no-store', signal:controller.signal, headers:{Accept:'application/json'}
      });
      if (request !== controller) return;
      if (response.status === 401 || response.status === 403 || response.redirected) stopped = true;
      if (stopped || !response.headers.get('content-type')?.includes('application/json')) throw new Error('Status unavailable');
      const data = await response.json();
      if (request !== controller) return;
      if (!response.ok) {
        if (!submission || !data.error) throw new Error('Status unavailable');
        render(state);
        text('[data-subsplash-error]', data.error);
        find('[data-subsplash-error]').hidden = false;
        return;
      }
      // Advance only our own queue write. A concurrent settings edit must still fail the version check.
      if (submission && data.queued_version === Number(settingsVersion.value) + 1) {
        settingsVersion.value = data.queued_version;
      }
      render(data.progress, data.connection, data.issues);
      if (data.monitor) {
        const fragment = new DOMParser().parseFromString(data.monitor, 'text/html');
        for (const selector of ['.subsplash-api', '.mm-pagination']) {
          const current = find(selector);
          const updated = fragment.querySelector(selector);
          if (!updated || !current || current.contains(document.activeElement)) continue;
          if (selector === '.subsplash-api') {
            if (current.querySelector('.subsplash-api-tip:not([hidden])') || updated.outerHTML === apiMarkup) continue;
            apiMarkup = updated.outerHTML;
            current.replaceWith(updated);
            hideApiTip = wireApiChart();
          } else if (!current.isEqualNode(updated)) current.replaceWith(updated);
        }
        find('.subsplash-issues').hidden = !data.show_issues;
      }
      find('[data-subsplash-live-note]').hidden = true;
      delay = state.poll_ms;
    } catch {
      if (request !== controller) return;
      if (submission) render(state);
      if (!document.hidden) {
        text('[data-subsplash-live-note]', stopped ? 'Live updates stopped. Refresh the page to sign in again.'
          : submission ? 'Could not confirm the sync request. Checking its status automatically.'
          : 'Live status is temporarily unavailable. Retrying shortly. The background sync is unaffected.');
        find('[data-subsplash-live-note]').hidden = false;
        text('[data-subsplash-eta]', 'Time estimate unavailable until live updates resume.');
      }
      estimate = createEstimator();
      // Retry status reads only. A lost POST response may already have queued the job.
      delay = submission || state.active ? 3000 : 30000;
    } finally {
      clearTimeout(timeout);
      if (request === controller) {
        submitting = false;
        request = null;
        schedule(delay);
      }
    }
  }
  render(state);
  schedule(state.poll_ms);
  syncButton.form.addEventListener('submit', event => {
    if (event.submitter !== syncButton || event.defaultPrevented || stopped || document.hidden) return;
    event.preventDefault();
    if (syncButton.disabled || submitting) return;
    const body = new FormData(syncButton.form);
    body.set('action', syncButton.value);
    poll(false, body);
  });
  document.addEventListener('visibilitychange', () => {
    clearTimeout(timer); estimate = createEstimator();
    if (document.hidden) {
      if (!submitting) request?.abort();
    } else schedule(state.poll_ms ? 1 : 0);
  });
  window.addEventListener('pagehide', () => { stopped = true; clearTimeout(timer); request?.abort(); });
  window.addEventListener('pageshow', event => { if (event.persisted) { stopped = false; schedule(1); } });
  find('.subsplash-actions a').addEventListener('click', event => {
    if (event.button || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || stopped) return;
    event.preventDefault(); poll(true);
  });
})();
