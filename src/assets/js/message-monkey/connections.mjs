import {$, $$, el, button, setValue, hidden, request, workspaceUrl, bindPopoverPosition} from './dom.mjs';
import {initializeSegmentBuilder} from './segments.mjs';
import {initializeConnectionBriefing} from './connection-briefing.mjs';

function initializeBulkTagPicker(picker) {
    const form = picker.closest('form'), operation = form.elements.operation;
    const select = $('select', picker), input = $('input', picker), label = $('label', picker);
    const toggle = $('[data-switch-tag]', picker), help = $('[data-new-tag-help]', picker);
    const submit = $('button.primary', form), originalText = submit.textContent;
    const description = $('[data-bulk-description]', form);
    const existing = new Set($$('option[value]:not([data-archived])', select)
        .filter(option => option.value).map(option => option.textContent.trim().toLowerCase()));
    const updateName = () => {
        const match = existing.has(input.value.trim().toLowerCase());
        submit.textContent = match ? 'Apply Existing Tag' : 'Create & Apply Tag';
        help.textContent = match ? 'This tag already exists. It will be reused.' : 'Other tags on these connections will stay in place.';
    };
    const render = create => {
        const action = operation.value;
        picker.hidden = !['tag', 'untag'].includes(action);
        toggle.hidden = action !== 'tag';
        create = create && action === 'tag';
        for (const option of $$('option[data-archived]', select)) {
            option.hidden = option.disabled = action === 'tag';
            if (option.disabled && option.selected) select.value = '';
        }
        select.hidden = select.disabled = picker.hidden || create;
        select.required = !select.disabled;
        input.hidden = input.disabled = help.hidden = !create;
        input.required = create;
        label.htmlFor = create ? input.id : select.id;
        label.textContent = create ? 'New Tag Name' : 'Tag';
        toggle.firstElementChild.hidden = create;
        toggle.lastElementChild.textContent = create ? 'Use Existing Tag' : 'New Tag';
        if (description) description.hidden = create;
        if (create) updateName();
        else submit.textContent = originalText;
    };
    toggle.addEventListener('click', () => {
        render(input.disabled);
        (input.disabled ? select : input).focus();
    });
    input.addEventListener('input', updateName);
    operation.addEventListener('change', () => render(false));
    form.closest('dialog').addEventListener('close', () => { input.value = ''; render(false); });
    render(false);
}

