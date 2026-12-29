import { colorSampleSources } from './audience-color-sampler.mjs';
import { createReorderHandle, wireReorderHandle } from './reorder-handle.mjs';
import { initializeAddressInputs } from './address-inputs.mjs';
import { initializeInputModality } from './input-modality.mjs';
import phoneInputs from './phone-input.js';
import { renderAudiencePagination } from './audience-pagination.mjs';
import { enhanceColorInput } from './audience-color-picker.mjs';
import { collectionEmbedCode } from './audience-collection-install.mjs';
import { initializeCollectionFieldOrder } from './audience-collection-fields.mjs';
import { enhanceAudienceFileInput } from './audience-file-drop.mjs';
(() => {
    'use strict';
    const renameForm = document.querySelector('#collection-rename form');
    const renameInput = renameForm?.querySelector('[name=name]');
    const renameSave = renameForm?.querySelector('[data-collection-rename-save]');
    const renameStatus = renameForm?.querySelector('[data-collection-rename-status]');
    let savedRename = renameInput?.value || '', recoveredRename = renameForm?.dataset.renameRecovery === '1', renameWasDirty = false;
    const updateRename = () => {
        if (!renameInput || !renameSave) return;
        const dirty = recoveredRename || renameInput.value !== savedRename;
        renameSave.classList.toggle('collection-save-unsaved', dirty);
        if (renameStatus && dirty !== renameWasDirty) renameStatus.textContent = dirty ? 'Unsaved form name.' : 'No unsaved form name.';
        renameWasDirty = dirty;
    };
    renameInput?.addEventListener('input', updateRename);
    renameInput?.addEventListener('change', updateRename);
    updateRename();
    document.querySelectorAll('[data-collection-lifecycle]').forEach(button => button.addEventListener('click', () => {
        const dialog = document.getElementById(`collection-${button.dataset.collectionLifecycle}`);
        if (!dialog) return;
        const entry = JSON.parse(button.dataset.collectionRecord);
        dialog.querySelector('[name=id]').value = entry.id;
        dialog.querySelector('[name=version]').value = entry.version;
        const label = dialog.querySelector('[data-collection-lifecycle-name]');
        if (label) label.textContent = entry.name;
        const name = dialog.querySelector('[name=name]');
        if (name) { name.value = entry.name; name.focus(); name.select(); }
        if (dialog.id === 'collection-rename') { savedRename = entry.name; recoveredRename = false; updateRename(); }
        const confirmation = dialog.querySelector('[name=confirm]');
        if (confirmation) confirmation.value = '';
    }));
    const deleteForm = document.querySelector('#collection-delete form');
    if (deleteForm) {
        let approved = false, checking = false;
        deleteForm.addEventListener('submit', async event => {
            if (approved) { approved = false; return; }
            event.preventDefault(); event.stopImmediatePropagation();
            if (checking) return;
            checking = true;
            try {
                if (await window.DnrAdminUnlock?.request()) {
                    approved = true;
                    deleteForm.requestSubmit(event.submitter || undefined);
                }
            } finally { checking = false; }
        });
    }
    document.querySelector('[data-copy-collection-link]')?.addEventListener('click', async () => {
        const input = document.getElementById('collection-public-url');
        const status = document.querySelector('[data-collection-copy-status]');
        if (!input || !status) return;
        try { await navigator.clipboard.writeText(input.value); status.textContent = 'Link Copied'; }
        catch { input.focus(); input.select(); status.textContent = 'Select and Copy This Link'; }
    });
    const create = document.getElementById('collection-create');
    const defaultKinds = create ? Array.from(create.querySelectorAll('[data-collection-kind]')).filter(label => !label.hidden).map(label => label.dataset.collectionKind) : [];
    document.querySelectorAll('[data-open-dialog="collection-create"]').forEach(button => button.addEventListener('click', () => {
        create?.querySelectorAll('[data-collection-kind]').forEach(label => { label.hidden = !defaultKinds.includes(label.dataset.collectionKind); });
        const radio = create?.querySelector(`[data-collection-kind="${defaultKinds[0]}"] input`); if (radio) radio.checked = true;
    }));
    document.querySelectorAll('[data-collection-create]').forEach(button => button.addEventListener('click', () => {
        const radio = create?.querySelector(`input[name="kind"][value="${button.dataset.collectionCreate}"]`);
        create?.querySelectorAll('[data-collection-kind]').forEach(label => { label.hidden = label.dataset.collectionKind !== button.dataset.collectionCreate; });
        if (radio) radio.checked = true;
        create?.showModal(); create?.querySelector('input[name="name"]')?.focus();
    }));
    document.querySelector('[data-collection-print]')?.addEventListener('click', () => window.print());
    const form = document.getElementById('collection-editor');
    const configNode = document.getElementById('collection-config');
    if (!form || !configNode) return;
    const config = JSON.parse(configNode.textContent);
    form.querySelectorAll('input[type=color]').forEach(input => enhanceColorInput(input,{palette:config.brandColors||[],sampleSources:()=>colorSampleSources(null,[{label:'Form Logo',image:form.querySelector('[data-doc=logo]')?.value},...Object.values(config.brandLogos||{})])}));
    let model = structuredClone(config.document);
    model.variants = [];
    const brandLogo = form.querySelector('[data-collection-brand-logo]');
    const applyBrandLogo = () => {
        const image = brandLogo.value === 'none' ? '' : config.brandLogos?.[brandLogo.value]?.image;
        if (typeof image === 'string') form.querySelector('[data-doc="logo"]').value = image;
    };
    brandLogo?.addEventListener('input', applyBrandLogo);
    brandLogo?.addEventListener('change', applyBrandLogo);
    const frame = document.querySelector('[data-collection-preview]');
    const status = document.querySelector('[data-collection-preview-status]');
    const hidden = form.querySelector('[data-collection-document]');
    const saveButtons = Array.from(document.querySelectorAll('[data-collection-save]')).filter(button => button.form === form);
    const unsavedStatus = document.getElementById('collection-unsaved-status');
    let savedDraft = null, savedName = '', wasDirty = null;
    const embedCode = form.querySelector('[data-collection-embed-code]');
    const embedCopy = form.querySelector('[data-copy-collection-embed]');
    const embedStatus = form.querySelector('[data-collection-embed-status]');
    const updateInstallation = () => {
        if (!embedCode) return;
        embedCode.value = collectionEmbedCode(config.publicUrl, config.kind === 'embedded' ? model : {});
        const ready = config.canManage && config.state === 'published' && !config.publishPending && !config.recoveredDraft && hidden.value === savedDraft;
        embedCopy.disabled = !ready;
        embedStatus.textContent = ready ? 'Published installation code is ready to copy.' : 'Publish the current design before copying its installation code.';
    };
    const updateDirty = () => {
        updateInstallation();
        if (!config.canManage || savedDraft === null) return;
        const dirty = Boolean(config.recoveredDraft) || hidden.value !== savedDraft || form.elements.namedItem('name').value !== savedName;
        saveButtons.forEach(button => button.classList.toggle('collection-save-unsaved', dirty));
        if (unsavedStatus && dirty !== wasDirty) {
            const scope = config.kind === 'preferences' ? 'preference' : 'form';
            unsavedStatus.textContent = dirty ? `Unsaved ${scope} changes.` : `All ${scope} changes saved.`;
        }
        wasDirty = dirty;
    };
    let timer, request, sequence = 0, removeLogoButton = null;
    const readLines = value => value.split('\n').map(s => s.trim()).filter(Boolean);
    const sync = () => {
        form.querySelectorAll('[data-doc]').forEach(input => { model[input.dataset.doc] = input.type === 'checkbox' ? input.checked : input.type === 'number' ? Number(input.value) : input.value; });
        form.querySelectorAll('[data-embed-option]').forEach(input => { model.embedded[input.dataset.embedOption] = input.type === 'checkbox' ? input.checked : input.value; });
        form.querySelectorAll('[data-field-label]').forEach(label => {
            const key = label.closest('[data-field]').dataset.field;
            if (model.labels[key]) label.textContent = model.labels[key];
        });
        form.querySelectorAll('[data-doc-message]').forEach(input => { model.messages[input.dataset.docMessage] = input.value; });
        const footerText = form.querySelector('[data-doc-message="powered"]');
        if (footerText) footerText.required = model.show_footer;
        if (brandLogo) brandLogo.value = model.logo ? Object.keys(config.brandLogos).find(key => config.brandLogos[key].image === model.logo) || '' : 'none';
        if (removeLogoButton) removeLogoButton.hidden = !model.logo;
        const font=form.querySelector('[data-collection-font]')?.value;
        if(font==='brand')Object.assign(model,{font:config.brandFont.font,web_font:config.brandFont.data,web_font_name:config.brandFont.name});
        else if(font&&font!=='saved-brand')Object.assign(model,{font,web_font:'',web_font_name:''});
        form.querySelectorAll('[data-doc-lines]').forEach(input => { model[input.dataset.docLines] = readLines(input.value); });
        model.advanced ||= {enabled:false,pages:{}};
        model.advanced.enabled = Boolean(form.querySelector('[data-advanced-enabled]')?.checked);
        form.querySelectorAll('[data-advanced-page]').forEach(input => { model.advanced.pages[input.dataset.advancedPage] = input.value; });
        const arrayKeys = new Set(Array.from(form.querySelectorAll('[data-doc-array]'), el => el.dataset.docArray));
        arrayKeys.forEach(key => { model[key] = Array.from(form.querySelectorAll(`[data-doc-array="${key}"]:checked`), el => Number(el.value)); });
        const fields = Array.from(form.querySelectorAll('[data-field]'));
        if (fields.length) {
            const editable = new Set(fields.map(row => row.dataset.field));
            // Preserve saved audience fields that are no longer offered in the editor.
            const retained = new Set(model.fields.filter(key => !editable.has(key)));
            const retainedRequired = model.required.filter(key => !editable.has(key));
            const visible = fields.filter(row => row.querySelector('[data-field-visible]').checked).map(row => row.dataset.field);
            let index = 0;
            const ordered = model.fields.filter(key => retained.has(key) || visible.includes(key)).map(key => retained.has(key) ? key : visible[index++]);
            model.fields = [...ordered, ...visible.slice(index)];
            model.required = [...fields.filter(row => row.querySelector('[data-field-required]').checked).map(row => row.dataset.field), ...retainedRequired];
        }
        form.querySelectorAll('[data-popup]').forEach(input => { model.popup[input.dataset.popup] = input.type === 'number' ? Number(input.value) : input.value; });
        form.querySelectorAll('[data-popup-lines]').forEach(input => { model.popup[input.dataset.popupLines] = readLines(input.value); });
        const countries = form.querySelector('[data-popup-countries]'); if (countries) model.popup.countries = Array.from(countries.selectedOptions, option => option.value);
        hidden.value = JSON.stringify(model); updateDirty();
    };
    const preview = async () => {
        if (config.previewOnly) return;
        sync(); request?.abort(); request = new AbortController(); const current = ++sequence;
        const data = new FormData(form); data.set('action', 'collection_preview');data.set('screen', document.querySelector('[data-preview-screen]')?.value || 'signup');data.set('preview_nonce', config.previewNonce);
        // Read-only editors disable form inputs; preview still needs its document and token.
        data.set('document_json', hidden.value);data.set('id', String(config.id));
        const csrf = form.elements.namedItem('csrf_token');if(csrf)data.set('csrf_token', csrf.value);
        status.textContent = 'Updating…';
        try {
            const response = await fetch(location.href, {method:'POST', body:data, signal:request.signal, credentials:'same-origin', headers:{Accept:'application/json'}});
            if (!response.headers.get('Content-Type')?.includes('application/json')) throw new Error('Sign in to MessageMonkey in another tab, then try again. Your draft is still open here.');
            const result = await response.json();
            if (current !== sequence) return;
            if (!response.ok || result.error) throw new Error(result.error || 'Preview unavailable.');
            frame.srcdoc = result.html; status.textContent = '';
        } catch (error) { if (error.name !== 'AbortError' && current === sequence) status.textContent = error.message || 'Preview unavailable. Save your work and try again.'; }
    };
    const previewTools = () => {
        if (!config.canManage || config.previewOnly) return;
        const doc = frame.contentDocument;
        if (!doc?.body) return;
        const decorate = (block, label, remove) => {
            block.classList.add('collection-editable-block'); block.tabIndex = 0;
            block.setAttribute('role', 'group'); block.setAttribute('aria-label', label);
            const button = doc.createElement('button'); button.type = 'button'; button.className = 'collection-block-remove';
            button.textContent = '×'; button.title = `Remove ${label}`; button.setAttribute('aria-label', `Remove ${label}`);
            button.addEventListener('click', event => { event.preventDefault(); event.stopPropagation(); remove(); block.remove(); });
            block.addEventListener('click', event => {
                event.preventDefault();
                doc.querySelectorAll('.collection-editable-block.is-selected').forEach(other => other.classList.remove('is-selected'));
                block.classList.add('is-selected');
            });
            block.addEventListener('keydown', event => { if (event.target === block && event.key === 'Enter') { event.preventDefault(); button.focus(); } });
            block.append(button);
        };
        const resizeImage = (block, image, label, save) => {
            if (!image.complete || !image.naturalWidth) {
                image.addEventListener('load', () => { resizeImage(block, image, label, save); }, {once:true});
                return;
            }
            const isLogo = image.classList.contains('logo');
            const alignment = isLogo ? 'center' : block.dataset.imageAlign || 'left';
            block.classList.add('collection-image-block');
            if (isLogo) block.classList.add('collection-logo-block');
            const handle = doc.createElement('button'); handle.type = 'button'; handle.className = 'collection-image-resize';
            handle.textContent = alignment === 'right' ? '↙' : '↘'; handle.title = 'Drag to resize. Arrow keys adjust by 10 pixels.';
            handle.setAttribute('role', 'slider'); handle.setAttribute('aria-label', `Resize ${label}`);
            handle.setAttribute('aria-valuemin', '40'); handle.setAttribute('aria-orientation', 'horizontal');
            const parentStyle = doc.defaultView.getComputedStyle(block.parentElement);
            const maxWidth = () => Math.max(40, Math.min(1200, block.parentElement.clientWidth - parseFloat(parentStyle.paddingLeft) - parseFloat(parentStyle.paddingRight)));
            const clamp = value => Math.max(40, Math.min(Math.floor(maxWidth()), Math.round(value)));
            const paint = value => {
                block.style.width = `${value}px`; image.style.width = '100%'; image.style.maxWidth = '100%'; image.style.height = 'auto'; image.style.maxHeight = 'none';
                handle.setAttribute('aria-valuemax', String(Math.floor(maxWidth())));
                handle.setAttribute('aria-valuenow', String(value)); handle.setAttribute('aria-valuetext', `${Math.round(value)} pixels wide`);
            };
            paint(image.getBoundingClientRect().width);
            let drag = null;
            handle.addEventListener('pointerdown', event => {
                if (event.button !== 0 || !event.isPrimary) return;
                event.preventDefault(); event.stopPropagation(); clearTimeout(timer); request?.abort(); ++sequence;
                block.classList.add('is-selected'); handle.focus();
                drag = {id:event.pointerId, x:event.clientX, y:event.clientY, width:image.getBoundingClientRect().width};
                handle.setPointerCapture(event.pointerId);
            });
            handle.addEventListener('pointermove', event => {
                if (!drag || drag.id !== event.pointerId) return;
                const horizontal = (event.clientX - drag.x) * (alignment === 'center' ? 2 : alignment === 'right' ? -1 : 1);
                const vertical = (event.clientY - drag.y) * image.naturalWidth / image.naturalHeight;
                paint(clamp(drag.width + (Math.abs(horizontal) >= Math.abs(vertical) ? horizontal : vertical)));
            });
            const finish = (event, cancelled = false) => {
                if (!drag || drag.id !== event.pointerId) return;
                const startWidth = drag.width, width = Number(handle.getAttribute('aria-valuenow')); drag = null;
                if (handle.hasPointerCapture(event.pointerId)) handle.releasePointerCapture(event.pointerId);
                if (cancelled) paint(startWidth);
                else if (Math.round(startWidth) !== width) { save(width); changed(); }
            };
            handle.addEventListener('pointerup', event => finish(event));
            handle.addEventListener('pointercancel', event => finish(event, true));
            handle.addEventListener('lostpointercapture', event => finish(event, true));
            handle.addEventListener('keydown', event => {
                const delta = {ArrowLeft:-10, ArrowDown:-10, ArrowRight:10, ArrowUp:10}[event.key];
                if (!delta) return;
                event.preventDefault(); event.stopPropagation(); const width = clamp(image.getBoundingClientRect().width + delta);
                paint(width); save(width); changed();
            });
            block.append(handle);
        };
        const logo = doc.querySelector('img.logo');
        if (logo) {
            const block = doc.createElement('div'); logo.before(block); block.append(logo);
            decorate(block, 'logo', () => { form.querySelector('[data-doc="logo"]').value = ''; model.logo = ''; changed(); });
            resizeImage(block, logo, 'logo', width => {
                model.logo_width = width; model.logo_resized = true;
                form.querySelector('[data-doc="logo_width"]').value = width;
            });
        }
        doc.querySelectorAll('[data-collection-section]').forEach(block => {
            const section = model.sections[Number(block.dataset.collectionSection)];
            if (!section) return;
            decorate(block, `${section.type} section`, () => {
                const index = model.sections.indexOf(section);
                if (index < 0) return;
                model.sections.splice(index, 1); renderList('sections'); changed();
            });
            const image = block.querySelector('img.section-image');
            if (image) resizeImage(block, image, 'image section', width => { section.width = width; renderList('sections'); });
        });
    };
    const preparePreview = () => {
        const doc = frame.contentDocument;
        if (!doc) return;
        doc.documentElement.style.overscrollBehavior = 'contain';
        initializeInputModality(doc);
        if (!doc.documentElement.hasAttribute('data-disable-date-picker')) window.DnrDatePickers?.initialize(doc);
        initializeAddressInputs(doc);
        if (doc.documentElement.dataset.phoneInputs !== 'native') phoneInputs.initializePhoneInputs(doc);
    };
    frame.addEventListener('load', () => { preparePreview(); previewTools(); });
    if (frame.contentDocument?.readyState === 'complete') preparePreview();
    const changed = () => { sync(); clearTimeout(timer); timer = setTimeout(preview, 300); queueMicrotask(record); };
    const inputChanged = event => { if (event.target.matches('[data-doc="logo_width"]')) model.logo_resized = true; changed(); };
    form.addEventListener('input', inputChanged); form.addEventListener('change', inputChanged);
    form.addEventListener('submit', () => { clearTimeout(timer); sync(); });
    document.querySelector('#collection-publish form')?.addEventListener('submit', event => {
        if (!form.checkValidity()) {
            event.preventDefault(); document.getElementById('collection-publish').close(); form.reportValidity(); return;
        }
        clearTimeout(timer); sync();
        if (form.querySelector('[data-doc-lines="origins"]') && model.origins.length === 0) {
            event.preventDefault(); document.getElementById('collection-publish').close();
            showOriginsError('Add the HTTPS website origin before publishing this form.'); return;
        }
        event.currentTarget.elements.document_json.value = hidden.value;
        event.currentTarget.elements.name.value = form.elements.name.value;
        event.currentTarget.elements.version.value = form.elements.version.value;
    });
    let selectedTab = config.kind === 'survey' ? 'questions' : 'design';
    const selectTab = tab => {
        selectedTab = tab;
        form.scrollTop = 0;
        if(config.kind === 'survey'){const title=document.querySelector('.audience-page-heading h1');if(title)title.textContent=({questions:'Add Questions',design:'Design Survey',setup:'Survey Details',publish:'Share Your Survey'})[tab]||'Survey';const next=document.querySelector('[data-survey-next]'), publish=document.querySelector('[data-survey-publish]');if(next){next.hidden=tab==='publish';next.textContent=tab==='questions'?'Continue to Design':tab==='design'?'Continue to Details':'Continue to Share';}if(publish)publish.hidden=tab!=='publish';}
        const railTab = tab;
        document.querySelector('[data-collection-builder]').classList.toggle('survey-questions-active', config.kind === 'survey' && tab === 'questions');
        if (tab === 'outline') tab = 'design';
        form.querySelectorAll('[data-collection-tab]').forEach(button => button.setAttribute('aria-pressed', String(button.dataset.collectionTab === tab)));
        form.querySelectorAll('[data-collection-panel]').forEach(panel => { panel.hidden = panel.dataset.collectionPanel !== tab; });
        document.querySelectorAll('[data-collection-rail]').forEach(button => button.setAttribute('aria-pressed', String(button.dataset.collectionRail === railTab)));
    };
    document.querySelector('[data-survey-next]')?.addEventListener('click',()=>selectTab(selectedTab==='questions'?'design':selectedTab==='design'?'setup':'publish'));
    form.querySelectorAll('[data-collection-tab]').forEach(button => button.addEventListener('click', () => selectTab(button.dataset.collectionTab)));
    document.querySelectorAll('[data-collection-rail]').forEach(button => button.addEventListener('click', () => {
        selectTab(button.dataset.collectionRail);
        if (button.dataset.collectionRail === 'outline') form.querySelector('[data-collection-fields]')?.scrollIntoView({block:'center'});
    }));
    form.addEventListener('invalid', event => {
        const panel = event.target.closest('[data-collection-panel]');
        if (panel) selectTab(panel.dataset.collectionPanel);
        let parent = event.target.parentElement;
        while (parent && parent !== form) { if (parent.tagName === 'DETAILS') parent.open = true; parent = parent.parentElement; }
    }, true);
    const previewPanel = frame.closest('.collection-preview');
    const previewButton = document.querySelector('[data-collection-focus-preview]');
    const previewReturn = previewPanel.querySelector('[data-collection-back-to-editing]');
    const builder = form.closest('.collection-builder');
    // Mobile tabs and the device controls share the same preview transition.
    const showPreview = enabled => {
        if (builder?.hasAttribute('data-mm-editor')) {
            builder.dispatchEvent(new CustomEvent('collection-pane', {detail:enabled ? 'second' : 'first'}));
        }
        form.classList.toggle('preview-hidden', enabled);
        previewPanel.classList.toggle('preview-focus', enabled);
        if (previewButton) {
            previewButton.textContent = enabled ? 'Back to Editing' : 'Preview';
            previewButton.setAttribute('aria-pressed', String(enabled));
        }
        if (previewReturn) previewReturn.hidden = !enabled || Boolean(previewButton?.getClientRects().length);
    };
    builder?.addEventListener('collection-mode', event => showPreview(event.detail === 'second'));
    form.addEventListener('invalid', () => showPreview(false), true);
    previewButton?.setAttribute('aria-pressed', 'false');
    previewButton?.setAttribute('aria-controls', frame.id);
    previewButton?.addEventListener('click', () => showPreview(!form.classList.contains('preview-hidden')));
    previewReturn?.addEventListener('click', () => {
        showPreview(false);
        document.querySelector('[data-collection-device][aria-pressed=true]')?.focus();
    });
    const origins = form.querySelector('[data-doc-lines="origins"]');
    const originsError = form.querySelector('[data-collection-origins-error]');
    const showOriginsError = message => {
        if (!origins || !originsError) return;
        showPreview(false); selectTab('setup');
        originsError.textContent = message; originsError.hidden = false;
        origins.setAttribute('aria-invalid', 'true');
        origins.setAttribute('aria-describedby', 'collection-origins-help collection-origins-error');
        const label = origins.closest('label');
        form.scrollTop += label.getBoundingClientRect().top - form.getBoundingClientRect().top - 24;
        origins.focus({preventScroll:true});
        if (builder?.hasAttribute('data-mm-editor')) label.scrollIntoView({block:'center'});
    };
    origins?.addEventListener('input', () => {
        origins.removeAttribute('aria-invalid'); origins.setAttribute('aria-describedby', 'collection-origins-help');
        originsError.hidden = true; originsError.textContent = '';
    });
    document.querySelectorAll('[data-collection-device]').forEach(button => button.addEventListener('click', () => {
        document.querySelectorAll('[data-collection-device]').forEach(b => b.setAttribute('aria-pressed', String(b === button)));
        frame.classList.toggle('mobile', button.dataset.collectionDevice === 'mobile');
        if (getComputedStyle(previewPanel).display === 'none') showPreview(true);
    }));
    initializeCollectionFieldOrder(form.querySelector('[data-collection-fields]'), config.canManage, changed);
    form.querySelectorAll('[data-field-required]').forEach(box => box.addEventListener('change', () => { if (box.checked) box.closest('[data-field]').querySelector('[data-field-visible]').checked = true; }));
    const el = (tag, text, className) => { const node = document.createElement(tag); if (['form', 'input', 'textarea'].includes(tag)) node.setAttribute('autocomplete', 'off'); if (text) node.textContent = text; if (className) node.className = className; return node; };
    const control = (card, label, value, change, type = 'text', choices = []) => {
        const wrap = el('label', label); const input = el(type === 'select' ? 'select' : type === 'textarea' ? 'textarea' : 'input');
        if (type === 'select') choices.forEach(([key, title]) => { const option = el('option', title); option.value = key; input.append(option); });
        else if (type !== 'textarea') input.type = type;
        if (type === 'checkbox') input.checked = Boolean(value); else input.value = String(value ?? '');
        input.addEventListener(type === 'select' || type === 'checkbox' ? 'change' : 'input', () => { change(type === 'checkbox' ? input.checked : input.value); changed(); });
        wrap.append(input); card.append(wrap); return input;
    };
    const lists = {
        questions: form.querySelector('[data-question-list]'), sections: form.querySelector('[data-section-list]'),
        variants: form.querySelector('[data-variant-list]'), quiz: form.querySelector('[data-quiz-list]')
    };
    const api = async (action, values = {}, file = null) => {
        const data = new FormData(); data.set('action', action); data.set('csrf_token', form.querySelector('[name="csrf_token"]').value);
        Object.entries(values).forEach(([key, value]) => data.set(key, String(value)));
        if (file) data.set('image', file);
        const response = await fetch(location.href, {method:'POST', body:data, credentials:'same-origin', headers:{Accept:'application/json'}});
        if (!response.headers.get('Content-Type')?.includes('application/json')) throw new Error('Sign in to MessageMonkey in another tab, then try again. Your draft is still open here.');
        const result = await response.json(); if (!response.ok || result.error) throw new Error(result.error || 'Unable to load the image.'); return result;
    };
    form.querySelector('[data-collection-tag-create]')?.addEventListener('click', async event => {
        const button = event.currentTarget, input = form.querySelector('[data-collection-tag-name]'), feedback = form.querySelector('[data-collection-tag-status]');
        button.disabled = true; feedback.textContent = '';
        try {
            const tag = await api('collection_new_tag', {tag_name: input.value});
            const list = form.querySelector('[data-collection-tags]');
            let checkbox = list.querySelector(`input[value="${Number(tag.id)}"]`);
            if (!checkbox) {
                const label = el('label', '', 'audience-check'); checkbox = el('input'); checkbox.type = 'checkbox';
                checkbox.dataset.docArray = 'tag_ids'; checkbox.value = String(tag.id);
                label.append(checkbox, document.createTextNode(tag.name)); list.append(label);
            }
            checkbox.checked = true; input.value = ''; feedback.textContent = 'Tag added.'; changed();
        } catch (error) { feedback.textContent = error.message; }
        finally { button.disabled = false; }
    });
    embedCopy?.addEventListener('click', async () => {
        if (embedCopy.disabled) return;
        try { await navigator.clipboard.writeText(embedCode.value); embedStatus.textContent = 'Installation code copied.'; }
        catch { embedCode.focus(); embedCode.select(); embedStatus.textContent = 'Select and copy this installation code.'; }
    });
    const imageDialog = document.getElementById('collection-images'); let chooseImage = null; let imagePage = 1; let imageSize = 25; let imageLoad = 0;
    const loadImages = async () => {
        const current = ++imageLoad;
        const feedback = imageDialog.querySelector('[data-collection-image-status]'); feedback.textContent = 'Loading…';
        try {
            const search = imageDialog.querySelector('[data-collection-image-search]').value;
            const result = await api('collection_library', {search, page:imagePage, per_page:imageSize});
            if (current !== imageLoad) return;
            imageDialog.querySelector('[data-collection-image-find]').dispatchEvent(new CustomEvent('search-applied', {detail:search.trim()}));
            imagePage = result.page;
            const list = imageDialog.querySelector('[data-collection-image-list]'); list.replaceChildren();
            const previews = result.items.map(item => {
                const button = el('button', '', 'collection-image-card'); button.type = 'button'; button.setAttribute('aria-label', item.name);
                const preview = el('span', 'Loading Preview…', 'collection-image-preview');
                button.append(preview, el('span', item.name, 'collection-image-name'));
                button.addEventListener('click', async () => {
                    button.disabled = true;
                    try { const image = await api('collection_library_image', {image_id:item.id}); chooseImage?.(image.image); imageDialog.close(); }
                    catch (error) { feedback.textContent = error.message; }
                    finally { button.disabled = false; }
                });
                list.append(button);
                return async () => {
                    if (current !== imageLoad || !button.isConnected || !imageDialog.open) return;
                    try {
                        const image = await api('collection_library_image', {image_id:item.id});
                        if (!button.isConnected) return;
                        const thumbnail = el('img'); thumbnail.alt = ''; thumbnail.decoding = 'async';
                        thumbnail.addEventListener('error', () => { preview.textContent = 'Preview Unavailable'; }, {once:true});
                        thumbnail.src = image.image; preview.replaceChildren(thumbnail);
                    } catch { if (button.isConnected) preview.textContent = 'Preview Unavailable'; }
                };
            });
            const loadPreviews = async () => {
                for (let index = 0; index < previews.length; index += 4) await Promise.all(previews.slice(index, index + 4).map(load => load()));
            };
            loadPreviews(); feedback.textContent = result.items.length ? '' : 'No images found.';
            renderAudiencePagination(imageDialog.querySelector('[data-collection-image-pages]'), {total:result.total,page:imagePage,pageSize:imageSize,label:'Image Library Pages',onChange:({page,pageSize})=>{imagePage=page;imageSize=pageSize;loadImages();}});
        } catch (error) { if (current === imageLoad) feedback.textContent = error.message || 'Images are unavailable.'; }
    };
    imageDialog.querySelector('[data-collection-image-find]').addEventListener('click', () => { imagePage = 1; loadImages(); });
    imageDialog.querySelector('[data-collection-image-clear]').addEventListener('click', event => { event.preventDefault();imagePage = 1;loadImages(); });
    const imageButtons = (card, apply) => {
        const row = el('div', '', 'collection-image-buttons'); const browse = el('button', 'Browse Images'); browse.dataset.button = 'secondary'; browse.type = 'button';
        browse.addEventListener('click', () => { chooseImage = apply; imagePage = 1; imageDialog.showModal(); loadImages(); });
        const uploadLabel = el('label', 'Upload Image'); const upload = el('input'); upload.type = 'file'; upload.accept = 'image/png,image/jpeg,image/webp';upload.dataset.fileMaxBytes='1000000';
        upload.addEventListener('change', async () => {
            if (!upload.files?.[0]) return; status.textContent = 'Uploading…';
            try { const result = await api('collection_image', {}, upload.files[0]); apply(result.image); status.textContent = ''; } catch (error) { status.textContent = error.message || 'Unable to upload this image.'; }
        }); uploadLabel.append(upload); row.append(browse, uploadLabel); card.append(row);enhanceAudienceFileInput(upload,{help:'PNG, JPEG or WebP · up to 1 MB'});
    };
    const renderList = key => {
        const list = lists[key]; if (!list) return; list.replaceChildren();
        model[key].forEach((item, index) => {
            const card = el('div', '', 'collection-item'); const head = el('div', '', 'collection-list-head');
            card.draggable = true;
            card.addEventListener('dragstart', event => { event.dataTransfer.setData('text/plain', key + ':' + index); event.dataTransfer.effectAllowed = 'move'; });
            card.addEventListener('dragover', event => { event.preventDefault(); event.dataTransfer.dropEffect = 'move'; });
            card.addEventListener('drop', event => { event.preventDefault(); const [source, from] = event.dataTransfer.getData('text/plain').split(':'); const n = Number(from); if (source !== key || !Number.isInteger(n) || n < 0 || n >= model[key].length) return; const [item] = model[key].splice(n, 1); model[key].splice(index, 0, item); renderList(key); changed(); });
            head.append(el('strong', `${key === 'questions' ? 'Question' : key === 'sections' ? 'Section' : key === 'variants' ? 'Variation' : 'Quiz Choice'} ${index + 1}`));
            const handle = createReorderHandle(`Reorder ${key === 'questions' ? 'question' : key === 'sections' ? 'section' : 'quiz choice'} ${index + 1}`);
            wireReorderHandle({handle,item:card,list,onMove:(from,to)=>{
                const [moved] = model[key].splice(from,1);model[key].splice(to,0,moved);renderList(key);changed();
                lists[key].children[to]?.querySelector('.mm-reorder-handle')?.focus();
            }});
            head.prepend(handle);
            const removeItem = el('button','×');removeItem.type='button';removeItem.setAttribute('aria-label',`Remove ${index + 1}`);
            removeItem.addEventListener('click',()=>{model[key].splice(index,1);renderList(key);changed();});head.append(removeItem);
            card.append(head);
            if (key === 'questions') {
                card.classList.add('collection-question');
                const main = el('div', '', 'collection-question-main'), inspector = el('aside', '', 'collection-question-settings');card.append(main, inspector);
                control(main, 'What would you like to ask?', item.label, value => { item.label = value; }).required = true;
                control(inspector, 'Section Type', item.type, value => { item.type = value; renderList(key); }, 'select', [['radio','Radio Buttons'],['checkboxes','Checkboxes'],['text','Open text'],['range','Range (1–10)'],['dropdown','Dropdown'],['email','Email'],['contact','Contact information'],['content','Content block']]);
                control(inspector, 'Required', item.required, value => { item.required = value; }, 'checkbox');
                if (['radio','checkboxes','dropdown'].includes(item.type)) {
                    control(inspector, 'Allow an “Other” Answer', item.other, value => { item.other = value; }, 'checkbox');
                    const options = el('div', '', 'collection-answer-options');main.append(options);
                    item.options.forEach((option, optionIndex) => {
                        const row = el('div', '', 'collection-answer-option');options.append(row);
                        const input = control(row, 'Option Value', option, value => { const previous=item.options[optionIndex];item.options[optionIndex]=value;if(item.answer_tags?.[previous]){item.answer_tags[value]=item.answer_tags[previous];delete item.answer_tags[previous];} });
                        const add = () => { if(item.options.length>=30)return;item.options.splice(optionIndex+1,0,'New option');renderList(key);changed();lists.questions.children[index].querySelectorAll('.collection-answer-option input')[optionIndex+1]?.focus(); };
                        const remove = () => { if(item.options.length<=2)return;delete item.answer_tags?.[item.options[optionIndex]];item.options.splice(optionIndex,1);renderList(key);changed(); };
                        for(const [text,label,action] of [['−','Remove question option',remove],['＋','Add question option',add]]){const button=el('button',text);button.type='button';button.setAttribute('aria-label',label);button.addEventListener('click',action);row.append(button);}
                        input.addEventListener('keydown',event=>{if(event.key==='Enter'){event.preventDefault();add();}else if(event.key==='Backspace'&&!input.value&&item.options.length>2){event.preventDefault();remove();}});
                    });
                    main.append(el('p','Tip: Add or remove options using Enter and Backspace.','audience-help'));
                    if(config.tags?.length){const tagging=el('details');tagging.append(el('summary','Manage Tagging'));inspector.append(tagging);item.options.forEach(option=>{const label=el('label',option), select=el('select');select.multiple=true;select.setAttribute('aria-label',`Tags for ${option}`);config.tags.forEach(tag=>{const choice=el('option',tag.name);choice.value=String(tag.id);choice.selected=(item.answer_tags?.[option]||[]).includes(Number(tag.id));select.append(choice);});select.addEventListener('change',()=>{item.answer_tags||={};item.answer_tags[option]=[...select.selectedOptions].map(o=>Number(o.value));changed();});label.append(select);tagging.append(label);});tagging.append(el('p','Tags apply only to verified recipients using their private email link.','audience-help'));}
                }
                const duplicate=el('button','Duplicate Question');duplicate.dataset.button='secondary';duplicate.type='button';duplicate.addEventListener('click',()=>{if(model.questions.length>=30)return;const copy=structuredClone(item);copy.id='q'+crypto.randomUUID().replaceAll('-','').slice(0,20);model.questions.splice(index+1,0,copy);renderList(key);changed();});inspector.append(duplicate);
                const remove=el('button','Delete Question','danger-text');remove.type='button';remove.addEventListener('click',()=>{model.questions.splice(index,1);renderList(key);changed();});inspector.append(remove);
            } else if (key === 'sections') {
                control(card, 'Section Type', item.type, value => { item.type = value; renderList(key); }, 'select', [['heading','Heading'],['text','Text'],['image','Image'],['button','Button'],['divider','Divider']]);
                if (item.type !== 'divider') control(card, item.type === 'image' ? 'Alternative Text' : 'Text', item.text, value => { item.text = value; }, 'textarea');
                if (['image','button'].includes(item.type)) {
                    const urlInput = control(card, 'HTTPS Address', item.url, value => { item.url = value; }, 'url');
                    if (item.type === 'image') {
                        imageButtons(card, value => { item.url = value; urlInput.value = value; changed(); });
                        const width = control(card, 'Image Width (Pixels)', item.width ?? '', value => {
                            if (value === '') delete item.width; else item.width = Number(value);
                        }, 'number');
                        width.min = '40'; width.max = '1200'; width.step = '1'; width.placeholder = 'Automatic';
                        control(card, 'Image Alignment', item.align ?? 'left', value => { item.align = value; }, 'select', [['left','Left'],['center','Center'],['right','Right']]);
                    }
                }
            } else if (key === 'variants') {
                ['title','intro','button'].forEach(prop => control(card, prop === 'title' ? 'Heading' : prop === 'intro' ? 'Introduction' : 'Button Label', item[prop], value => { item[prop] = value; }));
            } else {
                control(card, 'Choice', item.label, value => { item.label = value; });
                control(card, 'Outcome Message', item.outcome, value => { item.outcome = value; }, 'textarea');
            }
            list.append(card);
        });
    };
    Object.keys(lists).forEach(renderList);
    const logoInput = form.querySelector('[data-doc="logo"]');
    const setLogo = value => { logoInput.value = value; model.logo = value; changed(); };
    if (logoInput) {
        const style = logoInput.closest('details'); imageButtons(style, setLogo);
        removeLogoButton = el('button', '× Remove logo'); removeLogoButton.type = 'button'; removeLogoButton.dataset.button = 'destructive'; removeLogoButton.hidden = !model.logo;
        removeLogoButton.addEventListener('click', () => setLogo('')); style.querySelector('.collection-image-buttons').append(removeLogoButton);
        form.querySelectorAll('[data-collection-insert-logo]').forEach(button => button.addEventListener('click', () => setLogo(config.brandLogos[button.dataset.collectionInsertLogo].image)));
    }
    form.querySelector('[data-add-question]')?.addEventListener('click', () => { if (model.questions.length >= 30) return; model.questions.push({id:'q'+Date.now().toString(36),type:'radio',label:'New Question',required:false,options:['Option 1','Option 2']}); renderList('questions'); changed(); });
    form.querySelector('[data-add-section]')?.addEventListener('click', () => { if (model.sections.length >= 30) return; model.sections.push({type:'text',text:'Add your message here.',url:''}); renderList('sections'); changed(); });
    form.querySelector('[data-add-variant]')?.addEventListener('click', () => { if (model.variants.length >= 2) return; model.variants.push({title:model.title,intro:model.intro,button:model.button}); renderList('variants'); changed(); });
    form.querySelector('[data-add-quiz]')?.addEventListener('click', () => { if (model.quiz.length >= 10) return; model.quiz.push({label:'New Choice',outcome:'Thank you for sharing your interest.'}); renderList('quiz'); changed(); });
    form.querySelectorAll('[data-add-field]').forEach(button => button.addEventListener('click', () => {
        const row = form.querySelector(`[data-field="${button.dataset.addField}"]`); if (!row) return;
        row.querySelector('[data-field-visible]').checked = true; selectTab('design'); row.scrollIntoView({block:'center'}); changed();
    }));
    form.querySelectorAll('[data-add-layout]').forEach(button => button.addEventListener('click', () => {
        if (model.sections.length >= 30) return;
        model.sections.push({type:button.dataset.addLayout,text:button.dataset.addLayout === 'divider' ? '' : 'Add your message here.',url:''});
        renderList('sections'); selectTab('design'); const list = lists.sections; if (list) { list.closest('details').open = true; list.lastElementChild?.scrollIntoView({block:'center'}); } changed();
    }));
    form.querySelector('[data-add-survey-question]')?.addEventListener('click', () => { form.querySelector('[data-add-question]')?.click(); selectTab('design'); });
    document.querySelector('[data-preview-screen]')?.addEventListener('change', preview);
    selectTab(config.kind === 'survey' ? 'questions' : 'design');
    sync();
    savedDraft = hidden.value; savedName = form.elements.namedItem('name').value; updateDirty();
    const history = [JSON.stringify(model)]; let historyIndex = 0; let restoring = false;
    const undo = document.querySelector('[data-collection-undo]'); const redo = document.querySelector('[data-collection-redo]');
    const record = () => {
        if (restoring) return; sync(); const value = JSON.stringify(model);
        if (history[historyIndex] !== value) { history.splice(historyIndex + 1); history.push(value); while (history.length > 1 && (history.length > 30 || history.reduce((total, item) => total + item.length, 0) > 8000000)) history.shift(); historyIndex = history.length - 1; }
        if (undo) undo.disabled = historyIndex <= 0; if (redo) redo.disabled = historyIndex >= history.length - 1;
    };
    form.addEventListener('input', record); form.addEventListener('change', record);
    const restore = index => {
        if (index < 0 || index >= history.length) return; restoring = true; historyIndex = index; model = JSON.parse(history[index]);
        form.querySelectorAll('[data-doc]').forEach(input => { if(input.type==='checkbox')input.checked=model[input.dataset.doc];else input.value=model[input.dataset.doc];if(input.type==='color')input.dispatchEvent(new Event('change')); });
        form.querySelector('[data-doc="close_at"]')?.dispatchEvent(new Event('date-picker:refresh'));
        if (config.kind === 'embedded' && model.width === 0) form.querySelector('[data-doc="width"]').value = '';
        form.querySelectorAll('[data-embed-option]').forEach(input => { if(input.type==='checkbox')input.checked=model.embedded[input.dataset.embedOption];else input.value=model.embedded[input.dataset.embedOption]; });
        form.querySelectorAll('[data-doc-message]').forEach(input => { input.value = model.messages[input.dataset.docMessage]; });
        const font=form.querySelector('[data-collection-font]');if(font)font.value=model.web_font?(model.web_font===config.brandFont?.data?'brand':'saved-brand'):model.font;
        form.querySelectorAll('[data-advanced-page]').forEach(input => { input.value = model.advanced.pages[input.dataset.advancedPage] || ''; });
        const advanced = form.querySelector('[data-advanced-enabled]');if(advanced)advanced.checked=Boolean(model.advanced.enabled);
        form.querySelectorAll('[data-doc-lines]').forEach(input => { input.value = model[input.dataset.docLines].join('\n'); });
        form.querySelectorAll('[data-doc-array]').forEach(input => { input.checked = model[input.dataset.docArray].includes(Number(input.value)); });
        form.querySelectorAll('[data-popup]').forEach(input => { input.value = model.popup[input.dataset.popup]; });
        form.querySelectorAll('[data-popup-lines]').forEach(input => { input.value = model.popup[input.dataset.popupLines].join('\n'); });
        form.querySelector('[data-popup-countries]')?.querySelectorAll('option').forEach(option => { option.selected = model.popup.countries.includes(option.value); });
        form.querySelectorAll('[data-field]').forEach(row => { row.querySelector('[data-field-visible]').checked = model.fields.includes(row.dataset.field); row.querySelector('[data-field-required]').checked = model.required.includes(row.dataset.field); });
        const fieldList = form.querySelector('[data-collection-fields]'); if (fieldList) [...model.fields].reverse().forEach(key => { const row = fieldList.querySelector(`[data-field="${key}"]`); if (row) fieldList.prepend(row); });
        form.querySelectorAll('input[type=color]').forEach(input => input.dispatchEvent(new Event('change')));
        Object.keys(lists).forEach(renderList); restoring = false; record(); preview();
    };
    undo?.addEventListener('click', () => restore(historyIndex - 1)); redo?.addEventListener('click', () => restore(historyIndex + 1));
    if (!config.canManage) form.querySelectorAll('button,input,textarea,select').forEach(input => { input.disabled = true; });
    selectTab(config.kind === 'survey' ? 'questions' : 'elements'); sync(); preview();
    if (config.editorError?.field === 'origins') showOriginsError(config.editorError.message);
})();
