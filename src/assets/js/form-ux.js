(function () {
    'use strict';

    function connectFieldError(field, error) {
        if (!field || !error.id) return;
        const describedBy = new Set((field.getAttribute('aria-describedby') || '').split(/\s+/).filter(Boolean));
        describedBy.add(error.id);
        field.setAttribute('aria-describedby', Array.from(describedBy).join(' '));
        field.setAttribute('aria-invalid', 'true');
    }

    function fieldLabel(field) {
        return Array.from(field.labels || []).map(function (label) {
            const textOnly = label.cloneNode(true);
            textOnly.querySelectorAll('input, select, textarea, button, small, .field-help, .form-field-error, [role="status"], [aria-hidden="true"]').forEach(function (content) {
                content.remove();
            });
            return textOnly.textContent.replace(/\s+/g, ' ').trim().replace(/[\s*:]+$/, '');
        }).filter(Boolean).join(' ') || field.getAttribute('aria-label') || 'This Field';
    }

    function fieldValidationMessage(field) {
        if (!field.validity.valueMissing || field.validity.customError) return field.validationMessage;
        if (field.dataset.requiredMessage) return field.dataset.requiredMessage;
        if (field.tagName === 'SELECT') {
            const prompt = field.querySelector('option[value=""]')?.textContent.replace(/\s+/g, ' ').trim();
            if (!field.multiple && prompt && prompt.length <= 80 && /^(choose|select)\b/i.test(prompt)) {
                return prompt.replace(/[.!…]+$/, '');
            }
            return field.multiple ? 'Choose at least one option' : 'Choose an Option';
        }
        return field.validationMessage;
    }

    function focusFirstError(summary) {
        const link = summary.querySelector?.('a[href^="#"]');
        if (link?.click) link.click();
        else summary.focus();
    }

    function initialize(doc, win) {
        let nextId = 0;
        const connected = new WeakMap();
        const clientErrors = new WeakMap();
        const pending = new Map();
        let scheduled = false;

        function connect(field, error) {
            if (!field || !error) return;
            if (!error.id) error.id = 'form-error-' + (++nextId);
            const previous = connected.get(field) || { ids: new Set(), invalid: field.getAttribute('aria-invalid') };
            previous.ids.add(error.id);
            connected.set(field, previous);
            connectFieldError(field, error);
        }

        function errorTarget(field) {
            return doc.getElementById(field.dataset?.errorTarget || '') || field;
        }

        function clearFieldError(field) {
            const target = errorTarget(field);
            const previous = connected.get(target);
            if (!previous) return;
            const described = (target.getAttribute('aria-describedby') || '').split(/\s+/).filter(function (id) {
                return id && !previous.ids.has(id);
            });
            if (described.length) target.setAttribute('aria-describedby', described.join(' '));
            else target.removeAttribute('aria-describedby');
            if (previous.invalid === null || field.validity?.valid) target.removeAttribute('aria-invalid');
            else target.setAttribute('aria-invalid', previous.invalid);
            previous.ids.forEach(function (id) {
                const message = doc.getElementById(id);
                if (message?.classList.contains('form-field-error')) message.remove();
            });
            connected.delete(target);
        }

        function linkToField(item, field, message) {
            const target = errorTarget(field);
            if (!target.id) target.id = 'form-field-' + (++nextId);
            const link = doc.createElement('a');
            link.href = '#' + target.id;
            link.textContent = message;
            link.addEventListener('click', function (event) {
                event.preventDefault();
                // Reveal an invalid control in a closed details section or record tab.
                for (let ancestor = target.parentElement; ancestor; ancestor = ancestor.parentElement) {
                    if (ancestor.tagName === 'DETAILS') ancestor.open = true;
                }
                const panel = target.closest('[role="tabpanel"][hidden]');
                if (panel) {
                    const tab = Array.from(doc.querySelectorAll('[role="tab"]')).find(function (candidate) {
                        return candidate.getAttribute('aria-controls') === panel.id;
                    });
                    if (tab) tab.click();
                    else win.location.hash = target.id;
                }
                const focus = function () {
                    target.focus();
                    target.scrollIntoView({ block: 'center', behavior: 'auto' });
                };
                if (target.closest('[hidden]')) win.setTimeout(focus, 0);
                else focus();
            });
            item.appendChild(link);
        }

        function connectErrorMessage(field, item, message) {
            const target = errorTarget(field);
            if (target.closest('[data-sticky-toolbar]')) {
                connect(target, item);
                return item;
            }
            const inline = doc.createElement('span');
            inline.className = 'form-field-error';
            inline.textContent = message;
            const placement = target.closest('.date-picker-field, [data-phone-input-group], [data-address-region-control], [data-address-country-picker], label') || target;
            placement.insertAdjacentElement('afterend', inline);
            connect(target, inline);
            return inline;
        }

        function refreshValidationErrors(form) {
            const errors = clientErrors.get(form);
            if (!errors) return;
            errors.forEach(function (error, field) {
                if (field.form === form && field.willValidate && !field.validity.valid) {
                    const message = fieldValidationMessage(field);
                    const text = fieldLabel(field) + ': ' + message;
                    if (error.item.firstElementChild.textContent !== text) {
                        error.item.firstElementChild.textContent = text;
                        if (error.inline !== error.item) error.inline.textContent = message;
                    }
                    return;
                }
                clearFieldError(field);
                error.item.remove();
                errors.delete(field);
            });
            if (errors.size) return;
            form.querySelector('[data-client-errors]')?.remove();
            clientErrors.delete(form);
        }

        function showValidationErrors() {
            scheduled = false;
            pending.forEach(function (fields, form) {
                clientErrors.get(form)?.forEach(function (error, field) { clearFieldError(field); });
                form.querySelector('[data-client-errors]')?.remove();
                clientErrors.delete(form);
                const errors = new Map();
                const summary = doc.createElement('div');
                summary.className = 'error form-error-summary';
                summary.dataset.clientErrors = '';
                summary.setAttribute('role', 'alert');
                summary.tabIndex = -1;
                const heading = doc.createElement('h2');
                heading.textContent = 'Check the Details Below';
                const list = doc.createElement('ul');
                fields.forEach(function (field) {
                    if (!field.willValidate || field.validity.valid) return;
                    if (field.dataset?.datePicker && fields.has(errorTarget(field))) return;
                    clearFieldError(field);
                    const message = fieldValidationMessage(field);
                    const label = fieldLabel(field);
                    const item = doc.createElement('li');
                    linkToField(item, field, label + ': ' + message);
                    errors.set(field, { item, inline: connectErrorMessage(field, item, message) });
                    list.appendChild(item);
                });
                if (!list.children.length) return;
                clientErrors.set(form, errors);
                summary.append(heading, list);
                form.prepend(summary);
                focusFirstError(summary);
            });
            pending.clear();
        }

        doc.addEventListener('invalid', function (event) {
            const field = event.target;
            if (!field.form || field.form.hasAttribute('data-native-validation')) return;
            event.preventDefault();
            if (!pending.has(field.form)) pending.set(field.form, new Set());
            pending.get(field.form).add(field);
            if (!scheduled) {
                scheduled = true;
                win.setTimeout(showValidationErrors, 0);
            }
        }, true);
        function fieldChanged(event) {
            refreshValidationErrors(event.target.form);
            if (event.target.validity?.valid) clearFieldError(event.target);
        }
        doc.addEventListener('input', fieldChanged);
        doc.addEventListener('change', fieldChanged);
        // Clear resolved errors before asynchronous submit handlers reset or disable fields.
        doc.addEventListener('submit', function (event) { refreshValidationErrors(event.target); }, true);

        // Existing pages receive focusable summaries without guessing which field failed.
        const summaries = Array.from(doc.querySelectorAll('[data-form-errors], main > .error, [role="main"] > .error, .login-container > .error'));
        summaries.forEach(function (summary) {
            if (summary.hidden || !summary.textContent.trim()) return;
            summary.classList.add('form-error-summary');
            summary.setAttribute('role', 'alert');
            summary.tabIndex = -1;
            summary.querySelectorAll('[data-error-for]').forEach(function (item) {
                const field = doc.getElementById(item.dataset.errorFor);
                if (!field) return;
                const text = item.textContent;
                item.replaceChildren();
                linkToField(item, field, text);
                connectErrorMessage(field, item, text);
            });
        });
        const firstSummary = summaries.find(function (summary) {
            return !summary.hidden && summary.textContent.trim() && !summary.closest('[hidden]');
        });
        if (firstSummary) focusFirstError(firstSummary);
        doc.querySelectorAll('.success:not([role])').forEach(function (message) { message.setAttribute('role', 'status'); });
    }

    if (typeof module === 'object' && module.exports) module.exports = { connectFieldError, fieldLabel, fieldValidationMessage, focusFirstError, initialize };
    if (typeof document === 'undefined') return;
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', function () { initialize(document, window); });
    else initialize(document, window);
})();