export function initializeConnectionsWorkspace(config, show) {
    initializeConnectionBriefing(config, show);
    const audienceUrl = params => workspaceUrl(config, params);
    $('[data-donation-now]')?.addEventListener('click', event => {
        const parts = Object.fromEntries(new Intl.DateTimeFormat('en-US-u-nu-latn', {
            timeZone: event.currentTarget.dataset.timezone,
            year: 'numeric', month: '2-digit', day: '2-digit',
            hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23', timeZoneName: 'longOffset',
        }).formatToParts(new Date()).map(part => [part.type, part.value]));
        const input = $('#donation-date');
        const offset = parts.timeZoneName.replace('GMT', '') || '+00:00';
        input.value = `${parts.year}-${parts.month}-${parts.day} ${parts.hour}:${parts.minute}:${parts.second}${offset}`;
        input.dispatchEvent(new Event('input', { bubbles: true }));
        input.focus();
    });
    $$('[data-donation-edit]').forEach(control => control.addEventListener('click', () => {
        const values = JSON.parse(control.dataset.donationEdit);
        const form = $('#donation-editor form');
        form.reset();
        ['donation_id', 'version', 'donation_date', 'donation_amount'].forEach(key => setValue(form, key, values[key] ?? ''));
        $('#donation-editor-title').textContent = values.donation_id ? 'Edit Donation' : 'Add Donation';
        $('#donation-editor .audience-notice')?.remove();
        show('donation-editor');
    }));
    $$('[data-donation-delete]').forEach(control => control.addEventListener('click', async () => {
        if (!(await window.DnrAdminUnlock?.request())) return;
        const values = JSON.parse(control.dataset.donationDelete);
        const form = $('#donation-delete form');
        ['donation_id', 'version'].forEach(key => setValue(form, key, values[key]));
        $('[data-donation-delete-description]').textContent = `$${values.donation_amount} USD recorded on ${values.donation_date}`;
        $('#donation-delete .audience-notice')?.remove();
        show('donation-delete');
    }));
    const definitionSelection = $('[data-definition-selection]');
    if (definitionSelection) {
        const items = $$('[data-definition-item]'), all = $('[data-definition-all]', definitionSelection);
        const actions = $('[data-definition-actions]', definitionSelection), count = $('[data-definition-count]', definitionSelection);
        const refresh = () => {
            const selected = items.filter(item => item.checked).length;
            all.checked = items.length > 0 && selected === items.length;
            all.indeterminate = selected > 0 && selected < items.length;
            all.disabled = items.length === 0;
            actions.hidden = selected === 0;
            count.textContent = `${selected} Selected`;
            $('button[type="submit"]', definitionSelection).disabled = selected === 0;
            items.forEach(item => item.closest('[data-definition-row],tr')?.classList.toggle('definition-selected', item.checked));
        };
        all.addEventListener('change', () => { items.forEach(item => { item.checked = all.checked; }); refresh(); });
        items.forEach(item => item.addEventListener('change', refresh));
        $('[data-definition-clear]', definitionSelection).addEventListener('click', () => { items.forEach(item => { item.checked = false; }); refresh(); });
        window.addEventListener('pageshow', refresh); refresh();
    }
    $$('[data-filter-search]').forEach(input => input.addEventListener('input', () => {
        const panel = input.closest('[data-filter-panel]');
        const options = $$('[data-filter-choice]', panel);
        options.forEach(choice => { choice.hidden = !choice.textContent.toLowerCase().includes(input.value.toLowerCase()); });
        $('[data-filter-empty]', panel).hidden = options.some(choice => !choice.hidden) || !options.length;
    }));
    const activityPicker = $('#activity-types');
    if (activityPicker) {
        const types = $$('input[type=checkbox]', activityPicker);
        const apply = $('button[type=submit]', activityPicker);
        const search = $('[data-filter-search]', activityPicker);
        const refresh = () => {
            apply.disabled = !types.some(input => input.checked);
            window.DnrFormReminders?.update(apply.form);
        };
        const selectAll = checked => {
            types.forEach(input => { input.checked = checked; });
            refresh();
        };
        $('[data-activity-select-all]', activityPicker).addEventListener('click', () => selectAll(true));
        $('[data-activity-clear-all]', activityPicker).addEventListener('click', () => selectAll(false));
        activityPicker.addEventListener('change', refresh);
        apply.form.addEventListener('formdata', event => {
            // All Activity has no type restriction, including for newly introduced types.
            if (types.every(input => input.checked)) event.formData.delete('activity_type[]');
        });
        activityPicker.addEventListener('beforetoggle', event => {
            if (event.newState !== 'closed') return;
            // Dismissed changes must not be submitted by the separate Range control.
            types.forEach(input => { input.checked = input.defaultChecked; });
            refresh();
            search.value = '';
            search.dispatchEvent(new Event('input'));
            $('.filter-choice-scroll', activityPicker).scrollTop = 0;
        });
        refresh();
    }
    const tagPicker = $('#person-add-tag');
    if (tagPicker) {
        const form = $('form', tagPicker), submit = $('button[type=submit]', form);
        const search = $('[data-filter-search]', tagPicker);
        const refresh = () => {
            const selected = $$('input:checked', form).map(input => input.labels[0].textContent);
            const names = [...selected, ...form.elements.new_tags.value.split('\n')];
            const count = new Set(names.map(name => name.trim().toLowerCase()).filter(Boolean)).size;
            submit.disabled = count === 0;
            submit.textContent = count ? `Add ${count} ${count === 1 ? 'Tag' : 'Tags'}` : 'Add Tags';
        };
        form.addEventListener('input', refresh);
        tagPicker.addEventListener('toggle', event => {
            if (event.newState === 'closed') {
                form.reset();
                if (search) {
                    search.value = '';
                    search.dispatchEvent(new Event('input'));
                }
            }
            refresh();
        });
        refresh();
    }
    const filterForm = $('.audience-filter-popovers'), peopleResults = $('[data-audience-results]'), filterSummary = $('[data-audience-filter-summary]');
    if (peopleResults && document.body.classList.contains('audience-connections-mode')) {
        // Wrapped controls and bulk actions must always leave room for connection rows.
        const reserveRows = () => {
            const height = ['.audience-table-tools','.audience-bulk-toolbar','.mm-pagination','thead']
                .reduce((sum,selector) => sum + ($(selector,peopleResults)?.getBoundingClientRect().height || 0),120);
            const reserve = `${Math.ceil(height + 2)}px`;
            if (document.body.style.getPropertyValue('--audience-connections-reserve') !== reserve) {
                document.body.style.setProperty('--audience-connections-reserve', reserve);
            }
        };
        // The reservation changes the observed results height. Apply it outside
        // resize delivery so wrapping controls cannot create a notification loop.
        let reserveFrame = null;
        const sizes = new ResizeObserver(() => {
            if (reserveFrame !== null) return;
            reserveFrame = requestAnimationFrame(() => {
                reserveFrame = null;
                reserveRows();
            });
        });
        const observeResults = () => {
            sizes.disconnect();
            [peopleResults,...$$('.audience-table-tools,.audience-bulk-toolbar,.mm-pagination,thead',peopleResults)].forEach(node => sizes.observe(node));
            reserveRows();
        };
        new MutationObserver(observeResults).observe(peopleResults,{childList:true});
        observeResults();
    }
    let filterRequest, filterSequence = 0, filterSearchTimer, filterPending = Promise.resolve(true), refreshPeopleColumns = () => {};
    const refreshFilters = () => {
        clearTimeout(filterSearchTimer); filterSearchTimer = undefined; const sequence = ++filterSequence; filterRequest?.abort(); filterRequest = new AbortController();
        const url = new URL(config.url, location.href), data = new FormData(filterForm);
        for (const [key,value] of data) if (!['open_filter','filter_query'].includes(key)) url.searchParams.append(key,String(value));
        peopleResults.inert = true; peopleResults.setAttribute('aria-busy','true'); $('[data-filter-error]').hidden = true;
        filterPending = (async () => {
            const finishLoading = window.DnrPageLoading?.begin();
            try {
                const response = await fetch(url,{credentials:'same-origin',headers:{Accept:'text/html'},cache:'no-store',signal:filterRequest.signal});
                if (!response.ok) throw new Error('Unable to update these filters. Try again.');
                const page = new DOMParser().parseFromString(await response.text(),'text/html');
                if (sequence !== filterSequence) return false;
                const nextResults = $('[data-audience-results]',page), nextConfig = $('#audience-config',page), nextSummary = $('[data-audience-filter-summary]',page);
                if (!nextResults || !nextConfig || !nextSummary) throw new Error('Sign in again, then reload this page to update filters.');
                const problem = $('[data-operation-error]',page); if (problem) throw new Error(problem.textContent.trim());
                const parsed = JSON.parse(nextConfig.textContent), columnsTrigger = $('[popovertarget="columns"]',peopleResults);
                if (columnsTrigger) $('[popovertarget="columns"]',nextResults)?.replaceWith(columnsTrigger);
                peopleResults.replaceChildren(...nextResults.childNodes); filterSummary.replaceChildren(...nextSummary.childNodes);
                const pageSize = $('[data-mm-page-size]',peopleResults)?.value;
                if (pageSize) { filterForm.elements.per_page.value = pageSize; url.searchParams.set('per_page',pageSize); }
                const lifecycle = $('[data-audience-lifecycle]'), nextLifecycle = $('[data-audience-lifecycle]',page);
                if (lifecycle && nextLifecycle) lifecycle.replaceChildren(...nextLifecycle.childNodes);
                Object.assign(config,parsed); $('#audience-config').textContent = nextConfig.textContent;
                for (const selector of ['#bulk-people-form','#save-current-segment form','#filter-campaign form']) {
                    const form = $(selector), next = $(selector,page); if (!form || !next) continue;
                    $$('input[type="hidden"]',form).forEach(input => input.remove());
                    form.append(...$$('input[type="hidden"]',next).map(input => input.cloneNode(true)));
                }
                $$('[data-instant-filter]',filterForm).forEach(input => { const next = $$('[data-instant-filter]',page).find(other => other.name === input.name && other.value === input.value); if (next) input.checked = next.checked; });
                $$('[popovertarget]',filterForm).forEach(trigger => {
                    const next = $$('[popovertarget]',page).find(other => other.getAttribute('popovertarget') === trigger.getAttribute('popovertarget'));
                    if (next) { trigger.replaceChildren(...Array.from(next.childNodes).map(node => node.cloneNode(true))); trigger.className = next.className; }
                });
                const suggestions = $('#connection-search-options'), nextSuggestions = $('#connection-search-options',page); if (suggestions && nextSuggestions) suggestions.replaceChildren(...nextSuggestions.childNodes);
                allMatching = false; selectedBoxes = $$('[data-person-select]'); updateSelection(); refreshPeopleColumns();
                window.dispatchEvent(new Event('resize'));
                history.replaceState(null,'',url); return true;
            } catch (error) {
                if (error.name === 'AbortError' || sequence !== filterSequence) return false;
                const notice = $('[data-filter-error]'); notice.textContent = error.message; notice.hidden = false; return false;
            } finally {
                finishLoading?.();
                if (sequence === filterSequence) { peopleResults.inert = false; peopleResults.removeAttribute('aria-busy'); }
            }
        })();
        return filterPending;
    };
    const currentFiltersReady = () => filterSearchTimer ? refreshFilters() : filterPending;
    $$('[data-instant-filter]').forEach(input => input.addEventListener('change',refreshFilters));
    filterForm?.addEventListener('submit',event => { event.preventDefault(); refreshFilters(); });
    $('#contact-search')?.addEventListener('input',() => { clearTimeout(filterSearchTimer); filterSearchTimer = setTimeout(refreshFilters,300); });
    $('#contact-search')?.addEventListener('search',refreshFilters);
    // Native popovers render above table clipping and retain light-dismiss / Escape behavior.
    $$('[popovertarget]').filter(trigger => trigger.getAttribute('popovertargetaction') !== 'hide').forEach(trigger => {
        const panel = document.getElementById(trigger.getAttribute('popovertarget'));
        // Analytics owns its range and message panels, including their widths.
        if (!panel || panel.matches('.analytics-range-popover, .analytics-message-popover')) return;
        const place = bindPopoverPosition(trigger, panel, () => {
            const rect = trigger.getBoundingClientRect(), gap = panel.hasAttribute('data-filter-panel') ? 12 : 8;
            const availableBelow = innerHeight - rect.bottom - gap - 8;
            const height = Math.min(panel.scrollHeight, innerHeight - 16);
            const below = availableBelow >= height || availableBelow >= rect.top - 16;
            // Keep the list and submit controls usable even when the trigger is mid-screen.
            const useViewport = panel.id === 'columns' || ((panel === tagPicker || panel === activityPicker) && height > Math.max(availableBelow, rect.top - gap - 8));
            panel.style.maxHeight = `${useViewport ? innerHeight - 16 : Math.max(120, below ? availableBelow : rect.top - gap - 8)}px`;
            const box = panel.getBoundingClientRect();
            panel.style.left = `${Math.max(8, Math.min(panel.hasAttribute('data-filter-panel') ? rect.left : rect.right - box.width, innerWidth - box.width - 8))}px`;
            panel.style.top = `${Math.max(8, useViewport ? Math.min(rect.bottom + gap, innerHeight - box.height - 8) : below ? rect.bottom + gap : rect.top - box.height - gap)}px`;
        });
        if (panel.hasAttribute('data-filter-panel')) {
            const choices = () => $$('input:not([type=hidden]), a[href]', panel).filter(node => !node.closest('[hidden]'));
            const enter = () => {
                const current = $('input[type=radio]:checked', panel);
                if (current) current.focus();
                else (choices()[0] || $('textarea', panel))?.focus({preventScroll: true});
            };
            trigger.addEventListener('keydown', event => { if (event.key === 'ArrowDown') { event.preventDefault(); panel.showPopover(); place(); enter(); } });
            // The queued toggle can arrive after the user has already moved to a choice.
            panel.addEventListener('toggle', event => {
                if (event.newState === 'open' && !panel.contains(document.activeElement)) enter();
            });
            panel.addEventListener('keydown', event => {
                if (event.key === 'Escape') { event.preventDefault(); event.stopPropagation(); panel.hidePopover(); trigger.focus(); return; }
                if (event.target.matches('input[type=radio]') && event.key === 'Enter') {
                    event.preventDefault(); event.target.click(); return;
                }
                if (event.target.matches('textarea') || !['ArrowDown', 'ArrowUp'].includes(event.key)) return;
                const items = choices(), index = items.indexOf(document.activeElement);
                event.preventDefault(); items[(index + (event.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length]?.focus();
            });
            panel.addEventListener('click', event => {
                if (event.target.matches('input[type=radio][data-auto-submit]')) { panel.hidePopover(); trigger.focus(); }
            });
            if (panel.hasAttribute('data-reopen-filter')) { panel.showPopover(); $('[data-filter-search]',panel)?.dispatchEvent(new Event('input')); }
        }
        if (panel.getAttribute('role') !== 'menu') return;
        const items = () => $$('[role="menuitem"], [role="menuitemradio"]', panel);
        panel.addEventListener('toggle', event => {
            if (event.newState === 'open' && trigger.matches(':focus-visible')) {
                $('[role="menuitemradio"][aria-checked="true"]', panel)?.focus();
            }
        });
        trigger.addEventListener('keydown', event => {
            if (!['ArrowDown', 'ArrowUp'].includes(event.key)) return;
            event.preventDefault(); panel.showPopover(); place();
            const choices = items(); choices[event.key === 'ArrowDown' ? 0 : choices.length - 1]?.focus();
        });
        panel.addEventListener('keydown', event => {
            if (event.key === 'Escape') {
                event.preventDefault(); panel.hidePopover(); trigger.focus(); return;
            }
            const choices = items(), index = choices.indexOf(document.activeElement);
            if (!['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(event.key)) return;
            event.preventDefault();
            const next = event.key === 'Home' ? 0 : event.key === 'End' ? choices.length - 1 : (index + (event.key === 'ArrowDown' ? 1 : -1) + choices.length) % choices.length;
            choices[next]?.focus();
        });
        panel.addEventListener('click', event => {
            const item = event.target.closest('[role="menuitem"], [role="menuitemradio"]');
            if (item && item.getAttribute('aria-disabled') !== 'true') panel.hidePopover();
        }, true);
    });
    $$('[data-segment-rename]').forEach(trigger => trigger.addEventListener('click', () => {
        const model = JSON.parse(trigger.dataset.segmentRename), form = $('#rename-segment form');
        ['id', 'version', 'name'].forEach(key => setValue(form, key, model[key])); show('rename-segment');
    }));

    // Column edits are staged until Apply; closing the panel discards the draft.
    const columnList = $('[data-column-list]');
    if (columnList) {
        const panel = $('#columns'), key = `audience-columns:${document.body.dataset.audienceKey || 'default'}`;
        const choices = $$('[data-column-choice]', columnList), defaults = choices.map(row => row.dataset.columnChoice);
        const defaultVisible = choices.filter(row => $('[data-column-toggle]', row).checked).map(row => row.dataset.columnChoice);
        let stored; try { stored = JSON.parse(localStorage.getItem(key)); } catch (_) { /* Optional preference. */ }
        // Upgrade the former default while preserving explicitly customized layouts.
        const formerDefaults = [
            ['email', 'first_name', 'last_name', 'tags', 'email_status', 'source', 'created_at', 'updated_at'],
            ['email', 'first_name', 'last_name', 'tags', 'source', 'created_at', 'updated_at'],
            ['email', 'first_name', 'last_name', 'tags', 'email_status', 'source', 'created_at'],
            ['email', 'first_name', 'last_name', 'tags', 'email_status', 'created_at']
        ];
        if (!(Array.isArray(stored?.order) && stored.order.includes('all_time_giving')) && Array.isArray(stored?.visible) && formerDefaults.some(columns => JSON.stringify([...stored.visible].sort()) === JSON.stringify([...columns].sort()))) stored = {...stored, visible:defaultVisible};
        let committed = {
            order: ['email', ...new Set([...(Array.isArray(stored?.order) ? stored.order : defaults), ...defaults].filter(k => k !== 'email' && defaults.includes(k)))],
            visible: ['email', ...(Array.isArray(stored?.visible) ? stored.visible : defaultVisible).filter(k => k !== 'email' && defaults.includes(k))]
        };
        const restoreDraft = () => committed.order.forEach(key => {
            const row = choices.find(row => row.dataset.columnChoice === key); columnList.append(row);
            $('[data-column-toggle]', row).checked = committed.visible.includes(key);
        });
        const applyColumns = $('[data-apply-columns]');
        const columnDraft = () => {
            const rows = $$('[data-column-choice]', columnList);
            return {order: rows.map(row => row.dataset.columnChoice),
                visible: rows.filter(row => $('[data-column-toggle]', row).checked).map(row => row.dataset.columnChoice)};
        };
        const updateColumnReminder = () => {
            const draft = columnDraft();
            const changed = draft.order.some((key, index) => committed.order[index] !== key
                || draft.visible.includes(key) !== committed.visible.includes(key));
            applyColumns.classList.toggle('form-submit-pending', changed);
            if (changed) applyColumns.setAttribute('aria-description', 'Changed columns are ready to apply.');
            else applyColumns.removeAttribute('aria-description');
        };
        columnList.addEventListener('change', updateColumnReminder);
        new MutationObserver(updateColumnReminder).observe(columnList, {childList:true});
        const renderColumns = () => {
            for (const row of $$('[data-people-table] tr')) {
                const cells = $$('[data-column]', row);
                for (const key of committed.order) {
                    const cell = cells.find(c => c.dataset.column === key);
                    if (cell) { cell.hidden = !committed.visible.includes(key); row.append(cell); }
                }
            }
        };
        refreshPeopleColumns = renderColumns;
        let stopColumnDrag;
        panel.addEventListener('beforetoggle', event => {
            stopColumnDrag?.();
            if (event.newState === 'open') restoreDraft();
        });
        const announce = row => { $('[data-column-announcement]').textContent = `${$('[data-column-toggle]', row).parentElement.textContent.trim()}, position ${Array.from(columnList.children).indexOf(row) + 1}`; };
        choices.forEach(row => {
            const handle = $('[data-column-drag]', row); if (!handle) return;
            handle.addEventListener('keydown', event => {
                if (!['ArrowUp', 'ArrowDown'].includes(event.key)) return;
                event.preventDefault();
                if (event.key === 'ArrowUp' && row.previousElementSibling?.dataset.columnChoice !== 'email') row.previousElementSibling?.before(row);
                if (event.key === 'ArrowDown') row.nextElementSibling?.after(row);
                handle.focus(); announce(row);
            });
            handle.addEventListener('pointerdown', event => {
                if (event.button !== 0 || event.isPrimary === false) return;
                event.preventDefault(); handle.focus(); row.classList.add('dragging');
                stopColumnDrag?.();
                const pointerId = event.pointerId;
                let pointerY = event.clientY, frame;
                // Moving a row reparents its handle, which can release pointer capture.
                // Listen on the document so dragging continues after every reorder.
                const reorder = () => {
                    const others = $$('[data-column-choice]', columnList).filter(other => other !== row && other.dataset.columnChoice !== 'email');
                    const next = others.find(other => { const rect = other.getBoundingClientRect(); return pointerY < rect.top + rect.height / 2; });
                    if (next && row.nextElementSibling !== next) next.before(row);
                    else if (!next && row.nextElementSibling) columnList.append(row);
                };
                const scroll = () => {
                    const bounds = columnList.getBoundingClientRect(), before = columnList.scrollTop;
                    if (pointerY < bounds.top + 35) columnList.scrollTop -= 8;
                    else if (pointerY > bounds.bottom - 35) columnList.scrollTop += 8;
                    if (before !== columnList.scrollTop) reorder();
                    frame = requestAnimationFrame(scroll);
                };
                const move = event => {
                    if (event.pointerId !== pointerId) return;
                    event.preventDefault(); pointerY = event.clientY; reorder();
                };
                const finish = event => {
                    if (event?.pointerId != null && event.pointerId !== pointerId) return;
                    cancelAnimationFrame(frame); stopColumnDrag = null;
                    row.classList.remove('dragging'); document.removeEventListener('pointermove', move, true);
                    document.removeEventListener('pointerup', finish, true); document.removeEventListener('pointercancel', finish, true);
                    window.removeEventListener('blur', finish); announce(row); handle.focus({preventScroll:true});
                };
                document.addEventListener('pointermove', move, {capture:true, passive:false});
                document.addEventListener('pointerup', finish, true); document.addEventListener('pointercancel', finish, true);
                window.addEventListener('blur', finish);
                stopColumnDrag = finish; frame = requestAnimationFrame(scroll);
            });
        });
        applyColumns.addEventListener('click', () => {
            committed = columnDraft();
            renderColumns(); updateColumnReminder(); try { localStorage.setItem(key, JSON.stringify(committed)); } catch (_) { /* Optional preference. */ }
            panel.hidePopover(); $('[popovertarget="columns"]').focus();
        });
        restoreDraft(); renderColumns();
    }

    let selectedBoxes = $$('[data-person-select]');
    let allMatching = false;
    const updateSelection = () => {
        const ids = selectedBoxes.filter(input => input.checked).map(input => input.value);
        const active = allMatching || ids.length > 0;
        const label = allMatching ? 'All matching connections selected' : `${ids.length} ${ids.length === 1 ? 'connection' : 'connections'} selected`;
        const toolbar = $('[data-bulk-toolbar]'); if (toolbar) toolbar.hidden = !active;
        if ($('[data-selection-count]')) $('[data-selection-count]').textContent = label;
        if ($('[data-bulk-summary]')) $('[data-bulk-summary]').textContent = label;
        if ($('[data-select-matches]')) $('[data-select-matches]').hidden = allMatching;
        const pageBox = $('[data-select-page]');
        if (pageBox) { pageBox.checked = selectedBoxes.length > 0 && ids.length === selectedBoxes.length; pageBox.indeterminate = ids.length > 0 && ids.length < selectedBoxes.length; }
        for (const [selector, target] of [['#bulk-people-form', '[data-bulk-selection]'], ['#people-export', '[data-export-selection]']]) {
            const form = $(selector); if (!form) continue;
            setValue(form, 'selection_scope', allMatching || (!active && selector === '#people-export') ? 'all' : 'selected');
            $(target, form).replaceChildren(...(allMatching ? [] : ids.map(id => hidden('selected[]', id))));
        }
        if ($('[data-export-label]')) $('[data-export-label]').textContent = active ? 'Export Selection' : ($('[data-export-label]').dataset.exportBaseLabel || 'Export Connections');
    };
    peopleResults?.addEventListener('change',event => {
        if (event.target.matches('[data-auto-submit]')) { event.target.form.requestSubmit(); return; }
        if (!event.target.matches('[data-person-select], [data-select-page]')) return;
        allMatching = false; if (event.target.matches('[data-select-page]')) selectedBoxes.forEach(input => { input.checked = event.target.checked; }); updateSelection();
    });
    peopleResults?.addEventListener('click',event => {
        const row = event.target.closest('[data-connection-row]');
        if (row && !event.defaultPrevented && event.button === 0 && !event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey
            && !event.target.closest('a, button, input, select, textarea, label, summary, [role="button"], [contenteditable], .selection-cell')
            && !window.getSelection()?.toString()) {
            $('[data-connection-link]',row)?.click();
            return;
        }
        const action = event.target.closest('[data-select-matches], [data-clear-selection], [data-open-dialog]'); if (!action) return;
        if (action.dataset.openDialog) { show(action.dataset.openDialog); return; }
        allMatching = action.hasAttribute('data-select-matches'); selectedBoxes.forEach(input => { input.checked = allMatching; }); updateSelection();
    });
    const descriptions = {
        archive: 'Archive connections to exclude them from campaigns while retaining their profiles and permission history.',
        restore: 'Unarchive connections. Their existing email subscription status is preserved.',
        subscribe: 'Subscribe these connections with recorded permission. For cleaned addresses, include the reason for retrying. Addresses awaiting review must be verified individually on their profiles.',
        unsubscribe: 'Stop audience email for these connections. Cleaned addresses remain suppressed.',
        delete: 'Permanently remove personal data and prevent these addresses from being imported again. This cannot be undone.',
        tag: 'Add this tag without changing other tags.', untag: 'Remove this tag. Connections and their other tags will be kept.',
        group: 'Add this group choice. For single-choice categories, it replaces the previous choice.', ungroup: 'Remove this group choice. Connections will be kept.'
    };
    $$('[data-bulk-tag]').forEach(initializeBulkTagPicker);
    const bulkOperation = $('#bulk-operation');
    const updateBulk = () => {
        if (!bulkOperation) return;
        const action = bulkOperation.value;
        $('[data-bulk-group]').hidden = !['group', 'ungroup'].includes(action);
        $('#bulk-selection-group').required = ['group', 'ungroup'].includes(action);
        $('[data-bulk-consent]').hidden = action !== 'subscribe';
        $('#bulk-consent-note').required = action === 'subscribe';
        $('[data-bulk-delete]').hidden = action !== 'delete';
        $('#bulk-delete-word').required = action === 'delete';
        $('[data-bulk-description]').textContent = descriptions[action];
    };
    bulkOperation?.addEventListener('change', updateBulk); updateBulk();
    $$('[data-person-operation]').forEach(b => b.addEventListener('click', async () => {
        const action = b.dataset.personOperation, form = $('#person-action form');
        if (action === 'delete' && !(await window.DnrAdminUnlock?.request())) return;
        setValue(form, 'operation', action); setValue(form, 'confirm_text', '');
        $('[data-person-action-title]').textContent = `${({restore: 'Unarchive', delete: 'Permanently Delete'})[action] || action[0].toUpperCase() + action.slice(1)} connection`;
        $('[data-person-action-description]').textContent = descriptions[action];
        $('[data-person-delete-confirm]').hidden = action !== 'delete';
        $('#person-delete-word').required = action === 'delete';
        show('person-action');
    }));
    $$('[data-tag-edit]').forEach(b => b.addEventListener('click', () => {
        const data = JSON.parse(b.dataset.tagEdit), form = $('#tag-editor form');
        ['id', 'version', 'name'].forEach(key => setValue(form, key, data[key]));
        $('[data-tag-heading]').textContent = data.id ? 'Rename Tag' : 'Create Tag'; show('tag-editor');
    }));
    $$('[data-bulk-tag-id]').forEach(b => b.addEventListener('click', () => { $('#bulk-tag-id').value = b.dataset.bulkTagId; show('bulk-tag'); }));
    const groupOptions = $('[data-group-options]'), groupDialog = $('#group-editor');
    let stopGroupDrag;
    const renumberOptions = () => {
        $$('[data-group-option]', groupOptions).forEach((row, index) => {
            $('input[type=hidden]', row).name = `options[${index}][id]`;
            const input = $('input[type=text]', row);
            input.name = `options[${index}][name]`;
            $('[data-group-drag]', row)?.setAttribute('aria-label', `Reorder ${input.value.trim() || 'Group Option ' + (index + 1)}`);
        });
    };
    const addGroupOption = (option = {}) => {
        const row = el('div', {'data-group-option': '', class: 'group-option-row'});
        const handle = el('button', {type:'button', class:'group-option-drag', 'data-group-drag':'', 'aria-describedby':'group-options-reorder-help'});
        const icon = $('[data-group-drag-icon]');
        if (icon) handle.append(icon.content.cloneNode(true)); else handle.textContent = '⋮⋮';
        row.append(hidden('', option.id || 0), handle, el('input', {type: 'text', value: option.name || '', maxlength: 100, required: true, 'aria-label': 'Group Choice Name'}));
        const announce = () => { $('[data-group-order-announcement]').textContent = `${$('input[type=text]', row).value || 'Group Option'}, position ${Array.from(groupOptions.children).indexOf(row) + 1}`; };
        handle.addEventListener('keydown', event => {
            if (!['ArrowUp','ArrowDown'].includes(event.key)) return;
            event.preventDefault();
            if (event.key === 'ArrowUp') row.previousElementSibling?.before(row);
            else row.nextElementSibling?.after(row);
            renumberOptions(); handle.focus(); announce();
        });
        handle.addEventListener('pointerdown', event => {
            if (event.button !== 0 || event.isPrimary === false) return;
            event.preventDefault(); stopGroupDrag?.(); handle.focus(); row.classList.add('dragging');
            const pointerId = event.pointerId;
            let pointerY = event.clientY, frame;
            const reorder = () => {
                const next = $$('[data-group-option]', groupOptions).filter(other => other !== row).find(other => {
                    const rect = other.getBoundingClientRect(); return pointerY < rect.top + rect.height / 2;
                });
                if (next && row.nextElementSibling !== next) next.before(row);
                else if (!next && row.nextElementSibling) groupOptions.append(row);
                renumberOptions();
            };
            const scroll = () => {
                const bounds = groupDialog.getBoundingClientRect(), before = groupDialog.scrollTop;
                if (pointerY < bounds.top + 35) groupDialog.scrollTop -= 8;
                else if (pointerY > bounds.bottom - 35) groupDialog.scrollTop += 8;
                if (before !== groupDialog.scrollTop) reorder();
                frame = requestAnimationFrame(scroll);
            };
            const move = event => {
                if (event.pointerId !== pointerId) return;
                event.preventDefault(); pointerY = event.clientY; reorder();
            };
            const finish = event => {
                if (event?.pointerId != null && event.pointerId !== pointerId) return;
                cancelAnimationFrame(frame); stopGroupDrag = null; row.classList.remove('dragging');
                document.removeEventListener('pointermove', move, true); document.removeEventListener('pointerup', finish, true);
                document.removeEventListener('pointercancel', finish, true); window.removeEventListener('blur', finish);
                announce(); handle.focus({preventScroll:true});
            };
            document.addEventListener('pointermove', move, {capture:true, passive:false});
            document.addEventListener('pointerup', finish, true); document.addEventListener('pointercancel', finish, true);
            window.addEventListener('blur', finish); stopGroupDrag = finish; frame = requestAnimationFrame(scroll);
        });
        const remove = button('×', async () => {
            if (option.id && !(await window.DnrAdminUnlock?.request())) return;
            const next = row.nextElementSibling || row.previousElementSibling; row.remove(); renumberOptions(); (next?.querySelector('input[type=text]') || $('[data-add-group-option]')).focus();
        }, 'Remove Group Choice');
        if (option.id) { remove.setAttribute('data-admin-unlock-required', ''); remove.hidden = !config.canDelete; }
        row.append(remove);
        groupOptions.append(row); renumberOptions();
    };
    groupDialog?.addEventListener('close', () => stopGroupDrag?.());
    groupOptions?.addEventListener('input', renumberOptions);
    $('[data-add-group-option]')?.addEventListener('click', () => { addGroupOption(); $('[data-group-option]:last-child input[type=text]', groupOptions)?.focus(); });
    $$('[data-group-edit]').forEach(b => b.addEventListener('click', () => {
        const data = JSON.parse(b.dataset.groupEdit), form = $('#group-editor form');
        ['id', 'version', 'name', 'display_type'].forEach(key => setValue(form, key, data[key]));
        groupOptions.replaceChildren(); (data.options?.length ? data.options : [{}]).forEach(addGroupOption);
        $('[data-group-heading]').textContent = data.id ? 'Edit Group' : 'Create Group'; show('group-editor');
    }));
    const updateFieldChoices = () => {
        const type = $('#field-type').value;
        $('[data-field-choices]').hidden = !['dropdown', 'radio', 'checkboxes'].includes(type);
        const input = $('#field-default');
        const mode = ['date', 'birthday'].includes(type) ? type : '';
        if ((input.dataset.datePicker || '') === mode) return;
        const next = document.createElement('input');
        next.id = input.id;
        next.name = input.name;
        next.maxLength = input.maxLength;
        next.value = input.value;
        if (mode) {
            next.dataset.datePicker = mode;
            next.placeholder = mode === 'birthday' ? 'MM-DD' : 'YYYY-MM-DD';
        }
        (input.closest('.date-picker-field') || input).replaceWith(next);
        $('#field-default-label').htmlFor = next.id;
    };
    $('#field-type')?.addEventListener('change', updateFieldChoices);
    let mergeTagEdited = false;
    $('#field-merge')?.addEventListener('input', () => { mergeTagEdited = true; });
    $('#field-label')?.addEventListener('input', event => {
        if (!mergeTagEdited && !Number($('#field-editor form').elements.namedItem('id').value)) $('#field-merge').value = event.target.value.toUpperCase().replace(/[^A-Z0-9_]/g, '').replace(/^[^A-Z]+/, '').slice(0, 30);
    });
    const lockFieldType = id => {
        const field = $('#field-type'), form = field.form;
        $('[data-locked-field-type]', form)?.remove(); field.disabled = Number(id) > 0;
        if (field.disabled) { const value = hidden('field_type', field.value); value.dataset.lockedFieldType = ''; form.append(value); }
    };
    $$('[data-field-edit]').forEach(b => b.addEventListener('click', () => {
        const data = JSON.parse(b.dataset.fieldEdit), form = $('#field-editor form'); lockFieldType(0); form.reset();
        ['id', 'version', 'label', 'merge_tag', 'field_type', 'position'].forEach(key => setValue(form, key, data[key] ?? (key === 'position' ? 0 : '')));
        updateFieldChoices();
        setValue(form, 'default_value', data.default_value ?? '');
        setValue(form, 'options_text', (typeof data.options_json === 'string' ? JSON.parse(data.options_json) : data.options_json || []).join('\n'));
        ['required', 'is_public'].forEach(key => { form.elements.namedItem(key).checked = Number(data[key]) === 1; });
        lockFieldType(data.id); mergeTagEdited = Number(data.id) > 0;
        $('[data-field-heading]').textContent = Number(data.id) ? 'Edit field' : 'Create New Field';
        show('field-editor');
    }));
    const importMethods = $$('input[name="import_method"]');
    const showImportMethod = () => {
        const selected = importMethods.find(input => input.checked)?.value;
        $$('[data-import-method]').forEach(panel => {
            panel.hidden = panel.dataset.importMethod !== selected;
            $$('input, textarea', panel).forEach(control => { control.disabled = panel.hidden; control.required = !panel.hidden; });
        });
    };
    importMethods.forEach(input => input.addEventListener('change', showImportMethod));
    if (importMethods.length) showImportMethod();
    $$('[data-import-mapping]').forEach(select => select.addEventListener('change', () => { $('[data-new-field-name]', select.parentElement).hidden = select.value !== 'new_text'; }));

    const openSegment = initializeSegmentBuilder(config, show, currentFiltersReady, filterSummary);
    const archivePending = (jobState, state) => jobState === 'complete' && ['queued', 'building'].includes(state);
    if (config.job && $('[data-job-panel]') && (['queued', 'processing'].includes(config.job.state) || archivePending(config.job.state, $('[data-job-panel]').dataset.archiveState))) {
        let stopped = false;
        const showError = message => { $('[data-job-error]').textContent = message; $('[data-job-error]').hidden = false; };
        const poll = async () => {
            if (stopped) return;
            try {
                const status = await request(audienceUrl({api: 'job', id: Number(config.job.id)}));
                $('[data-job-progress]').value = Number(status.processed);
                $('[data-job-progress-label]').textContent = `${Number(status.processed).toLocaleString()} of ${Number(status.total).toLocaleString()} processed`;
                $$('[data-job-stat]').forEach(node => { node.textContent = Number(status[node.dataset.jobStat]).toLocaleString(); });
                if (!['queued', 'processing'].includes(status.state) && !archivePending(status.state, status.archive_state)) { stopped = true; location.reload(); return; }
                if (archivePending(status.state, status.archive_state)) $('[data-job-heading]').textContent = 'Preparing Your Download';
                window.setTimeout(poll, 1500);
            } catch (error) { showError(`${error.message} You can reload or resume this operation from history.`); }
        };
        window.setTimeout(poll, 1000);
        window.addEventListener('pagehide', () => { stopped = true; });
    }
    // Reopen failed editors with submitted values and the original version token.
    // A stale version must never be silently replaced by the latest record version.
    if (config.recovery) {
        const {dialog: id, values, error} = config.recovery, dialog = document.getElementById(id), form = dialog?.querySelector('form');
        if (form) {
            if (id === 'segment-builder') openSegment({...values, rules: config.rules});
            if (id === 'group-editor') { groupOptions.replaceChildren(); (values.options || []).forEach(addGroupOption); }
            for (const control of form.elements) {
                if (!control.name || !(control.name in values) || control.name === 'csrf_token') continue;
                if (['checkbox', 'radio'].includes(control.type)) control.checked = String(values[control.name]) === control.value;
                else if (typeof values[control.name] !== 'object') control.value = values[control.name];
            }
            if (id === 'tag-editor') $('[data-tag-heading]').textContent = Number(values.id) ? 'Rename Tag' : 'Create Tag';
            if (id === 'bulk-tag') {
                form.elements.operation.dispatchEvent(new Event('change'));
                if ('new_tag_name' in values && values.operation === 'tag') $('[data-switch-tag]', form).click();
            }
            if (id === 'field-editor') { lockFieldType(values.id); updateFieldChoices(); mergeTagEdited = true; }
            const notice = el('p', {class: 'audience-notice error', role: 'alert', tabindex: '-1'}, error);
            form.prepend(notice); show(id); notice.focus();
            dialog.addEventListener('close', () => notice.remove(), {once: true});
        }
    } else $('[data-operation-error]')?.focus();
    const exportHistory = $('#export-history-delete');
    if (exportHistory) {
        const items = $$('[data-export-select]:not(:disabled)', exportHistory), all = $('[data-export-select-page]', exportHistory);
        const update = () => { const count = items.filter(item => item.checked).length; $('[data-export-delete-selected]', exportHistory).disabled = !count; all.checked = items.length > 0 && count === items.length; all.indeterminate = count > 0 && count < items.length; };
        all.addEventListener('change', () => { items.forEach(item => { item.checked = all.checked; }); update(); });
        items.forEach(item => item.addEventListener('change', update));
        $$('[data-export-delete]', exportHistory).forEach(button => button.addEventListener('click', () => { items.forEach(item => { item.checked = item.value === button.dataset.exportDelete; }); update(); exportHistory.requestSubmit($('[data-export-delete-selected]', exportHistory)); }));
        update();
    }
}

