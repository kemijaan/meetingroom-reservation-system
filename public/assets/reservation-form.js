(() => {
    for (const form of document.querySelectorAll('[data-reservation-form]')) {
        const list = form.querySelector('[data-session-list]');
        const add = form.querySelector('[data-add-session]');
        const submit = form.querySelector('[data-submit-reservation]');
        const back = form.querySelector('[data-step-back]');
        const next = form.querySelector('[data-step-next]');
        const steps = form.querySelector('[data-steps]');
        const availability = form.querySelector('[data-availability-result]');
        const room = form.elements.room_id;
        const date = form.elements.reservation_date;
        const submitContent = [...submit.childNodes].map(node => node.cloneNode(true));
        let nextIndex = list.children.length;
        let step = Number(form.dataset.step || 1);
        let reached = step;
        let timer;
        let request;
        form.noValidate = true;

        const rows = () => [...list.querySelectorAll('[data-session-row]')];
        const time = value => value.length === 5 ? value + ':00' : value;
        const intervals = () => rows().map(row => {
            const startField = row.querySelector('[data-time="start_time"]');
            const endField = row.querySelector('[data-time="end_time"]');
            return { start: time(startField.value), end: time(endField.value), endField };
        });

        function renumber() {
            rows().forEach((row, index, items) => {
                row.querySelector('[data-session-index]').textContent = 'Sesi ' + (index + 1);
                const button = row.querySelector('[data-remove-session]');
                button.hidden = items.length === 1;
                button.setAttribute('aria-label', 'Buang sesi ' + (index + 1));
            });
        }

        function validateTimes(showErrors) {
            const slots = intervals();
            for (const slot of slots) slot.endField.setCustomValidity('');
            if (slots.some(slot => !slot.start || !slot.end)) return false;
            const reversed = slots.find(slot => slot.start >= slot.end);
            const ordered = slots.slice().sort((a, b) => a.start.localeCompare(b.start));
            const overlap = ordered.find((slot, index) => index > 0 && slot.start < ordered[index - 1].end);
            if (showErrors && reversed) reversed.endField.setCustomValidity('Masa tamat mesti selepas masa mula.');
            else if (showErrors && overlap) overlap.endField.setCustomValidity('Sesi dalam permohonan ini bertindih.');
            return !reversed && !overlap;
        }

        function updateAvailability() {
            clearTimeout(timer);
            request?.abort();
            availability.hidden = true;
            if (!form.hasAttribute('data-availability') || !room.value || !date.value || !date.validity.valid || !validateTimes(false)) return;
            const selected = room.selectedOptions[0].dataset.roomName;
            const slots = intervals();
            const current = new AbortController();
            request = current;
            availability.hidden = false;
            availability.dataset.result = 'waiting';
            availability.textContent = 'Menyemak kekosongan bilik…';
            timer = setTimeout(async () => {
                try {
                    const params = new URLSearchParams({ page: 'calendar', from: date.value, to: date.value });
                    const response = await fetch('?' + params, { signal: current.signal });
                    if (!response.ok) throw new Error();
                    const data = await response.json();
                    if (current.signal.aborted) return;
                    const conflict = data.some(item => item.room === selected && slots.some(slot => slot.start < item.end_time && slot.end > item.start_time));
                    availability.dataset.result = conflict ? 'danger' : 'success';
                    availability.textContent = conflict
                        ? 'Sekurang-kurangnya satu sesi bertindih dengan tempahan diluluskan. Pilih waktu lain.'
                        : 'Tiada pertindihan ditemui. Kekosongan akan disemak semula apabila dihantar.';
                } catch {
                    if (current.signal.aborted) return;
                    availability.dataset.result = 'waiting';
                    availability.textContent = 'Kekosongan tidak dapat disemak sekarang. Sistem akan menyemaknya apabila borang dihantar.';
                }
            }, 180);
        }

        add.hidden = false;
        add.addEventListener('click', () => {
            const row = rows()[0].cloneNode(true);
            const index = nextIndex++;
            for (const input of row.querySelectorAll('input')) {
                input.name = 'sessions[' + index + '][' + input.dataset.time + ']';
                input.removeAttribute('value');
                input.removeAttribute('step');
                input.value = '';
                input.setCustomValidity('');
            }
            list.append(row);
            renumber();
            row.querySelector('input').focus();
            updateAvailability();
        });
        list.addEventListener('click', event => {
            const remove = event.target.closest('[data-remove-session]');
            if (!remove || rows().length === 1) return;
            const row = remove.closest('[data-session-row]');
            const sibling = row.nextElementSibling || row.previousElementSibling;
            row.remove();
            renumber();
            sibling.querySelector('input').focus();
            updateAvailability();
        });

        function fillReview() {
            for (const item of form.querySelectorAll('[data-review]')) {
                const field = item.dataset.review;
                const element = form.elements[field];
                let value = element?.value;
                if (field === 'room_id') value = room.selectedOptions[0].textContent;
                if (field === 'sessions') value = intervals().map(slot => slot.start.replace(/:00$/, '') + '–' + slot.end.replace(/:00$/, '')).join(', ');
                if (field === 'attachment') value = element.files[0]?.name;
                if (field === 'reservation_date' && value) {
                    value = new Intl.DateTimeFormat('ms-MY', { dateStyle: 'long', timeZone: 'UTC' }).format(new Date(value + 'T00:00:00Z'));
                }
                item.textContent = value || '—';
            }
        }

        function show(number, focus = false) {
            step = number;
            reached = Math.max(step, reached);
            for (const part of form.querySelectorAll('[data-form-step]')) part.hidden = Number(part.dataset.formStep) !== step;
            for (const button of steps.querySelectorAll('button')) {
                const target = Number(button.dataset.goStep);
                button.disabled = target > reached;
                if (target === step) button.setAttribute('aria-current', 'step');
                else button.removeAttribute('aria-current');
            }
            back.hidden = step === 1;
            next.hidden = step === 3;
            submit.hidden = step !== 3;
            if (step === 3) fillReview();
            if (focus) form.querySelector('[data-form-step="' + step + '"] h2').focus();
        }

        function firstInvalid(stage) {
            const part = form.querySelector('[data-form-step="' + stage + '"]');
            const fields = [...part.querySelectorAll('input, select, textarea')];
            for (const input of fields) input.setCustomValidity('');
            if (stage === 1) validateTimes(true);
            for (const input of fields) {
                if (input.validity.valueMissing) input.setCustomValidity(input.tagName === 'SELECT' ? 'Sila pilih bilik.' : 'Sila lengkapkan ruangan ini.');
                else if (input.validity.typeMismatch) input.setCustomValidity('Masukkan alamat emel yang sah.');
                else if (input.validity.rangeUnderflow || input.validity.rangeOverflow || input.validity.badInput) {
                    input.setCustomValidity(input === date ? 'Pilih tarikh hari ini atau selepasnya.' : 'Masukkan bilangan peserta yang sah.');
                } else if (input.name === 'attachment' && input.files[0]?.size > Number(form.dataset.uploadLimit)) {
                    input.setCustomValidity('Saiz lampiran melebihi had.');
                }
            }
            return fields.find(input => !input.validity.valid);
        }

        function check(stage) {
            const invalid = firstInvalid(stage);
            if (!invalid) return true;
            if (steps) show(stage);
            invalid.reportValidity();
            return false;
        }

        form.addEventListener('input', event => {
            event.target.setCustomValidity?.('');
            if (event.target === room || event.target === date || event.target.hasAttribute('data-time')) updateAvailability();
        });
        if (steps) {
            steps.hidden = false;
            show(step);
            next.addEventListener('click', () => { if (check(step)) show(step + 1, true); });
            back.addEventListener('click', () => show(step - 1, true));
            steps.addEventListener('click', event => {
                const button = event.target.closest('[data-go-step]');
                if (!button) return;
                const target = Number(button.dataset.goStep);
                if (target < step || (check(1) && (target === 2 || check(2)))) show(target, true);
            });
        }
        form.addEventListener('submit', event => {
            if (steps && step !== 3) {
                event.preventDefault();
                if (check(step)) show(step + 1, true);
                return;
            }
            if (!check(1) || !check(2)) event.preventDefault();
            else if (steps) {
                submit.disabled = true;
                submit.textContent = 'Sedang dihantar…';
            }
        });
        window.addEventListener('pageshow', event => {
            if (event.persisted && submit.disabled) {
                submit.disabled = false;
                submit.replaceChildren(...submitContent);
            }
        });
        renumber();
        updateAvailability();
    }
})();
