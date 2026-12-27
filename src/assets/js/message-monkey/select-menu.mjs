import {el} from './dom.mjs';

// Keep the real fields for validation, form submission and programmatic changes.
// Both selects and editable fields with suggestions use the same popup.
export function wireSelectMenus() {
    if (!('showPopover' in HTMLElement.prototype)) return;
    let current;
    const eligible = field => field instanceof HTMLSelectElement && !field.multiple && field.size <= 1
        && !field.matches(':disabled, [aria-hidden=true]') && field.options.length;
    const suggestions = new WeakMap();
    function prepareSuggestions(field) {
        if (!(field instanceof HTMLInputElement) || !['search','text'].includes(field.type) || !field.list || field.readOnly) return;
        // Disconnect only the browser popup. The page still owns the datalist
        // and can refresh its options as search results arrive.
        suggestions.set(field, field.list);
        field.removeAttribute('list');
        field.setAttribute('role', 'combobox');
        field.setAttribute('aria-autocomplete', 'list');
        field.setAttribute('aria-expanded', 'false');
    }
    prepareSuggestions(document.activeElement);
    document.addEventListener('focus', event => prepareSuggestions(event.target), true);
    const optionsChanged = new MutationObserver(() => {
        if (suggestions.has(document.activeElement)) open(document.activeElement);
    });

    function close() {
        optionsChanged.disconnect();
        if (!current) return;
        const {field, list} = current;
        current = null;
        list.remove();
        if (suggestions.has(field)) field.setAttribute('aria-expanded', 'false');
        else field.removeAttribute('aria-expanded');
        field.removeAttribute('aria-controls');
        field.removeAttribute('aria-activedescendant');
    }

    function position() {
        if (!current) return;
        const {field, list} = current;
        const rect = field.getBoundingClientRect();
        if (!rect.width || rect.bottom <= 0 || rect.top >= innerHeight) return close();
        const below = innerHeight - rect.bottom - 16, above = rect.top - 16;
        const down = below >= Math.min(360, list.scrollHeight + 2) || below >= above;
        list.style.setProperty('--mm-field-width', rect.width + 'px');
        list.style.maxHeight = Math.min(360, Math.max(80, down ? below : above)) + 'px';
        list.style.left = Math.max(12, Math.min(rect.left, innerWidth - list.offsetWidth - 12)) + 'px';
        list.style.top = Math.max(8, down ? rect.bottom + 8 : rect.top - list.offsetHeight - 8) + 'px';
    }

    function open(field, keyboard = false) {
        close();
        field.focus({preventScroll:true});
        const source = suggestions.get(field) || field;
        const editable = source !== field;
        const query = editable ? field.value.trim().toLocaleLowerCase() : '';
        if (editable) optionsChanged.observe(source, {childList:true, subtree:true});
        const label = Array.from(field.labels[0]?.childNodes ?? [])
            .filter(node => node.nodeType === Node.TEXT_NODE).map(node => node.textContent).join(' ').trim();
        const list = el('div', {id:'mm-select-options', class:'mm-select-menu', popover:'manual', role:'listbox',
            'aria-label':field.getAttribute('aria-label') || label || field.name || 'Options'});
        const choices = [];
        let active, group, prefix = '', lastKey = 0;
        for (const [index, option] of Array.from(source.options).entries()) {
            const parent = option.closest('optgroup');
            if (option.hidden || parent?.hidden) continue;
            if (editable && (!option.value || !option.value.toLocaleLowerCase().includes(query))) continue;
            if (parent && parent !== group) list.append(el('div', {class:'mm-select-group'}, parent.label));
            group = parent;
            const item = el('div', {role:'option', id:'mm-select-option-' + index,
                'aria-selected':String(editable ? option.value === field.value : option.selected)}, editable ? option.value : option.label);
            list.append(item);
            if (option.matches(':disabled')) item.setAttribute('aria-disabled', 'true');
            else choices.push({item, option});
        }
        if (!list.childElementCount) return;
        function activate(choice, highlight = true) {
            if (!choice) return;
            active?.item.removeAttribute('data-active-option');
            active = choice;
            const {item} = active;
            item.toggleAttribute('data-active-option', highlight);
            field.setAttribute('aria-activedescendant', item.id);
            if (item.offsetTop < list.scrollTop) list.scrollTop = item.offsetTop;
            else if (item.offsetTop + item.offsetHeight > list.scrollTop + list.clientHeight)
                list.scrollTop = item.offsetTop + item.offsetHeight - list.clientHeight;
        }
        function choose(choice) {
            if (!choice) return;
            close();
            const {option} = choice;
            if (!source.contains(option) || field.matches(':disabled') || option.matches(':disabled')) return;
            if (editable) {
                if (field.readOnly || field.value === option.value) return;
                field.value = option.value;
            } else {
                if (option.selected) return;
                field.selectedIndex = option.index;
            }
            field.dispatchEvent(new Event('input', {bubbles:true}));
            field.dispatchEvent(new Event('change', {bubbles:true}));
        }
        function keydown(event) {
            const {key} = event;
            if (key === 'Tab' || (editable && key === 'Enter' && !active)) return close();
            if (editable && !['Escape','Enter','ArrowDown','ArrowUp'].includes(key)) return;
            if (key === 'Escape') close();
            else if (key === 'Enter' || key === ' ') choose(active);
            else if (key === 'Home' || key === 'End') activate(key === 'Home' ? choices[0] : choices.at(-1));
            else if (key === 'ArrowDown' || key === 'ArrowUp') {
                const index = active ? choices.indexOf(active) + (key === 'ArrowDown' ? 1 : -1)
                    : key === 'ArrowDown' ? 0 : choices.length - 1;
                activate(choices[(index + choices.length) % choices.length]);
            } else if (key.length === 1 && !event.ctrlKey && !event.metaKey && !event.altKey) {
                prefix = (event.timeStamp - lastKey < 700 ? prefix : '') + key.toLocaleLowerCase();
                lastKey = event.timeStamp;
                activate(choices.find(({option}) => option.label.toLocaleLowerCase().startsWith(prefix)));
            } else return;
            event.preventDefault();
            event.stopPropagation();
        }
        // Keep keyboard focus on the combobox, also inside modal dialogs.
        list.addEventListener('mousedown', event => event.preventDefault());
        list.addEventListener('pointermove', () => active?.item.removeAttribute('data-active-option'));
        list.addEventListener('click', event => choose(choices.find(({item}) => item === event.target)));
        (field.closest('dialog[open], [popover]:popover-open, details[open]') || document.body).append(list);
        list.showPopover();
        current = {field, list, keydown};
        field.setAttribute('aria-expanded', 'true');
        field.setAttribute('aria-controls', list.id);
        position();
        if (!editable && current) activate(choices.find(({option}) => option.selected) || choices[0], keyboard);
    }

    document.addEventListener('pointerdown', event => {
        if (current && event.target !== current.field && !current.list.contains(event.target)) close();
    }, true);
    document.addEventListener('mousedown', event => {
        if (event.button === 0 && eligible(event.target)) event.preventDefault();
    });
    document.addEventListener('click', event => {
        if (suggestions.has(event.target) && !event.target.readOnly) return open(event.target);
        if (!eligible(event.target)) return;
        event.preventDefault();
        if (event.target === current?.field) close();
        else open(event.target);
    });
    document.addEventListener('input', event => {
        if (!event.isTrusted || !suggestions.has(event.target) || event.target !== document.activeElement) return;
        if (event.target.value && !event.isComposing) open(event.target);
        else close();
    });
    document.addEventListener('keydown', event => {
        if (event.isComposing) return;
        if (event.target === current?.field) return current.keydown(event);
        if (suggestions.has(event.target) && !event.target.readOnly && ['ArrowDown','ArrowUp'].includes(event.key)) {
            open(event.target);
            return current?.keydown(event);
        }
        if (!eligible(event.target) || event.metaKey || event.ctrlKey) return;
        if (!['Enter', ' ', 'ArrowDown', 'ArrowUp', 'F4'].includes(event.key)) return;
        event.preventDefault();
        event.stopPropagation();
        open(event.target, true);
    }, true);
    document.addEventListener('blur', event => {
        if (event.target === current?.field || suggestions.has(event.target)) close();
    }, true);
    window.addEventListener('resize', position);
    window.addEventListener('scroll', event => {
        if (!current || current.list.contains(event.target)) return;
        // A scrolling ancestor can pin the search bar or move it into the title.
        // Dismiss suggestions without interrupting typing or scrolling the list itself.
        if (suggestions.has(current.field) && event.target !== current.field && event.target.contains?.(current.field)) {
            close();
        } else position();
    }, true);
}
