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
  const root = document.querySelector('[data-subsplash-status-url]');
  if (!root) return;
  const find = selector => root.querySelector(selector);
  const text = (selector, value) => { const node = find(selector); if (node && node.textContent !== value) node.textContent = value; };
  let state = JSON.parse(root.dataset.subsplashInitial), timer, request, stopped = false, issueKey = '';
  let estimate = createEstimator();

  function render(progress, connection, issues) {
    state = progress;
    text('[data-subsplash-activity]', progress.activity);
    find('.subsplash-download-spinner').hidden = !progress.downloading;
    find('.subsplash-progress').hidden = !progress.active || progress.phase === 'test';
    text('[data-subsplash-step]', progress.step);
    const bar = find('.subsplash-progress progress');
    bar.hidden = !progress.downloading;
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
  async function poll() {
    if (request || document.hidden || stopped) return;
    clearTimeout(timer);
    const controller = new AbortController(); request = controller;
    const timeout = setTimeout(() => controller.abort(), 15000);
    let delay = state.poll_ms;
    try {
      const response = await fetch(root.dataset.subsplashStatusUrl, {credentials:'same-origin', cache:'no-store', signal:controller.signal, headers:{Accept:'application/json'}});
      if (response.status === 401 || response.status === 403 || response.redirected) stopped = true;
      if (!response.ok || !response.headers.get('content-type')?.includes('application/json')) throw new Error('Status unavailable');
      const data = await response.json();
      render(data.progress, data.connection, data.issues);
      find('[data-subsplash-live-note]').hidden = true;
      delay = state.poll_ms;
    } catch {
      if (!document.hidden) {
        text('[data-subsplash-live-note]', stopped ? 'Live updates stopped. Refresh the page to sign in again.' : 'Live status is temporarily unavailable. Retrying shortly; the background sync is unaffected.');
        find('[data-subsplash-live-note]').hidden = false;
        text('[data-subsplash-eta]', 'Time estimate unavailable until live updates resume.');
      }
      estimate = createEstimator();
      delay = 30000;
    } finally {
      clearTimeout(timeout); request = null; schedule(delay);
    }
  }
  render(state);
  schedule(state.poll_ms);
  document.addEventListener('visibilitychange', () => {
    clearTimeout(timer); estimate = createEstimator();
    if (document.hidden) request?.abort(); else schedule(state.poll_ms ? 1 : 0);
  });
  window.addEventListener('pagehide', () => { stopped = true; clearTimeout(timer); request?.abort(); });
  window.addEventListener('pageshow', event => { if (event.persisted) { stopped = false; schedule(1); } });
  find('.subsplash-actions a').addEventListener('click', event => {
    if (event.button || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || stopped) return;
    event.preventDefault(); poll();
  });
})();
