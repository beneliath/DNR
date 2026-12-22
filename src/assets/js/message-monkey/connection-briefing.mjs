import {$, el, request} from './dom.mjs';

// Build the readable text and the on-screen sections from the same facts.
function renderBriefing(container, brief) {
    const lines = [`AI Connection Briefing — ${brief.name}`, `Location: ${brief.location || 'Not recorded'}`];
    const facts = el('dl', {class: 'briefing-facts'});
    container.replaceChildren(el('p', {class: 'briefing-location'}, brief.location || 'Location not recorded'), facts);
    for (const [title, value] of [
        ['Lifetime Giving', brief.giving.lifetime],
        ['Last Gift', brief.giving.last],
        ['Giving Span', brief.giving.span],
    ]) {
        const item = el('div');
        item.append(el('dt', {}, title), el('dd', {}, value));
        facts.append(item);
        lines.push(`${title}: ${value}`);
    }
    if (brief.highlights?.length) {
        const title = 'People, Dates and Events';
        const section = el('section', {class: 'briefing-highlights'});
        const list = el('ul');
        lines.push('', title);
        for (const highlight of brief.highlights) {
            list.append(el('li', {}, highlight));
            lines.push(`• ${highlight}`);
        }
        section.append(el('h3', {}, title), list);
        container.append(section);
    }
    for (const [title, text] of [
        ['Notes', brief.notes || 'No notes available to review.'],
        ['Recent Correspondence', brief.correspondence || 'No correspondence available to review.'],
        ['For Conversation', brief.conversation],
    ]) {
        if (!text) continue;
        const section = el('section');
        section.append(el('h3', {}, title), el('p', {}, text));
        container.append(section);
        lines.push('', title, text);
    }
    return lines.join('\n');
}

export function initializeConnectionBriefing(config, show) {
    const trigger = $('[data-connection-briefing]');
    const dialog = $('#connection-briefing');
    if (!trigger || !dialog) return;
    const id = Number(trigger.dataset.connectionBriefing);
    const content = $('[data-briefing-content]', dialog);
    const status = $('[data-briefing-status]', dialog);
    const disclosure = $('[data-briefing-disclosure]', dialog);
    const retry = $('[data-briefing-retry]', dialog);
    const copy = $('[data-briefing-copy]', dialog);
    const save = $('[type=submit]', dialog);
    const body = $('input[name=body]', dialog);
    const endpoint = 'audience_ai_api.php';
    const post = data => request(endpoint, {
        method: 'POST', headers: {'X-CSRF-Token': config.csrf, 'Content-Type': 'application/json'},
        body: JSON.stringify(data),
    });
    let pending;
    const reset = () => {
        content.removeAttribute('aria-busy');
        content.replaceChildren();
        body.value = '';
        copy.disabled = save.disabled = retry.hidden = disclosure.hidden = true;
        status.textContent = '';
    };
    async function generate() {
        reset();
        status.textContent = 'Preparing your briefing…';
        content.setAttribute('aria-busy', 'true');
        show(dialog.id);
        const token = pending = crypto.randomUUID();
        try {
            let result = await post({mode: 'briefing', contact_id: id, request_id: token});
            const deadline = Date.now() + 95000;
            while (result.state === 'pending') {
                if (Date.now() >= deadline) throw new Error('The briefing took too long. Please try again.');
                await new Promise(resolve => setTimeout(resolve, 900));
                if (pending !== token) return;
                result = await request(`${endpoint}?request_id=${token}&contact_id=${id}`);
            }
            if (pending !== token) return;
            const brief = result.response?.briefing;
            if (result.state !== 'complete' || brief?.contact_id !== id) {
                throw new Error(result.response?.message || 'Could not prepare the briefing. Please try again.');
            }
            body.value = renderBriefing(content, brief);
            copy.disabled = save.disabled = disclosure.hidden = false;
            status.textContent = '';
        } catch (error) {
            if (pending !== token) return;
            status.textContent = error.message;
            retry.hidden = false;
        } finally {
            if (pending === token) {
                pending = null;
                content.removeAttribute('aria-busy');
            }
        }
    }
    trigger.addEventListener('click', generate);
    retry.addEventListener('click', generate);
    dialog.addEventListener('close', () => {
        if (pending) post({action: 'cancel', request_id: pending}).catch(() => {});
        pending = null;
        reset();
    });
    copy.addEventListener('click', async () => {
        try {
            await navigator.clipboard.writeText(body.value);
            status.textContent = 'Briefing copied to clipboard';
        } catch {
            status.textContent = 'Clipboard access is unavailable. Select the briefing text to copy it manually.';
        }
    });
    save.form.addEventListener('submit', event => {
        if (!body.value || save.disabled) event.preventDefault();
        else save.disabled = true;
    });
}
