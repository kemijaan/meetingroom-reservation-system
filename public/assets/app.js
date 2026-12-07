(() => {
    const toggle = document.querySelector('[data-menu-toggle]');
    if (toggle) {
        const menu = document.getElementById(toggle.getAttribute('aria-controls'));
        toggle.addEventListener('click', () => {
            const open = toggle.getAttribute('aria-expanded') !== 'true';
            toggle.setAttribute('aria-expanded', String(open));
            menu.classList.toggle('menu-open', open);
        });
        toggle.classList.add('menu-ready');
    }

    const warning = document.createElement('div');
    warning.id = 'field-validation-warning';
    warning.className = 'field-warning';
    warning.setAttribute('role', 'alert');
    warning.hidden = true;
    const warningIcon = document.createElement('span');
    warningIcon.className = 'field-warning-icon';
    warningIcon.setAttribute('aria-hidden', 'true');
    warningIcon.textContent = '!';
    const warningText = document.createElement('span');
    warning.append(warningIcon, warningText);
    document.body.append(warning);

    let invalidField;
    let firstInvalidField;
    function dismissWarning() {
        if (!invalidField) return;
        const descriptions = (invalidField.getAttribute('aria-describedby') || '').split(/\s+/)
            .filter(id => id && id !== warning.id);
        if (descriptions.length) invalidField.setAttribute('aria-describedby', descriptions.join(' '));
        else invalidField.removeAttribute('aria-describedby');
        invalidField.removeAttribute('aria-invalid');
        invalidField.style.removeProperty('--field-warning-space');
        invalidField = null;
        warning.hidden = true;
        warningText.textContent = '';
    }

    function positionWarning() {
        if (!invalidField) return;
        const gap = 8;
        const width = warning.offsetWidth;
        const height = warning.offsetHeight;
        invalidField.style.setProperty('--field-warning-space', height + gap + 'px');
        const bounds = invalidField.getBoundingClientRect();
        if (!bounds.width || bounds.bottom <= 0 || bounds.top >= window.innerHeight) {
            dismissWarning();
            return;
        }
        const left = Math.max(gap, Math.min(bounds.left, document.documentElement.clientWidth - width - gap));
        const above = bounds.bottom + height + gap * 2 > window.innerHeight && bounds.top >= height + gap * 2;
        warning.style.left = left + 'px';
        warning.style.top = (above ? bounds.top - height - gap : bounds.bottom + gap) + 'px';
        warning.style.setProperty('--warning-arrow', Math.min(width - 16, Math.max(12, bounds.left - left + 16)) + 'px');
        warning.classList.toggle('field-warning-above', above);
    }

    function fieldValidationMessage(field) {
        const state = field.validity;
        if (state.customError) return field.validationMessage;
        if (state.valueMissing) {
            return field.tagName === 'SELECT' ? 'Sila pilih satu pilihan.' : 'Sila lengkapkan ruangan ini.';
        }
        if (state.typeMismatch && field.type === 'email') return 'Masukkan alamat emel yang sah.';
        if (state.tooShort) return 'Masukkan sekurang-kurangnya ' + field.minLength + ' aksara.';
        return 'Sila semak ruangan ini.';
    }

    document.addEventListener('invalid', event => {
        const field = event.target;
        if (!field.matches('input, select, textarea') || !field.form || !field.getClientRects().length) return;
        event.preventDefault();
        if (firstInvalidField) return;
        firstInvalidField = field;
        requestAnimationFrame(() => {
            const target = firstInvalidField;
            firstInvalidField = null;
            if (!target.isConnected || target.validity.valid || !target.getClientRects().length) return;
            dismissWarning();
            invalidField = target;
            const descriptions = target.getAttribute('aria-describedby');
            target.setAttribute('aria-describedby', descriptions ? descriptions + ' ' + warning.id : warning.id);
            target.setAttribute('aria-invalid', 'true');
            warning.hidden = false;
            warningText.textContent = fieldValidationMessage(target);
            target.focus();
            positionWarning();
        });
    }, true);
    document.addEventListener('input', event => { if (event.target === invalidField) dismissWarning(); });
    document.addEventListener('change', event => { if (event.target === invalidField) dismissWarning(); });
    document.addEventListener('focusin', event => { if (invalidField && event.target !== invalidField) dismissWarning(); });
    document.addEventListener('keydown', event => { if (event.key === 'Escape') dismissWarning(); });
    document.addEventListener('scroll', positionWarning, true);
    window.addEventListener('resize', positionWarning);

    const dialog = document.getElementById('confirm-dialog');
    const confirmed = new WeakSet();
    let pending;
    document.addEventListener('submit', event => {
        const form = event.target;
        if (event.defaultPrevented || !form.hasAttribute('data-confirm') || confirmed.delete(form)) return;
        if (!dialog?.showModal) {
            if (!window.confirm(form.dataset.confirm)) event.preventDefault();
            return;
        }
        event.preventDefault();
        pending = { form, button: event.submitter };
        dialog.querySelector('#confirm-description').textContent = form.dataset.confirm;
        dialog.returnValue = 'cancel';
        dialog.showModal();
    });
    dialog?.addEventListener('close', () => {
        if (pending && dialog.returnValue === 'confirm') {
            confirmed.add(pending.form);
            pending.form.requestSubmit(pending.button || undefined);
            confirmed.delete(pending.form);
        }
        pending = null;
    });
    document.querySelector('[data-focus-error]')?.focus();
})();
