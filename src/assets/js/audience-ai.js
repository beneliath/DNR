import { audiencePageSizes, renderAudiencePagination } from './audience-pagination.mjs';
import { copyAnalyticsResponse } from './audience-ai-clipboard.mjs';
(() => {
  'use strict';
  const configNode = document.getElementById('audience-ai-config');
  const root = document.querySelector('[data-ai-root]');
  if (!configNode || !root) return;
  const config = JSON.parse(configNode.textContent);
  const find = selector => root.querySelector(selector);
  const form = find('[data-ai-form]');
  const status = find('[data-ai-status]');
  const output = find('[data-ai-result]');
  const chat = config.mode === 'analytics' && root.hasAttribute('data-ai-chat');
  const transcript = chat ? find('[data-ai-chat-transcript]') : null;
  const shownQuestions = new Set(), shownAnswers = new Set(), questionTexts = new Map();
  const resetHistoryButton = document.querySelector('[data-ai-history-reset]');
  const historyConfirmation = document.querySelector('[data-ai-history-confirm]');
  const historyResetKey = `moed-audience-ai-history-reset-${config.key}-${config.mode}`;
  const historyHiddenKey = `${historyResetKey}-hidden`;
  let historyItems = [], historyCutoff = '';
  let canRemoveHistory = false, historyChangePending = false;
  let hiddenRequests = new Set();
  try { historyCutoff = localStorage.getItem(historyResetKey) || ''; } catch { /* The list still works without storage. */ }
  try { const saved=JSON.parse(localStorage.getItem(historyHiddenKey)||'[]');if(Array.isArray(saved))hiddenRequests=new Set(saved.filter(id=>typeof id==='string')); } catch { /* Removing an entry still works for the current page. */ }
  const storageKey = `moed-audience-ai-${config.key}`;
  const maxWaitMs = config.mode === 'analytics' ? 100000 : 30000;
  let active = '', completed = '', previous = '', displayedRequest = '', generation = 0, target = null, busy = false;
  const node = (tag, text, className) => { const element = document.createElement(tag); if (text !== undefined) element.textContent = text; if (className) element.className = className; return element; };
  const announce = text => { status.textContent = text; };
  function copyIcon() {
    const namespace = 'http://www.w3.org/2000/svg', icon = document.createElementNS(namespace, 'svg');
    const sheet = document.createElementNS(namespace, 'rect'), back = document.createElementNS(namespace, 'path');
    icon.setAttribute('viewBox', '0 0 24 24'); icon.setAttribute('aria-hidden', 'true');
    sheet.setAttribute('x', '8'); sheet.setAttribute('y', '7'); sheet.setAttribute('width', '12'); sheet.setAttribute('height', '14'); sheet.setAttribute('rx', '2');
    back.setAttribute('d', 'M16 7V5a2 2 0 0 0-2-2H6a2 2 0 0 0-2 2v10a2 2 0 0 0 2 2h2');
    icon.append(back, sheet);
    return icon;
  }
  function copyPromptButton(text, className) {
    const copy = node('button', undefined, className); copy.type = 'button';
    copy.setAttribute('aria-label', `Copy Prompt: ${text}`); copy.dataset.tooltip = 'Copy Prompt';
    copy.append(copyIcon());
    copy.addEventListener('click', async () => {
      try {
        await navigator.clipboard.writeText(text);
        copy.setAttribute('aria-label', 'Prompt Copied'); copy.dataset.tooltip = 'Copied'; announce('Prompt Copied');
        setTimeout(() => { copy.setAttribute('aria-label', `Copy Prompt: ${text}`); copy.dataset.tooltip = 'Copy Prompt'; }, 2000);
      } catch { announce('The prompt could not be copied. Select its text and copy it with your keyboard'); }
    });
    return copy;
  }
  function responseHeading(title, box, recommendations, series) {
    const heading = node('div', undefined, 'analytics-ai-response-heading');
    const copy = node('button', undefined, 'analytics-ai-copy-response');
    const label = node('span', 'Copy as HTML');
    label.setAttribute('aria-live', 'polite');
    copy.type = 'button';
    copy.append(copyIcon(), label);
    let reset;
    copy.addEventListener('click', async () => {
      clearTimeout(reset);
      try {
        label.textContent = await copyAnalyticsResponse(box, recommendations, series);
      } catch {
        label.textContent = 'Copy Failed';
        announce('Could not copy this response. Check clipboard access or select the text and copy it with your keyboard');
      }
      reset = setTimeout(() => { label.textContent = 'Copy as HTML'; }, 2400);
    });
    heading.append(node('h3', title), copy);
    return heading;
  }
  const clearPending = () => { try { sessionStorage.removeItem(storageKey); } catch { /* Recovery is optional. */ } };
  function scrollWithinWorkspace(element) {
    const pane = find(chat ? '.analytics-ai-conversation' : '.writing-ai-content');
    if (!pane || !element) return;
    // Mobile uses a single document flow with a collapsible history section.
    if (root.hasAttribute('data-mm-assistant')) { element.scrollIntoView({block:'start'}); return; }
    // scrollIntoView also scrolls ancestor containers and the whole document,
    // which can move the history out of sight when reopening a saved request.
    pane.scrollTop += element.getBoundingClientRect().top - pane.getBoundingClientRect().top;
  }
  function resetChat(focusPrompt = true) {
    if (!chat) return;
    transcript.replaceChildren(); transcript.hidden = true; shownQuestions.clear(); shownAnswers.clear(); questionTexts.clear();
    displayedRequest='';renderHistory();
    find('[data-ai-welcome]').hidden = false; find('[data-ai-chat-suggestions]').hidden = false;
    form.elements.prompt.value = '';
    form.elements.prompt.dispatchEvent(new Event('input'));
    if (focusPrompt) form.elements.prompt.focus();
  }
  function question(text, uuid, reveal = true) {
    if (!chat || shownQuestions.has(uuid)) return;
    displayedRequest=uuid;renderHistory();
    shownQuestions.add(uuid); questionTexts.set(uuid,text); transcript.hidden = false;
    find('[data-ai-welcome]').hidden = true; find('[data-ai-chat-suggestions]').hidden = true;
    const message = node('article', undefined, 'analytics-ai-message analytics-ai-question-message');
    message.append(node('h2', 'You', 'sr-only'), node('p', text), copyPromptButton(text, 'ai-copy-prompt analytics-ai-copy-prompt')); transcript.append(message);
    if (reveal) message.scrollIntoView({block:'nearest'});
    // Adding the question changes transcript height after setBusy() revealed the
    // indicator. Keep the working dots visible at their new position.
    if (busy && reveal) find('[data-ai-thinking]')?.scrollIntoView({block:'nearest'});
  }
  function failure(message, uuid, prompt = '', reason = '', reveal = true) {
    announce(message);
    if (!chat) { writingActions(true); if (reveal) status.scrollIntoView({block:'nearest'}); else scrollWithinWorkspace(status); return; }
    if (shownAnswers.has(uuid)) return;
    question(prompt || questionTexts.get(uuid) || 'Saved Request', uuid, reveal);
    shownAnswers.add(uuid);
    const answer=node('article',undefined,'analytics-ai-message analytics-ai-answer analytics-ai-error');
    answer.append(node('h3',reason === 'cancelled' ? 'Request stopped' : 'The request could not be completed'),node('p',message));
    const retry=node('button','Retry');retry.type='button';
    retry.addEventListener('click',()=>{if(busy)return;form.elements.prompt.value=questionTexts.get(uuid)||prompt;form.requestSubmit();});
    answer.append(retry);transcript.append(answer);if(reveal)answer.scrollIntoView({block:'nearest'});else scrollWithinWorkspace(answer);status.classList.add('sr-only');
  }
  function updateScope(changes) {
    if (!chat) return;
    const next = {...config.window, ...changes};
    if (next.dataset === 'email') next.source = '';
    else if (next.dataset !== 'giving') Object.assign(next, {bots:'filtered', channel:'all', messages_mode:'all', messages:[], segment:0});
    if (JSON.stringify(next) !== JSON.stringify(config.window)) previous = '';
    config.window = next;
    find('[data-ai-chat-scope]').textContent = `${next.start} to ${next.end} ${next.timezone || 'UTC'} · ${next.dataset}`;
  }
  function writingActions(visible) {
    if (config.mode !== 'content') return;
    for (const selector of ['[data-ai-generate]', '[data-ai-checks]']) {
      const button = find(selector); if (button) button.hidden = !visible;
    }
  }
  const syncGenerate = () => {
    find('[data-ai-generate]').disabled = busy || !config.enabled || (chat && !form.elements.prompt.value.trim());
  };
  const setBusy = (value, reveal = true) => {
    busy = value;
    if (value) writingActions(true);
    syncGenerate();
    find('[data-ai-stop]').hidden = !value;
    const thinking = find('[data-ai-thinking]');
    if (thinking) {
      thinking.hidden = !value;
      if (value && reveal) thinking.scrollIntoView({block:'nearest'});
      else if (value) scrollWithinWorkspace(thinking);
    }
    if (chat) status.classList.toggle('sr-only', value);
    root.setAttribute('aria-busy', String(value));
  };
  async function api(values, query = '') {
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), 7000);
    try {
      const response = await fetch(config.endpoint + query, values ? {method:'POST',credentials:'same-origin',signal:controller.signal,headers:{'Content-Type':'application/json','X-CSRF-Token':form.querySelector('[name=csrf_token]').value},body:JSON.stringify(values)} : {credentials:'same-origin',signal:controller.signal});
      const result = await response.json();
      if (!response.ok || result.error) throw new Error(result.error || 'The assistant request could not be completed');
      return result;
    } finally { clearTimeout(timer); }
  }
  function checks(result, reveal = true) {
    const box = find('[data-ai-check-result]'); box.replaceChildren(); box.hidden = false;
    box.append(node('h3','Content Checks'));
    const list = node('dl',undefined,'ai-facts');
    result.facts.forEach(fact => { const item = node('div'); item.append(node('dt',fact.label),node('dd',String(fact.value)),node('small',fact.note)); list.append(item); });
    box.append(list);
    result.findings.forEach(text => box.append(node('p',text)));
    box.append(node('p',result.note,'ai-disclosure'));
    if (reveal) box.scrollIntoView({block:'start'});
  }
  function chart(evidence, box) {
    const series = evidence.series;
    if (evidence.window.dataset && evidence.window.dataset !== 'email') return;
    if (!series.length) return;
    if (!series.some(row => row.accepted)) { box.append(node('p','No accepted email in this report scope')); return; }
    const namespace = 'http://www.w3.org/2000/svg';
    const svg = document.createElementNS(namespace,'svg'); svg.setAttribute('viewBox','0 0 640 160'); svg.setAttribute('role','img'); svg.setAttribute('aria-label',`Accepted Email by Period from ${evidence.window.start} to ${evidence.window.end} UTC`);
    const max = Math.max(...series.map(row => row.accepted),1); const width = 640 / series.length;
    series.forEach((row,index) => { const bar = document.createElementNS(namespace,'rect'); const height = row.accepted/max*140; bar.setAttribute('x',String(index*width)); bar.setAttribute('y',String(150-height)); bar.setAttribute('width',String(Math.max(.5,width-1))); bar.setAttribute('height',String(height)); const title = document.createElementNS(namespace,'title'); title.textContent = `${row.day}${row.until ? ` – ${row.until}` : ''} UTC: ${row.accepted} accepted messages`; bar.append(title); svg.append(bar); });
    const figure = node('figure',undefined,'ai-chart'); figure.append(svg,node('figcaption','Accepted email by period · UTC · application-calculated')); box.append(figure);
  }
  function sourceContactsPanel(uuid, factId) {
    const panel=node('section',undefined,'analytics-ai-source-contacts');panel.id=`ai-source-contacts-${uuid}-${factId}`;panel.hidden=true;
    panel.setAttribute('aria-label','Matching Connections');
    const caption=node('caption','Matching Connections'),table=node('table'),head=node('thead'),body=node('tbody');
    table.append(caption,head,body);
    const scroll=node('div',undefined,'analytics-ai-table-scroll');scroll.append(table);
    const notice=node('p','These are current matching connections. The saved count may have changed.','ai-scope');
    const status=node('p','');status.setAttribute('role','status');
    const more=node('button','Load More Connections');more.type='button';more.hidden=true;
    panel.append(node('h4','Matching Connections'),notice,scroll,status,more);
    let nextOffset=0,shown=0,total=0,loading=false,loaded=false;
    const load=async()=>{
      if(loading||nextOffset===null)return;loading=true;more.disabled=true;status.textContent='Loading matching connections…';
      try{
        const response=await api(null,`?action=contacts&request_id=${encodeURIComponent(uuid)}&table_id=${encodeURIComponent(factId)}&offset=${nextOffset}&per_page=100`);
        const result=response.table;if(result?.id!==factId||!Array.isArray(result.columns)||!Array.isArray(result.rows))throw new Error('Matching connections could not be loaded.');
        if(shown===0){const row=node('tr');result.columns.forEach(column=>{const cell=node('th',column.label);cell.setAttribute('scope','col');row.append(cell);});head.replaceChildren(row);}
        result.rows.forEach(saved=>{const row=node('tr');result.columns.forEach(column=>row.append(node('td',String(saved[column.key]??''))));body.append(row);});
        shown+=result.rows.length;total=result.total;nextOffset=result.next_offset;loaded=true;caption.textContent=`Matching Connections · Showing ${shown} of ${total}`;
        more.hidden=nextOffset===null;status.textContent=shown?'':'No matching connections remain.';
      }catch(error){status.textContent=error.message;}
      finally{loading=false;more.disabled=false;}
    };
    more.addEventListener('click',load);
    return {panel,open:()=>{panel.hidden=false;panel.scrollIntoView({block:'nearest'});if(!loaded&&!loading)load();}};
  }
  function render(reply, uuid, prompt = '', reveal = true) {
    if (reply?.purpose !== 'audience-ai' || reply.reason) { output.hidden = true; failure(reply?.purpose === 'audience-ai' ? reply.message : 'The AI service did not return a usable answer. Please try again.',uuid,prompt,reply?.purpose === 'audience-ai' ? reply.reason : '',reveal); return; }
    if (reply.mode !== config.mode) { announce('This request belongs to the other assistant. Open it from the matching tab'); return; }
    if (chat && shownAnswers.has(uuid)) return;
    completed = uuid; previous = uuid; output.hidden = chat;
    announce(config.mode === 'analytics' ? '' : 'Suggestion ready for your review');
    const recommendations = chat ? node('section') : find('[data-ai-recommendations]'); recommendations.replaceChildren();
    if (reply.recommendations.length) { recommendations.append(node('h3','Suggested Next Steps')); const list = node('ul'); reply.recommendations.forEach(text => list.append(node('li',text))); recommendations.append(list); }
    if (reply.mode === 'analytics') {
      question(prompt || form.elements.prompt.value || 'Saved analytics request', uuid, reveal);
      const box = chat ? node('article', undefined, 'analytics-ai-message analytics-ai-answer') : find('[data-ai-analysis]'); box.hidden = false; box.replaceChildren();
      const title = reply.interpretation === 'information' ? 'Analytics AI' : reply.interpretation === 'clarification' ? 'A quick clarification' : reply.interpretation === 'calculated' ? 'Report Results' : reply.interpretation === 'data-only' ? 'Query results' : 'AI Interpretation';
      box.append(responseHeading(title, box, recommendations, reply.evidence?.series));
      if (reply.summary) box.append(node('p',reply.summary));
      if (reply.interpretation === 'information') {
        if (chat) { shownAnswers.add(uuid); transcript.append(box); if(reveal)box.scrollIntoView({block:'start'});else scrollWithinWorkspace(box); }
        return;
      }
      const evidence = reply.evidence;
      const cited = new Set(reply.observations.flatMap(item=>item.evidence_ids || [item.evidence_id]));
      box.append(node('p',evidence.scope_description || `Source report (${evidence.window.dataset || 'email'}): ${evidence.window.start} to ${evidence.window.end} UTC · ${evidence.window.bots==='filtered'?'Known Bots Excluded':'All Observed Activity'} · Comparison: ${evidence.window.compare}`,'ai-scope'));
      if(Object.keys(config.window).some(key=>JSON.stringify(config.window[key])!==JSON.stringify(evidence.window[key]))){previous='';announce('Saved analysis opened for its original report scope. Your next question will use the current report filters');}
      if (evidence.includes_samples) box.append(node('p','Local sample data included. These observations include fictional test activity','audience-notice'));
      chart(evidence,box);
      for (const result of evidence.tables || []) {
        const scroll=node('div',undefined,'analytics-ai-table-scroll'),table=node('table'),caption=node('caption');scroll.id=`ai-evidence-${uuid}-${result.id}`;
        if(result.columns.some(column=>column.key==='gifts')) table.classList.add('analytics-ai-giving-table');
        let loaded=result.rows.length;
        const updateCaption=total=>{caption.textContent=Number.isInteger(total)?`${result.title} · Showing ${loaded} of ${total}`:result.title;};updateCaption(result.total);table.append(caption);
        const header=node('tr');result.columns.forEach(column=>{const cell=node('th',column.label);cell.setAttribute('scope','col');header.append(cell);});const head=node('thead');head.append(header);table.append(head);
        const body=node('tbody');const appendRows=rows=>rows.forEach(row=>{const line=node('tr');result.columns.forEach(column=>line.append(node('td',String(row[column.key]??''))));body.append(line);});appendRows(result.rows);table.append(body);scroll.append(table);box.append(scroll);
        if (/^query_[0-9]+_contacts$/.test(result.id) && Number.isInteger(result.total)) {
          table.dataset.mmPaginatedTable='';
          const pages=node('div'),notice=node('p','','ai-scope');notice.setAttribute('role','status');box.append(pages,notice);
          let currentPage=1,pageSize=audiencePageSizes.find(size=>size>=loaded)||100,total=result.total;
          const load=async next=>{
            pages.querySelectorAll('button,select').forEach(control=>control.disabled=true);notice.textContent='Loading';
            try {
              const response=await api(null,`?action=contacts&request_id=${encodeURIComponent(uuid)}&table_id=${encodeURIComponent(result.id)}&offset=${(next.page-1)*next.pageSize}&per_page=${next.pageSize}`);
              if(response.table?.id!==result.id||!Array.isArray(response.table.rows))throw new Error('The contact results could not be loaded.');
              currentPage=Math.floor(response.table.offset/next.pageSize)+1;pageSize=next.pageSize;total=response.table.total;
              body.replaceChildren();appendRows(response.table.rows);loaded=response.table.rows.length;updateCaption(total);notice.textContent='';
            } catch(error) { notice.textContent=error.message; }
            finally { draw(); }
          };
          const draw=()=>{
            pages.hidden=total<=pageSize;
            if(pages.hidden){pages.replaceChildren();return;}
            renderAudiencePagination(pages,{total,page:currentPage,pageSize,label:'Audience Result Pages',onChange:load});
          };
          draw();
          if(loaded<Math.min(pageSize,total))load({page:1,pageSize});
        }
        if (!result.rows.length && !result.total) box.append(node('p','No audience records matched this lookup.'));
      }
      const displayedFacts = reply.interpretation === 'data-only' ? evidence.facts : evidence.facts.filter(fact=>cited.has(fact.id));
      const cards = node('dl',undefined,'ai-facts');
      displayedFacts.forEach(fact => {
        const item = node('div');
        item.id = `ai-evidence-${uuid}-${fact.id}`;
        const display = value => value === null ? '—' : Number(value).toLocaleString(undefined,{maximumFractionDigits:2})+(fact.unit === '%' ? '%' : ['count','messages'].includes(fact.unit) ? '' : ` ${fact.unit}`);
        const comparison = node('small',fact.previous === null ? 'No comparison baseline' : `Previous: ${display(fact.previous)}`);
        if (fact.previous !== null && fact.change != null) {
          if (fact.change === 0) comparison.append(document.createTextNode(' · Unchanged'));
          else {
            const up = fact.change > 0;
            comparison.append(document.createTextNode(' · '),node('span',`${up?'↑':'↓'} ${Math.abs(fact.change)}%`,up?'mm-trend-up':'mm-trend-down'));
          }
        }
        item.append(node('dt',fact.label),node('dd',display(fact.value)),comparison);
        cards.append(item);
      });
      if (displayedFacts.length) box.append(cards);
      reply.observations.forEach(observation => {
        const p = node('p',observation.text+' ');
        const sourcePanels=[];
        (observation.evidence_ids || [observation.evidence_id]).forEach(id => {
          const source = evidence.facts.find(item => item.id === id) || (evidence.tables || []).find(item => item.id === id);
          if(source){
            const count=source.id.match(/^query_([0-9]+)_result$/);
            const query=count?evidence.queries?.[Number(count[1])]:null;
            const browsable=query?.tool==='count'&&query.field==='';
            const link = node('a',browsable?'View Matching Connections':`Source: ${source.label || source.title}`);
            if(browsable){
              const sourceView=sourceContactsPanel(uuid,source.id);sourcePanels.push(sourceView.panel);link.href=`#${sourceView.panel.id}`;
              link.addEventListener('click',event=>{event.preventDefault();sourceView.open();});
            }else{
              const evidenceId=`ai-evidence-${uuid}-${source.id}`;link.href=`#${evidenceId}`;
              link.addEventListener('click',event=>{
                const target=document.getElementById(evidenceId);if(!target)return;
                event.preventDefault();target.tabIndex=-1;target.focus({preventScroll:true});
                target.scrollIntoView({behavior:window.matchMedia('(prefers-reduced-motion: reduce)').matches?'auto':'smooth',block:'center'});
                target.classList.add('ai-evidence-focus');setTimeout(()=>target.classList.remove('ai-evidence-focus'),2500);
              });
            }
            p.append(link,document.createTextNode(' '));
          }
        });
        box.append(p,...sourcePanels);
      });
      const detail = node('details',undefined,'analytics-ai-sources'); detail.append(node('summary','Source calculations and limitations'));
      Object.entries(evidence.calculations).forEach(([key,text])=>detail.append(node('p',`${key}: ${text}`)));
      evidence.limitations.forEach(text=>detail.append(node('p',text))); box.append(detail);
      if (chat) { shownAnswers.add(uuid); box.append(recommendations); transcript.append(box); if(reveal)box.scrollIntoView({block:'start'});else scrollWithinWorkspace(box); }
    } else {
      find('[data-ai-headline]').value = reply.headline;
      find('[data-ai-text]').value = reply.text;
      const subjects = find('[data-ai-subjects]'); subjects.replaceChildren(node('h3','Subject Ideas'));
      reply.subjects.forEach(text => { const row = node('div'); const use = node('button','Use This Subject'); use.type = 'button'; use.addEventListener('click',()=>{form.elements.subject.value=text; announce('Subject selected in this workspace. The campaign is unchanged');}); const copy=node('button','Copy Subject');copy.type='button';copy.addEventListener('click',async()=>{try{await navigator.clipboard.writeText(text);announce('Subject copied');}catch{announce('Select the subject text to copy it');}}); row.append(node('p',text),use,copy);subjects.append(row); });
      checks(reply.checks, false);
      writingActions(false);
      const destination = displayedRequest === uuid ? find('[data-ai-check-result]') : output;
      if (reveal) destination.scrollIntoView({block:'start'});
      else scrollWithinWorkspace(destination);
    }
  }
  function renderHistory() {
    const list = document.querySelector('[data-ai-history]'); if (!list) return;
    list.dataset.aiHistoryReady = '1';
      const items = historyItems.filter(item => item.created_at > historyCutoff && !hiddenRequests.has(item.client_request_id)); list.replaceChildren(); document.querySelector('[data-ai-history-empty]').hidden = items.length>0;
      if (resetHistoryButton) { resetHistoryButton.hidden = !canRemoveHistory; resetHistoryButton.disabled = items.length === 0 || historyChangePending; }
      items.forEach(item => { const li=node('li');const button=node('button',undefined,'ai-history-open');button.type='button';button.setAttribute('aria-label',item.question);button.append(node('span',item.question),node('small',`${window.DnrUserTime.format(item.created_at,{dateStyle:'medium',timeStyle:'medium'})} · ${item.outcome}`));if(item.client_request_id===displayedRequest){button.className+=' is-current';button.setAttribute('aria-current','true');}button.addEventListener('click',async()=>{
          if(busy&&active===item.client_request_id){question(item.question,item.client_request_id,false);return;}
          if(busy){generation++;active='';clearPending();setBusy(false);}
          // Opening saved work must keep the history in view. New requests still
          // reveal their question, working indicator and answer as they arrive.
          const token=++generation;previous='';completed='';output.hidden=true;resetChat(false);question(item.question,item.client_request_id,false);
          displayedRequest=item.client_request_id;renderHistory();
          try{
            const result=await api(null,`?request_id=${encodeURIComponent(item.client_request_id)}`);if(token!==generation)return;
            if(config.mode==='content'){
              const input=result.input;
              const defaults={text:'',subject:'',prompt:item.question,operation:'write',tone:'friendly'};
              for(const [name,fallback]of Object.entries(defaults))if(form.elements[name])form.elements[name].value=typeof input?.[name]==='string'?input[name]:fallback;
              displayedRequest=item.client_request_id;
            }
            if(result.state==='complete'){complete({...result,question:item.question},item.client_request_id,false);}
            else if(result.state==='pending'){
              active=item.client_request_id;setBusy(true,false);announce('Your request is being processed');
              const created=Date.parse(item.created_at.replace(' ','T')+'Z');const started=Number.isFinite(created)?created:Date.now();
              try{sessionStorage.setItem(storageKey,JSON.stringify({uuid:active,started,mode:config.mode}));}catch{/* Recovery is optional. */}
              return poll(active,token,started,false);
            }else failure('This request was interrupted. Please retry it.',item.client_request_id,item.question,'',false);
            if(config.mode==='content'&&!result.input)announce('Original source text is unavailable for this older request.');
          }catch(error){if(token===generation)failure(error.message,item.client_request_id,item.question,'',false);}
        });
        li.append(button);
        if (canRemoveHistory) {
          const remove=node('button',undefined,'ai-history-remove');remove.type='button';remove.title='Delete Permanently';remove.disabled=historyChangePending;remove.setAttribute('aria-label',`Delete Response: ${item.question}`);
          const ns='http://www.w3.org/2000/svg',icon=document.createElementNS(ns,'svg'),circle=document.createElementNS(ns,'circle'),cross=document.createElementNS(ns,'path');icon.setAttribute('viewBox','0 0 24 24');icon.setAttribute('aria-hidden','true');circle.setAttribute('cx','12');circle.setAttribute('cy','12');circle.setAttribute('r','9');cross.setAttribute('d','m8 8 8 8M16 8l-8 8');icon.append(circle,cross);remove.append(icon);
          remove.addEventListener('click',()=>changeHistory('delete',async()=>{
            await api({action:'delete',request_id:item.client_request_id,confirmed:true});
            hiddenRequests.add(item.client_request_id);
            historyItems=historyItems.filter(saved=>saved.client_request_id!==item.client_request_id);
            if([active,displayedRequest,completed,previous].includes(item.client_request_id)){
              generation++;active='';displayedRequest='';completed='';previous='';clearPending();setBusy(false);resetChat();output.hidden=true;find('[data-ai-check-result]').hidden=true;
              if(config.mode==='content')for(const name of ['text','subject','prompt'])form.elements[name].value='';
            }
            announce('Response permanently deleted.');
          }));
          li.append(remove);
        }
        list.append(li); });
  }
  function confirmHistoryChange(kind) {
    if (!historyConfirmation?.showModal) return Promise.resolve(false);
    const deleting=kind==='delete';
    document.querySelector('[data-ai-history-confirm-message]').textContent=deleting
      ? 'This will permanently delete this AI request, its source text, and its response. This cannot be undone.'
      : 'Reset the recent requests shown in this browser? Saved responses will be retained.';
    document.querySelector('[data-ai-history-confirm-submit]').textContent=deleting?'Delete Permanently':'Reset List';
    historyConfirmation.returnValue='';
    return new Promise(resolve=>{
      historyConfirmation.addEventListener('close',()=>resolve(historyConfirmation.returnValue==='confirm'),{once:true});
      historyConfirmation.showModal();
    });
  }
  async function changeHistory(kind,change) {
    if (!canRemoveHistory || historyChangePending) return;
    let changed=false;
    historyChangePending = true;
    if (resetHistoryButton) resetHistoryButton.disabled = true;
    try {
      if (!(await confirmHistoryChange(kind)) || !canRemoveHistory) return;
      await change();
      changed=true;
    } catch (error) { announce(`Unable to change recent requests. ${error.message}`); }
    finally {
      historyChangePending=false;
      if(changed)renderHistory();
      else if(resetHistoryButton)resetHistoryButton.disabled=!historyItems.some(item=>item.created_at>historyCutoff&&!hiddenRequests.has(item.client_request_id));
    }
  }
  async function history(initial) {
    try {
      const data = initial ?? await api(null,'?action=history'); historyItems = data.items.filter(item => item.manual_topic === `audience-ai:${config.mode}`); canRemoveHistory = data.can_remove_history === true; renderHistory();
      if(chat&&active){const item=historyItems.find(item=>item.client_request_id===active);if(item)question(item.question,active);}
    } catch { /* History failure never prevents manual editing. */ }
  }
  resetHistoryButton?.addEventListener('click', () => changeHistory('reset',async () => {
    historyCutoff = historyItems.reduce((latest, item) => item.created_at > latest ? item.created_at : latest, historyCutoff);
    try { localStorage.setItem(historyResetKey, historyCutoff); } catch { /* The current list can still be reset. */ }
    await newRequest();
    announce('Request list reset. Ready for a new request. Saved responses are retained.');
  }));
  function complete(result, uuid, reveal = true) {
    clearPending(); active=''; setBusy(false);
    // Giving and communication reports share history but use different filters.
    // Keep the applied dashboard filters when reviewing a saved giving answer.
    const savedWindow = result.response?.evidence?.window;
    if (chat && savedWindow && config.window.dataset !== 'giving' && savedWindow.dataset !== 'giving') {
      updateScope(Object.fromEntries(Object.keys(config.window).map(key => [key,savedWindow[key]])));
    }
    try { render(result.response, uuid, result.question, reveal); }
    catch { failure('The answer was received but could not be displayed. Please try again.',uuid,result.question,'',reveal); }
    history();
  }
  async function poll(uuid, token, started, reveal = true) {
    while (token===generation && Date.now()-started<maxWaitMs) {
      try {
        const result=await api(null,`?request_id=${encodeURIComponent(uuid)}`);
        if(token!==generation)return;
        if(result.state==='complete'){complete(result,uuid,reveal);return;}
        if(result.state==='interrupted')break;
        announce(result.stage==='generating'?'Preparing your suggestion':'Your request is queued');
      } catch { if(Date.now()-started>maxWaitMs-5000)break; }
      await new Promise(resolve=>setTimeout(resolve,900));
    }
    if(token===generation){clearPending();active='';setBusy(false);failure('The AI service did not finish in time. Please try again.',uuid,'','',reveal);history();}
  }
  async function stop() {
    const uuid=active,token=++generation;active='';clearPending();setBusy(false);
    if(chat&&uuid)failure('This request was stopped.',uuid,'','cancelled');
    else announce('Request stopped. Your content is unchanged');
    if(uuid)try{await api({action:'cancel',request_id:uuid});}catch{ /* Worker deadline also prevents late publication. */ }
    if(uuid&&token===generation)history();
  }
  form.addEventListener('submit',async event=>{
    event.preventDefault();if(busy || !config.enabled)return;
    const values=Object.fromEntries(new FormData(form)); delete values.csrf_token;
    if (chat && !values.prompt?.trim()) return;
    if (chat) form.elements.prompt.style.height = '';
    const uuid=crypto.randomUUID(),token=++generation;active=uuid;setBusy(true);output.hidden=true;announce('Saving your request');
    question(values.prompt, uuid);
    const request={...values,mode:config.mode,request_id:uuid,window:config.window,parent:previous};
    form.elements.prompt.value = ''; form.elements.prompt.dispatchEvent(new Event('input'));
    try {
      try{sessionStorage.setItem(storageKey,JSON.stringify({uuid,started:Date.now(),mode:config.mode}));}catch{ /* No source text is persisted in browser recovery. */ }
      const result=await api(request);if(token!==generation)return;
      if(result.state==='complete'){complete(result,uuid);}
      else poll(uuid,token,Date.now());
    }catch(error){if(token===generation){active='';setBusy(false);clearPending();failure(error.message,uuid,values.prompt);}}
  });
  find('[data-ai-stop]').addEventListener('click',stop);
  async function newRequest() {
    generation++;if(busy)await stop();previous='';completed='';displayedRequest='';output.hidden=true;find('[data-ai-check-result]').hidden=true;resetChat();
    if(!chat){writingActions(true);for(const name of ['text','subject','prompt'])form.elements[name].value='';renderHistory();form.elements.prompt.focus();}
    announce('Ready for a new request');
  }
  find('[data-ai-new]').addEventListener('click',newRequest);
  for (const event of ['input','change']) form.addEventListener(event,()=>{if(!busy)writingActions(true);});
  root.querySelectorAll('[data-ai-starter]').forEach(button=>button.addEventListener('click',()=>{if(busy)return;if(chat&&button.dataset.aiWindow)updateScope(JSON.parse(button.dataset.aiWindow));form.elements.prompt.value=button.textContent;form.elements.prompt.dispatchEvent(new Event('input'));form.elements.prompt.focus();}));
  if (chat) {
    const input = form.elements.prompt;
    const updateComposer = () => {
      syncGenerate();
      input.style.height='auto';
      input.style.height=`${Math.min(160,input.scrollHeight)}px`;
    };
    input.addEventListener('input', updateComposer);
    updateComposer();
    input.addEventListener('keydown', event => {
      if (event.key !== 'Enter' || event.shiftKey || event.isComposing) return;
      event.preventDefault();
      if (!event.repeat && !busy && config.enabled && input.value.trim()) form.requestSubmit();
    });
  }
  const historyToggle=find('[data-ai-history-toggle]'),historyPanel=find('[data-ai-history-panel]');
  if(historyToggle&&historyPanel){
    historyToggle.addEventListener('click',event=>{const button=event.currentTarget;historyPanel.hidden=!historyPanel.hidden;root.classList.toggle('history-collapsed',historyPanel.hidden);button.setAttribute('aria-expanded',String(!historyPanel.hidden));button.querySelector('span').textContent=`${historyPanel.hidden?'Show':'Hide'} ${chat?'chat':'request'} history`;});

  }
  find('[data-ai-checks]')?.addEventListener('click',async()=>{try{checks(await api({action:'checks',text:form.elements.text.value,subject:form.elements.subject.value}));announce('Content checks updated without an AI request');}catch(error){announce(error.message);}});
  find('[data-ai-refine]')?.addEventListener('click',()=>{writingActions(true);form.elements.text.value=find('[data-ai-text]').value;form.elements.operation.value='rewrite';form.elements.prompt.focus();announce('Reviewed text is now the source for your next request');});
  find('[data-ai-copy]')?.addEventListener('click',async()=>{try{await navigator.clipboard.writeText(find('[data-ai-text]').value);announce('Reviewed text copied');}catch{find('[data-ai-text]').focus();find('[data-ai-text]').select();announce('Text selected. Use your keyboard to copy it');}});
  find('[data-ai-save]')?.addEventListener('submit',async event=>{
    event.preventDefault();const button=event.currentTarget.querySelector('button');button.disabled=true;
    try{const result=await api({action:'save_template',request_id:completed,text:find('[data-ai-text]').value,headline:find('[data-ai-headline]').value,...Object.fromEntries(new FormData(event.currentTarget))});location.assign(result.redirect);}catch(error){announce(error.message);button.disabled=false;}
  });
  find('[data-ai-apply]')?.addEventListener('click',()=>{if(!target){announce('Choose a text block before opening the assistant');return;}const event=new CustomEvent('audience-ai-apply',{detail:{target,text:find('[data-ai-text]').value},cancelable:true});document.dispatchEvent(event);if(event.defaultPrevented){root.closest('dialog')?.close();announce('Reviewed text applied');}else announce('The selected block changed. Close the assistant and select the text again');});
  document.addEventListener('audience-ai-open',event=>{
    if(busy){announce('Stop the current request before changing source text');return;}
    target=event.detail.target;previous='';completed='';output.hidden=true;find('[data-ai-check-result]').hidden=true;writingActions(true);
    form.elements.text.value=event.detail.text;form.elements.operation.value='rewrite';form.elements.prompt.value='';announce('Review the source text and choose what to change');root.closest('dialog')?.showModal();
  });
  root.closest('dialog')?.addEventListener('close',()=>{if(busy)stop();});
  history(config.history);
  try{const pending=JSON.parse(sessionStorage.getItem(storageKey)||'null');if(pending&&pending.mode===config.mode&&Date.now()-pending.started<maxWaitMs){active=pending.uuid;setBusy(true);poll(active,++generation,pending.started);}else clearPending();}catch{clearPending();}
})();
