(() => {
  'use strict';
  function inboxNotificationPermissionState(scope, permission = scope.Notification?.permission, attempted = false) {
    if (scope.isSecureContext === false) return {state:'insecure',label:'Secure Connection Required',disabled:true,message:'Open Inbox over HTTPS or localhost to use browser notifications.'};
    if (!scope.Notification || typeof scope.Notification.requestPermission !== 'function') return {state:'unsupported',label:'Browser Alerts Unavailable',disabled:true,message:'This browser does not support desktop notifications. Open Inbox in a supported browser to enable alerts.'};
    if (permission === 'granted') return {state:'granted',label:'Browser Alerts Allowed',disabled:true,message:'Browser permission is allowed. Turn on Browser notifications and save your preferences to receive alerts while Inbox is open.'};
    if (permission === 'denied') return {state:'denied',label:'Check Permission',disabled:false,message:'Notifications are blocked for this site. Allow notifications in your browser’s site settings, then click Check permission. If this browser has no notification settings, open Inbox in your regular browser.'};
    return {state:'default',label:'Allow Browser Alerts',disabled:false,message:attempted?'Permission was not granted. If no prompt appeared, open Inbox in your regular browser and try again.':'Browser permission has not been granted yet. Choose Allow browser alerts to request it.'};
  }
  async function requestInboxNotificationPermission(scope) {
    const state = inboxNotificationPermissionState(scope);
    // Browsers cannot prompt again after permission was blocked in site settings.
    if (state.state !== 'default') return state;
    try { return inboxNotificationPermissionState(scope,await scope.Notification.requestPermission(),true); }
    catch { return {...state,message:'This browser could not request notification permission. Check its site settings, or open Inbox in your regular browser and try again.'}; }
  }
  function inboxPaneWidth(requested, layoutWidth, sidebarWidth) {
    const min = 280, max = Math.max(min,Math.min(840,layoutWidth - sidebarWidth - 360));
    return {min,max,value:Math.round(Math.min(max,Math.max(min,requested)))};
  }
  if (typeof module !== 'undefined' && module.exports) module.exports = {inboxNotificationPermissionState,requestInboxNotificationPermission,inboxPaneWidth};
  if (typeof document === 'undefined') return;
  const node = document.getElementById('inbox-config');
  if (!node) return;
  const config = JSON.parse(node.textContent);
  const resumeReply = config.draftWorkspace && config.draft && location.hash === '#inbox-reply';
  const hiddenHistory = new URLSearchParams(location.search).get('hide_history');
  // Selection belongs to the current visit. Reloading returns to an unselected list.
  if ((config.thread && !config.draftWorkspace) || (config.draftWorkspace && config.draft)) {
    const landing = new URL(location.href);
    if (resumeReply) landing.hash = '';
    landing.searchParams.delete('thread'); landing.searchParams.delete('draft');
    landing.searchParams.delete('selection'); landing.searchParams.delete('before'); landing.searchParams.delete('message_page');
    landing.searchParams.delete('hide_history');
    if (config.draftWorkspace) landing.searchParams.set('panel','drafts');
    if (performance.getEntriesByType('navigation')[0]?.type === 'reload') {
      location.replace(landing.href); return;
    }
    history.replaceState(history.state,'',landing);
  }
  const templates = JSON.parse(document.getElementById('inbox-templates').textContent);
  document.body.classList.add('inbox-js');
  const divider = document.querySelector('[data-inbox-divider]');
  if (divider) {
    const layout = divider.closest('.inbox-layout'), list = divider.closest('.inbox-list'), sidebar = document.getElementById('inbox-sidebar');
    const widthKey = `moed:inbox:list-width:${document.body.dataset.audienceKey}`;
    // The synchronous layout initializer applied the preference before parsing the list.
    let preferred = parseFloat(document.body.style.getPropertyValue('--inbox-list-width')) || null, drag = null;
    const resize = (requested, persist = false) => {
      if (!window.matchMedia('(min-width:721px)').matches) return;
      const sidebarWidth = getComputedStyle(sidebar).position === 'fixed' ? 0 : sidebar.getBoundingClientRect().width;
      const width = inboxPaneWidth(requested,layout.clientWidth,sidebarWidth);
      layout.style.setProperty('--inbox-list-width',`${width.value}px`);
      divider.setAttribute('aria-valuemin',String(width.min)); divider.setAttribute('aria-valuemax',String(width.max));
      divider.setAttribute('aria-valuenow',String(width.value)); divider.setAttribute('aria-valuetext',`${width.value} pixels`);
      if (persist) { preferred = width.value; try { localStorage.setItem(widthKey,String(preferred)); } catch { /* This page keeps the chosen width. */ } }
    };
    const refreshWidth = () => {
      if (preferred === null) layout.style.removeProperty('--inbox-list-width');
      resize(preferred ?? list.getBoundingClientRect().width);
    };
    const resetWidth = () => {
      preferred = null;
      document.body.style.removeProperty('--inbox-list-width');
      try { localStorage.removeItem(widthKey); } catch { /* Optional preference storage. */ }
      refreshWidth();
    };
    divider.addEventListener('pointerdown',event => {
      if (event.button !== 0) return;
      event.preventDefault(); drag = {x:event.clientX,width:list.getBoundingClientRect().width};
      divider.setPointerCapture(event.pointerId); divider.focus(); document.body.classList.add('inbox-is-resizing');
    });
    divider.addEventListener('pointermove',event => { if (drag) resize(drag.width + event.clientX - drag.x); });
    const finishResize = event => {
      if (!drag) return; drag = null; document.body.classList.remove('inbox-is-resizing');
      resize(list.getBoundingClientRect().width,true);
      if (divider.hasPointerCapture(event.pointerId)) divider.releasePointerCapture(event.pointerId);
    };
    divider.addEventListener('pointerup',finishResize); divider.addEventListener('pointercancel',finishResize);
    divider.addEventListener('dblclick',resetWidth);
    divider.addEventListener('keydown',event => {
      if (!['ArrowLeft','ArrowRight','Home','End','Enter'].includes(event.key)) return;
      event.preventDefault();
      if (event.key === 'Enter') { resetWidth(); return; }
      const requested = event.key === 'Home' ? 280 : event.key === 'End' ? 840 : list.getBoundingClientRect().width + (event.key === 'ArrowRight' ? 1 : -1) * (event.shiftKey ? 40 : 16);
      resize(requested,true);
    });
    window.addEventListener('resize',refreshWidth); refreshWidth();
  }
  // The list and appended pages are already formatted by PHP. Match them
  // when an autosave changes a draft timestamp without a page load.
  const renderTime = time => {
    const date = new Date(time.dateTime);
    if (Number.isNaN(date.getTime())) return;
    time.querySelector('.inbox-date').textContent = window.DnrUserTime.dateKey(date);
    time.querySelector('.inbox-clock span').textContent = window.DnrUserTime.format(date,{hour:'numeric',minute:'2-digit',timeZoneName:'short'});
    time.title = window.DnrUserTime.format(date,{dateStyle:'full',timeStyle:'long'});
  };
  const threadList = document.querySelector('.inbox-thread-list[data-page]');
  const bulkForm = document.getElementById('inbox-thread-bulk');
  const selections = () => threadList.querySelectorAll('input[name="threads[]"]');
  function updateSelection() {
    if (!bulkForm) return;
    const boxes = selections();
    const chosen = [...boxes].filter(input => input.checked).length;
    const limit = Number(bulkForm.dataset.maxSelected);
    const selectAll = bulkForm.querySelector('[data-inbox-select-all]');
    selectAll.checked = chosen === boxes.length;
    selectAll.indeterminate = chosen > 0 && chosen < boxes.length;
    bulkForm.querySelector('[data-inbox-selected-count]').textContent = chosen > limit
      ? `${chosen} Selected · Select up to ${limit}` : `${chosen} Selected`;
    bulkForm.querySelectorAll('button[type="submit"]').forEach(button => { button.disabled = chosen === 0 || chosen > limit; });
  }
  if (bulkForm) {
    bulkForm.querySelector('[data-inbox-select-all]').addEventListener('change',event => {
      selections().forEach(input => { input.checked = event.target.checked; });
      updateSelection();
    });
    threadList.addEventListener('change',updateSelection);
    window.addEventListener('pageshow',updateSelection);
    updateSelection();
  }
  // Keep standard paging for keyboard/navigation and for Trash selections.
  // Scroll within the regular list by adjoining one window on either side.
  if (threadList && !['review','trash'].includes(threadList.dataset.folder)) {
    const pane = threadList.closest('.inbox-list');
    const restoreKey = 'inbox-visible:' + document.body.dataset.audienceKey;
    const rows = () => [...threadList.querySelectorAll('.inbox-thread-item')];
    const listRow = link => link.closest('.inbox-bulk-row') || link;
    const tag = (items, page) => items.forEach(row => { row.dataset.window = page; });
    tag(rows(), threadList.dataset.page);
    const selected = threadList.querySelector('.selected');
    // The click position belongs to the next visit to that conversation only.
    // Reloading the unselected Inbox must not replay an earlier selection.
    let last;
    try {
      last = JSON.parse(sessionStorage.getItem(restoreKey) || 'null');
      sessionStorage.removeItem(restoreKey);
    } catch (_) { /* Storage is optional. */ }
    if (selected && selected.dataset.thread === last?.thread && Number.isFinite(last.top)) {
      threadList.scrollTop += selected.getBoundingClientRect().top - threadList.getBoundingClientRect().top - last.top;
    } else if (selected) selected.scrollIntoView({block:'nearest'});
    threadList.addEventListener('click', event => {
      const link = event.target.closest('.inbox-thread-item');
      if (!link) return;
      const top = link.getBoundingClientRect().top - threadList.getBoundingClientRect().top;
      try { sessionStorage.setItem(restoreKey, JSON.stringify({thread:link.dataset.thread,top})); } catch (_) { /* Optional. */ }
    });
    let loading = false;
    let lastTop = threadList.scrollTop;
    threadList.addEventListener('scroll', async () => {
      const before = threadList.scrollTop < lastTop;
      lastTop = threadList.scrollTop;
      const distance = before ? lastTop : threadList.scrollHeight - threadList.clientHeight - lastTop;
      if (loading || distance > 80) return;
      const current = rows();
      const edge = before ? current[0] : current.at(-1);
      const page = Number(edge?.dataset.window) + (before ? -1 : 1);
      const pager = pane.querySelector('[data-mm-pagination]');
      if (!edge || !pager || page < 1 || page > Number(threadList.dataset.pages)) return;
      const url = new URL(edge.href);
      url.searchParams.delete('thread');
      url.searchParams.set('page', String(page));
      url.searchParams.set('inbox_edge', (before ? 'before:' : 'after:') + edge.dataset.edge);
      loading = true;
      try {
        const response = await fetch(url, {credentials:'same-origin',signal:AbortSignal.timeout(10000)});
        if (!response.ok || response.redirected) return;
        const doc = new DOMParser().parseFromString(await response.text(), 'text/html');
        const next = doc.querySelector('.inbox-thread-list[data-page]');
        const nextPager = doc.querySelector('.inbox-list [data-mm-pagination]');
        if (!next || !nextPager || Number(next.dataset.page)!==page) return;
        const existing = new Set(current.map(row => row.dataset.thread));
        const added = [...next.querySelectorAll('.inbox-thread-item')].filter(row => !existing.has(row.dataset.thread));
        if (!added.length) return;
        tag(added, page);
        const y = edge.getBoundingClientRect().top;
        added.forEach(row => {
          if (Number(row.dataset.thread)===config.thread) { row.classList.add('selected'); row.setAttribute('aria-current','page'); }
        });
        if (before) threadList.prepend(...added.map(listRow));
        else threadList.append(...added.map(listRow));
        // Keep the loaded pages contiguous while a selection spans them.
        const expired = current.filter(row => Math.abs(Number(row.dataset.window)-page)>=3).map(listRow);
        if (!bulkForm || !expired.some(row => row.querySelector('input:checked'))) {
          expired.filter(row => !row.contains(document.activeElement)).forEach(row => row.remove());
        }
        updateSelection();
        threadList.dataset.pages = next.dataset.pages;
        pager.replaceWith(nextPager);
        threadList.scrollTop += edge.getBoundingClientRect().top-y;
        lastTop = threadList.scrollTop;
      } catch (_) { /* The shared page controls still work during a failed prefetch. */ }
      finally { loading = false; }
    }, {passive:true});
  }
  const csrf = document.querySelector('input[name="csrf_token"]');
  const forwardSubmit = document.querySelector('[data-forward-submit]');
  if (forwardSubmit) {
    const form = forwardSubmit.form;
    const update = () => {
      const count = form.querySelectorAll('input[name="recipient_ids[]"]:checked').length;
      forwardSubmit.disabled = count < 1 || count > 25;
    };
    form.addEventListener('change', update);
    form.closest('dialog').addEventListener('close', () => { form.reset(); update(); });
    window.addEventListener('pageshow', update);
    update();
  }
  const taskDialog = document.getElementById('inbox-reply-task-dialog');
  taskDialog?.addEventListener('close', () => taskDialog.querySelector('form').reset());
  const status = document.getElementById('inbox-live-status');
  const announce = message => { status.hidden = false; status.textContent = message; };
  const dialog = document.getElementById('inbox-action-dialog');
  const linkField = document.getElementById('inbox-link-field');
  const linkInput = document.getElementById('inbox-link-url');
  const linkError = document.getElementById('inbox-link-error');
  function ask(title, message, {link = false, action = ''} = {}) {
    if (dialog.open) return Promise.resolve(null);
    dialog.classList.toggle('inbox-send-confirmation', action === 'inbox_send');
    dialog.classList.toggle('inbox-trash-purge-confirmation', action === 'inbox_thread_bulk_purge');
    dialog.classList.toggle('inbox-note-delete-confirmation', action === 'inbox_comment_delete');
    document.getElementById('inbox-action-title').textContent = title;
    document.getElementById('inbox-action-message').textContent = message;
    linkField.hidden = !link; linkInput.value = ''; linkError.hidden = true;
    linkInput.removeAttribute('aria-invalid'); dialog.returnValue = '';
    return new Promise(resolve => {
      dialog.addEventListener('close',() => resolve(dialog.returnValue === 'continue' ? (link ? linkInput.value.trim() : true) : null),{once:true});
      dialog.showModal();
      (link ? linkInput : dialog.querySelector('[data-inbox-dialog-cancel]')).focus();
    });
  }
  dialog.querySelector('[data-inbox-dialog-cancel]').addEventListener('click',() => dialog.close('cancel'));
  dialog.querySelector('form').addEventListener('submit',event => {
    if (!linkField.hidden && !/^(?:https?:\/\/|mailto:)[^\s<>"']+$/i.test(linkInput.value.trim())) {
      event.preventDefault(); linkError.hidden = false; linkInput.setAttribute('aria-invalid','true'); linkInput.focus();
    }
  });
  async function post(action, values = {}) {
    const data = values instanceof FormData ? values : new FormData();
    if (!(values instanceof FormData)) Object.entries(values).forEach(([k,v]) => data.set(k,String(v)));
    data.set('action',action); data.set('format','json');
    if (csrf) data.set(csrf.name,csrf.value);
    const response = await fetch(config.endpoint,{method:'POST',body:data,credentials:'same-origin',headers:{Accept:'application/json'}});
    const result = await response.json();
    if (!response.ok || result.error) throw new Error(result.error || 'The request could not be completed.');
    return result;
  }
  document.querySelectorAll('[data-inbox-rich]').forEach(root => {
    const editor = root.querySelector('[contenteditable]'); const input = root.querySelector('textarea');
    editor.addEventListener('input',() => { input.value = editor.innerHTML; });
    root.querySelectorAll('[data-format]').forEach(button => button.addEventListener('mousedown',event => event.preventDefault()));
    root.querySelectorAll('[data-format]').forEach(button => button.addEventListener('click',async () => {
      editor.focus(); let value = null;
      if (button.dataset.format === 'createLink') {
        const selection = window.getSelection();
        const range = selection.rangeCount ? selection.getRangeAt(0).cloneRange() : null;
        value = await ask('Add a Link','Enter the destination for the selected text.',{link:true}); if (!value) return;
        editor.focus(); if (range) { selection.removeAllRanges(); selection.addRange(range); }
      }
      document.execCommand(button.dataset.format,false,value); input.value = editor.innerHTML;
    }));
    root.closest('form').addEventListener('submit',() => { input.value = editor.innerHTML; });
  });
  const approvedForms = new WeakSet();
  document.querySelectorAll('form[data-confirm], #inbox-thread-bulk').forEach(form => form.addEventListener('submit',async event => {
    const submitter = event.submitter;
    const message = submitter?.dataset.confirm || form.dataset.confirm;
    if (!message) return;
    // Inbox owns these confirmations; avoid the shared Audience form handler.
    event.stopImmediatePropagation();
    if (approvedForms.has(form)) { approvedForms.delete(form); return; }
    event.preventDefault();
    if ((form.hasAttribute('data-admin-unlock-required') || submitter?.hasAttribute('data-admin-unlock-required')) && !await window.DnrAdminUnlock?.request()) return;
    const action = submitter?.name === 'action' ? submitter.value : form.elements.namedItem('action')?.value;
    if (await ask('Confirm Action',message,{action})) { approvedForms.add(form); form.requestSubmit(submitter || undefined); approvedForms.delete(form); }
  },true));
  const historyList = document.querySelector('.inbox-messages');
  const filterHistory = historyList && setupHistory(historyList);
  function focusComposer(form) {
    const composer = form.closest('.inbox-reply-composer, .inbox-internal-composer');
    if (composer?.hidden) filterHistory('');
    if (composer) composer.open = true;
    const editor = form.querySelector('.inbox-editor');
    editor.focus({preventScroll:true});
    // Mobile scrolls the page. Desktop scrolls just the reader below its sticky toolbar.
    const reader = form.closest('.inbox-main');
    const page = getComputedStyle(reader).overflowY === 'visible';
    const top = document.querySelector(page ? '.inbox-top' : '.inbox-conversation-heading').getBoundingClientRect().bottom;
    const bottom = page ? innerHeight : reader.getBoundingClientRect().bottom;
    const offset = Math.max(0, (bottom - top - editor.offsetHeight) / 2);
    (page ? window : reader).scrollBy({top:editor.getBoundingClientRect().top - top - offset,
      behavior:matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth'});
  }
  const compose = document.querySelector('[data-inbox-compose]');
  let dirty = false, saving = false, lastTyped = 0;
  if (compose) {
    document.querySelector('.inbox-jump-reply')?.addEventListener('click',event => {
      event.preventDefault();
      focusComposer(compose);
    });
    if (resumeReply) focusComposer(compose);
    const saveButton = compose.querySelector('[name="save"]');
    const draftValues = () => JSON.stringify([compose.querySelector('[name="from_name"]')?.value,
      compose.querySelector('[name="subject"]')?.value, compose.querySelector('[contenteditable]').innerHTML]);
    let savedDraft = draftValues();
    const updateDraft = () => saveButton?.toggleAttribute('data-unsaved-changes', draftValues() !== savedDraft);
    compose.addEventListener('input', updateDraft);
    compose.addEventListener('input',event => { if (event.target.matches('[data-inbox-template]')) return; dirty = true; lastTyped = Date.now(); });
    const save = async () => {
      if (saving) throw new Error('Wait for the current save to finish.'); saving = true;
      try {
        compose.querySelector('[name="body_html"]').value = compose.querySelector('[contenteditable]').innerHTML;
        const submitted = draftValues();
        const result = await post('inbox_draft_save',new FormData(compose));
        savedDraft = submitted;
        updateDraft();
        config.draft = Number(result.draft.id); config.draftVersion = Number(result.draft.version);
        compose.querySelector('[name="draft_id"]').value = config.draft; compose.querySelector('[name="version"]').value = config.draftVersion;
        document.querySelectorAll('form').forEach(form => { if (Number(form.querySelector('[name="draft_id"]')?.value) === config.draft) { const version = form.querySelector('[name="version"]'); if (version) version.value = config.draftVersion; } });
        const row = document.querySelector(`[data-inbox-draft-id="${config.draft}"]`);
        if (row) {
          row.querySelector('.inbox-thread-subject').textContent = result.draft.subject || '(No subject)';
          row.querySelector('p').textContent = compose.querySelector('[contenteditable]').innerText.trim().slice(0,140);
          const time = row.querySelector('time'); time.dateTime = result.draft.updated_at.replace(' ','T') + 'Z'; renderTime(time);
          row.parentElement.prepend(row);
        }
        const heading = document.querySelector('[data-inbox-draft-subject]'); if (heading) heading.textContent = result.draft.subject || '(No subject)';
        const edited = document.querySelector('.inbox-draft-heading time'); if (edited) { edited.dateTime = result.draft.updated_at.replace(' ','T') + 'Z'; renderTime(edited); }
        dirty = false; return result;
      } finally { saving = false; }
    };
    compose.addEventListener('submit',async event => { event.preventDefault(); const wasNew = !config.draft;
      try { const result = await save(); if (wasNew) location.assign(result.redirect); else announce('Draft saved.'); } catch(error) { announce(error.message); }
    });
    compose.querySelector('[data-inbox-send]').addEventListener('click',async event => {
      const button = event.currentTarget; button.disabled = true;
      if (!await ask('Send Message','Send this message to the displayed connection?',{action:'inbox_send'})) { button.disabled = false; return; }
      try { await save(); const result = await post('inbox_send',{draft_id:config.draft,version:config.draftVersion}); location.assign(result.redirect); }
      catch(error) { announce(error.message); button.disabled = false; }
    });
    let selectedTemplate = compose.querySelector('[data-inbox-template]').value;
    compose.querySelector('[data-inbox-template]').addEventListener('change',async event => {
      const select = event.currentTarget;
      const template = templates.find(t => String(t.id) === event.target.value); if (!template) { selectedTemplate = select.value; return; }
      if (dirty && !await ask('Replace Message','Replace the subject and body with this message template?')) { select.value = selectedTemplate; return; }
      selectedTemplate = select.value;
      compose.querySelector('[name="subject"]').value = template.subject;
      // Template HTML is sanitized by the same server allowlist on every save and read.
      compose.querySelector('[contenteditable]').innerHTML = template.body_html;
      compose.querySelector('[name="body_html"]').value = template.body_html; dirty = true; updateDraft();
    });
    window.addEventListener('beforeunload',event => { if (dirty) { event.preventDefault(); event.returnValue = ''; } });
  }
  const noteDialog = document.getElementById('inbox-note-editor');
  if (noteDialog) {
    const form = noteDialog.querySelector('form');
    const editor = form.querySelector('.inbox-editor');
    const error = form.querySelector('[role="alert"]');
    document.querySelectorAll('[data-inbox-comment-edit]').forEach(button => button.addEventListener('click', () => {
      const body = button.closest('.inbox-message-comment').querySelector('.inbox-message-html');
      form.elements.message_id.value = button.dataset.inboxCommentEdit;
      editor.replaceChildren(...body.cloneNode(true).childNodes);
      form.elements.body_html.value = editor.innerHTML;
      window.DnrFormReminders?.reset(form);
      error.hidden = true;
      editor.focus();
    }));
    editor.addEventListener('input', () => { lastTyped = Date.now(); error.hidden = true; });
    form.addEventListener('submit', event => {
      const input = form.elements.body_html;
      if (editor.textContent.trim() && input.value.length <= input.maxLength) return;
      event.preventDefault();
      error.textContent = editor.textContent.trim() ? 'Shorten the note or remove some formatting.' : 'Enter an internal note.';
      error.hidden = false;
      editor.focus();
    });
  }
  function setupHistory(history) {
    // A wrapping subject or toolbar changes how much of the reader the sticky heading covers.
    const heading = document.querySelector('.inbox-conversation-heading');
    if (heading) {
      const sizeMessageOffset = () => {
        if (getComputedStyle(heading).position === 'sticky') {
          history.style.setProperty('--inbox-message-offset', (heading.offsetHeight + 12) + 'px');
        } else history.style.removeProperty('--inbox-message-offset');
      };
      sizeMessageOffset();
      new ResizeObserver(sizeMessageOffset).observe(heading);
    }
    const cards = [...history.children];
    const layoutNotes = connectNoteReplies(history, cards);
    const switches = document.querySelectorAll('[data-inbox-hide]');
    const count = document.querySelector('[data-inbox-history-count]');
    const total = count.textContent;
    const pager = history.parentElement.querySelector('[data-mm-pagination]');
    const reply = document.querySelector('.inbox-reply-composer');
    const note = document.querySelector('.inbox-internal-composer');
    let hidden = '';
    function filter(kind) {
      hidden = kind;
      for (const control of switches) {
        control.setAttribute('aria-checked', String(control.dataset.inboxHide === kind));
      }
      let visible = 0;
      for (const card of cards) {
        card.hidden = kind === (card.classList.contains('inbox-message-comment') ? 'notes' : 'email');
        if (!card.hidden) visible++;
      }
      if (reply) reply.hidden = kind === 'email';
      note.hidden = kind === 'notes';
      layoutNotes?.();
      const label = kind === 'email' ? 'internal note' : 'email';
      count.textContent = kind
        ? `${visible || 'No'} ${label}${visible === 1 ? '' : 's'}${pager ? ' on this page' : ''}`
        : total;
      // Carry the view only to other pages of this conversation.
      if (pager) {
        for (const link of history.parentElement.querySelectorAll('[data-mm-pagination] a, .inbox-note-parent a[href*="message_page="]')) {
          const url = new URL(link.href);
          if (kind) url.searchParams.set('hide_history', kind);
          else url.searchParams.delete('hide_history');
          link.href = url.href;
        }
      }
    }
    pager?.querySelector('form')?.addEventListener('formdata', event => {
      if (hidden) event.formData.set('hide_history', hidden);
    });
    for (const control of switches) {
      const kind = control.dataset.inboxHide;
      control.addEventListener('click', () => {
        filter(hidden === kind ? '' : kind);
        history.closest('.inbox-main').scrollTo({top:0, behavior:'instant'});
      });
      if (hiddenHistory === kind) filter(kind);
    }
    return filter;
  }
  function connectNoteReplies(history, cards) {
    const links = [...history.querySelectorAll('.inbox-note-parent > a')];
    if (!links.length) return;
    const rows = new Map(cards.map((card, i) => [card.id, i + 1]));
    const threads = new Map();
    const hues = [176, 265, 24, 209, 333, 90, 47, 235];
    let nextColor = 0;
    // Walk oldest first so replies to replies inherit the original thread's color.
    for (const link of [...links].reverse()) {
      const parent = link.hash.slice(1);
      if (!threads.has(parent)) {
        threads.set(parent, {hue: hues[nextColor] ?? (nextColor * 137.508) % 360, members: []});
        nextColor++;
      }
      threads.set(link.closest('article').id, threads.get(parent));
    }

    // A shared parent needs one vertical line. Overlapping groups use separate tracks.
    const ends = [], connectors = [];
    for (const link of links) {
      const parent = link.hash.slice(1);
      const start = rows.get(link.closest('article').id), end = rows.get(parent);
      if (!end || end <= start) continue;
      let track = ends.indexOf(end);
      const branch = track !== -1;
      if (!branch) {
        track = ends.findIndex(row => row <= start);
        if (track === -1) track = ends.length;
        ends[track] = end;
      }
      const line = document.createElement('span');
      line.className = 'inbox-note-connector' + (branch ? ' is-branch' : '');
      line.setAttribute('aria-hidden', 'true');
      line.style.gridRow = start + ' / ' + end;
      connectors.push({line, start, end});
      line.style.setProperty('--track', track);
      const thread = threads.get(parent);
      line.style.setProperty('--thread-hue', thread.hue);
      thread.members.push(line);
      history.append(line);
    }
    history.style.setProperty('--note-tracks', ends.length);

    // Pin the hovered note while cards above it change height. At either end
    // of the scroll range, reserve only the space scrolling can't compensate.
    const reader = history.closest('.inbox-main');
    function compactBetween(note, between, on) {
      if (!between.length) return;
      const top = reader.scrollTop, offset = note.offsetTop;
      const bottom = reader.scrollHeight - reader.clientHeight - top;
      const height = history.offsetHeight;
      for (const card of between) card.classList.toggle('is-thread-collapsed', on && !card.hidden);
      if (on) {
        const above = offset - note.offsetTop;
        const below = height - history.offsetHeight - above;
        if (above > top) history.style.paddingTop = (above - top) + 'px';
        if (below > bottom) history.style.paddingBottom = (below - bottom) + 'px';
      } else {
        history.style.paddingTop = history.style.paddingBottom = '';
      }
      const target = top + note.offsetTop - offset;
      if (target !== reader.scrollTop) reader.scrollTo({top: target, behavior: 'instant'});
    }

    // Keep the note under the pointer unchanged so its relatives stand out.
    let jumpOrigin;
    for (const [index, note] of cards.entries()) {
      const thread = threads.get(note.id);
      if (!thread) continue;
      thread.first ??= index;
      thread.last = index;
      thread.members.push(note);
      note.style.setProperty('--thread-hue', thread.hue);
      let active = false;
      const highlight = on => {
        if (on === active) return;
        active = on;
        for (const member of thread.members) {
          if (member !== note) member.classList.toggle('is-thread-highlighted', on);
        }
        thread.between ??= cards.slice(thread.first + 1, thread.last).filter(card => threads.get(card.id) !== thread);
        compactBetween(note, thread.between, on);
      };
      // Restore the full layout before jumping to a parent or the composer.
      note.addEventListener('click', event => {
        if (!event.target.closest('.inbox-note-parent a, [data-inbox-comment-reply]')) return;
        jumpOrigin = {x: event.clientX, y: event.clientY};
        highlight(false);
      }, true);
      note.addEventListener('pointermove', event => {
        // WebKit can emit pointer moves during a scroll even with the mouse still.
        if (event.pointerType === 'touch' || (jumpOrigin?.x === event.clientX && jumpOrigin.y === event.clientY)) return;
        jumpOrigin = null;
        highlight(true);
      });
      note.addEventListener('pointerleave', event => {
        if (event.pointerType !== 'touch') highlight(false);
      });
    }
    // Hidden cards no longer occupy grid rows. Keep the same thread colors and tracks.
    return () => {
      let row = 0;
      const positions = cards.map(card => card.hidden ? 0 : ++row);
      for (const {line, start, end} of connectors) {
        line.hidden = !positions[start - 1];
        if (!line.hidden) line.style.gridRow = positions[start - 1] + ' / ' + positions[end - 1];
      }
    };
  }
  const noteForm = document.querySelector('.inbox-comment-form');
  if (noteForm) {
    const parentId = noteForm.querySelector('[name="parent_id"]');
    const parent = noteForm.querySelector('[data-inbox-comment-parent]');
    const cancel = noteForm.querySelector('[data-inbox-comment-cancel]');
    function clearNoteParent() {
      parentId.value = '0';
      parent.replaceChildren();
      parent.hidden = cancel.hidden = true;
    }
    noteForm.addEventListener('input',() => { lastTyped = Date.now(); });
    cancel.addEventListener('click', clearNoteParent);
    document.querySelector('[data-inbox-add-note]').addEventListener('click', () => {
      clearNoteParent();
      focusComposer(noteForm);
    });
    document.querySelectorAll('[data-inbox-comment-reply]').forEach(button => button.addEventListener('click',() => {
      const note = button.closest('.inbox-message-comment');
      const link = document.createElement('a');
      link.href = '#' + note.id;
      link.textContent = 'Re Internal Note';
      const time = note.querySelector('header time');
      if (time) link.append(' on ', time.cloneNode(true));
      parentId.value = button.dataset.inboxCommentReply;
      parent.replaceChildren(link);
      parent.hidden = cancel.hidden = false;
      focusComposer(noteForm);
    }));
  }
  document.querySelector('.inbox-mobile-nav').addEventListener('click',event => {
    const open = document.getElementById('inbox-sidebar').classList.toggle('is-open'); event.currentTarget.setAttribute('aria-expanded',String(open));
  });
  document.addEventListener('keydown',event => { if (event.key === 'Escape') { document.getElementById('inbox-sidebar').classList.remove('is-open'); document.querySelector('.inbox-mobile-nav').setAttribute('aria-expanded','false'); } });
  document.addEventListener('keydown',event => {
    if (event.key !== '/' || event.ctrlKey || event.metaKey || event.altKey || event.target.closest('input,textarea,select,[contenteditable="true"],dialog')) return;
    const search = document.getElementById('inbox-search'); if (!search || !search.checkVisibility()) return;
    event.preventDefault(); search.focus();
  });
  document.addEventListener('click',event => {
    document.querySelectorAll('.inbox-labels-picker[open],.inbox-sender-details[open]').forEach(details => { if (!details.contains(event.target)) details.open = false; });
  });
  let timer;
  const recipients = document.querySelector('[data-inbox-recipient-search]');
  recipients?.addEventListener('input',() => { clearTimeout(timer); const query = recipients.value;
    timer = setTimeout(async () => { try { const response = await fetch(`${config.endpoint}&inbox_api=recipients&q=${encodeURIComponent(query)}`); if (!response.ok) return; const result = await response.json(); if (recipients.value !== query) return;
      const list = document.querySelector('[data-inbox-recipients]'); list.replaceChildren(); result.items.forEach(person => { const item = document.createElement('li'), link = document.createElement('a'); link.href = `${config.endpoint}&panel=compose&contact=${person.id}`; link.textContent = `${person.first_name} ${person.last_name} <${person.email}>`; item.append(link); list.append(item); });
    } catch { announce('Recipient search is unavailable. Try the Search button.'); } },250);
  });
  const permissionButton = document.querySelector('[data-inbox-notification-permission]');
  const permissionStatus = document.querySelector('[data-inbox-permission-status]');
  const renderPermission = state => {
    if (!permissionButton || !permissionStatus) return;
    permissionStatus.hidden = false; permissionStatus.textContent = state.message; permissionStatus.dataset.state = state.state;
    permissionButton.textContent = state.label; permissionButton.disabled = state.disabled;
  };
  if (permissionButton) {
    renderPermission(inboxNotificationPermissionState(window));
    permissionButton.addEventListener('click',async () => {
      renderPermission({state:'pending',label:'Waiting for Browser…',disabled:true,message:'Respond to your browser’s notification prompt. If no prompt appears, open Inbox in your regular browser to allow notifications.'});
      const state = await requestInboxNotificationPermission(window); renderPermission(state);
      if (state.state === 'granted') {
        const checkbox = document.querySelector('.inbox-settings [name="browser_alerts"]'); if (checkbox) checkbox.checked = true;
      }
    });
    window.addEventListener('focus',() => renderPermission(inboxNotificationPermissionState(window)));
  }
  let newest = Math.max(0,...config.notifications.map(item => Number(item.id)));
  async function poll() {
    if (document.hidden) return;
    try {
      const pending = Array.from(document.querySelectorAll('[data-forward-state="pending"]')).slice(0,100);
      const threads = pending.map(marker => marker.dataset.forwardThread).join(',');
      const response = await fetch(`${config.endpoint}&inbox_api=notifications&after=${newest}${threads ? '&forward_threads='+threads : ''}`); if (!response.ok) return; const result = await response.json();
      for (const marker of result.forward_states ? pending : []) {
        const state = result.forward_states[marker.dataset.forwardThread];
        if (state === 'forwarded') {
          marker.dataset.forwardState = state;
          marker.title = 'Contains a Forwarded Email';
          marker.setAttribute('aria-label', marker.title);
        } else if (!state) marker.remove();
      }
      for (const item of [...result.items].reverse()) { newest = Math.max(newest,Number(item.id)); if (Number(item.thread_id) === config.thread) announce('New activity in this conversation. Refresh to view it.'); if (result.settings.browser_alerts && 'Notification' in window && Notification.permission === 'granted') { const notification = new Notification('MessageMonkey Inbox',{body:item.kind === 'comment' ? 'A team member added an internal comment.' : 'A new conversation message arrived.',tag:`message-monkey-inbox-${item.id}`}); notification.onclick = () => { window.focus(); location.assign(`${config.endpoint}&thread=${item.thread_id}`); notification.close(); }; } }
      if (config.thread && csrf) { const presence = await post('inbox_presence',{thread_id:config.thread,typing:Date.now() - lastTyped < 25000 ? 1 : 0}); const text = document.querySelector('[data-inbox-presence]'); if (text) text.textContent = presence.presence.map(p => `${p.name} ${p.is_typing ? 'is typing' : 'is viewing'}`).join(' · '); }
    } catch { /* Keep draft editing available during a temporary connection failure. */ }
  }
  if (config.thread && config.lastMessage && (!compose || compose.hasAttribute('data-inbox-inline')) && csrf) {
    post('inbox_read',{thread_id:config.thread,read:1,through:config.lastMessage,observed:config.observedRead}).then(() => {
      const selected = document.querySelector('.inbox-thread-item.selected'); selected?.classList.remove('unread'); selected?.querySelector('[aria-label="Unread"]')?.remove();
    }).catch(() => announce('Read status could not be updated.'));
  }
  setInterval(poll,20000); poll();
})();
