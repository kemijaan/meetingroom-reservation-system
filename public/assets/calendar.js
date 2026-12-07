(() => {
    const calendar = document.querySelector('[data-calendar]');
    if (!calendar) return;

    const today = calendar.dataset.today;
    const content = calendar.querySelector('[data-calendar-content]');
    const status = calendar.querySelector('[data-calendar-status]');
    const period = calendar.querySelector('[data-period]');
    const roomFilter = calendar.querySelector('[data-room-filter]');
    const book = document.querySelector('[data-book]');
    const bookUrl = new URL(book.href);
    const admin = bookUrl.searchParams.get('page') === 'admin-reservations';
    const rooms = [...roomFilter.options].slice(1).map(option => ({
        id: option.value, name: option.textContent, color: 'room-' + option.dataset.color,
    }));
    const weekdays = ['Isnin', 'Selasa', 'Rabu', 'Khamis', 'Jumaat', 'Sabtu', 'Ahad'];
    const shortDays = ['Isn', 'Sel', 'Rab', 'Kha', 'Jum', 'Sab', 'Ahd'];
    const monthFormat = new Intl.DateTimeFormat('ms-MY', { month: 'long', year: 'numeric', timeZone: 'UTC' });
    const dateFormat = new Intl.DateTimeFormat('ms-MY', { day: 'numeric', month: 'long', timeZone: 'UTC' });
    const yearFormat = new Intl.DateTimeFormat('ms-MY', { day: 'numeric', month: 'long', year: 'numeric', timeZone: 'UTC' });
    const date = iso => new Date(iso + 'T00:00:00Z');
    const iso = day => day.toISOString().slice(0, 10);
    const add = (day, days) => new Date(day.getTime() + days * 86400000);
    const dayIndex = day => (day.getUTCDay() + 6) % 7;
    const startOfWeek = day => add(day, -dayIndex(day));
    const monthStart = (day, offset = 0) => new Date(Date.UTC(day.getUTCFullYear(), day.getUTCMonth() + offset, 1));
    const time = value => value.endsWith(':00') ? value.slice(0, 5) : value;
    const interval = item => time(item.start_time) + '–' + time(item.end_time);
    const seconds = value => value.split(':').map(Number).reduce((total, part) => total * 60 + part, 0);
    let active = date(today);
    let view = 'month';
    let rows = [];
    let request;
    let loadedRange = '';

    function element(tag, className, label) {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (label !== undefined) node.textContent = label;
        return node;
    }

    function dateRange() {
        if (view === 'day') return [active, active];
        if (view === 'week') {
            const first = startOfWeek(active);
            return [first, add(first, 6)];
        }
        const first = startOfWeek(monthStart(active));
        const end = add(monthStart(active, 1), -1);
        return [first, add(end, 6 - dayIndex(end))];
    }

    function updateBookLink() {
        const url = new URL(bookUrl);
        if (view === 'day' && (admin || iso(active) >= today)) url.searchParams.set('date', iso(active));
        if (roomFilter.value) url.searchParams.set('room', roomFilter.value);
        book.href = url;
        for (const item of calendar.querySelectorAll('[data-room-id]')) {
            item.hidden = Boolean(roomFilter.value && item.dataset.roomId !== roomFilter.value);
        }
    }

    function eventsFor(day) {
        const selected = rooms.find(room => room.id === roomFilter.value);
        return rows.filter(item => item.reservation_date === day && (!selected || item.room === selected.name));
    }

    function eventLabel(item) {
        const room = rooms.find(entry => entry.name === item.room);
        const entry = element('span', 'calendar-event ' + (room?.color ?? 'room-1'));
        entry.append(element('strong', '', interval(item)), element('span', '', item.room));
        return entry;
    }

    function openDay(day) {
        active = day;
        setView('day', true);
    }

    function month([first, last]) {
        const grid = element('div', 'month-grid');
        weekdays.forEach((name, index) => {
            const head = element('div', 'weekday');
            head.append(element('span', 'weekday-full', name), element('span', 'weekday-short', shortDays[index]));
            grid.append(head);
        });
        for (let day = first; day <= last; day = add(day, 1)) {
            const cellDate = day;
            const dayIso = iso(day);
            const events = eventsFor(dayIso);
            const cell = element('div', 'calendar-cell');
            if (day.getUTCMonth() !== active.getUTCMonth()) cell.classList.add('outside');
            if (dayIso === today) cell.classList.add('is-today');
            const button = element('button', 'date-button', day.getUTCDate());
            button.type = 'button';
            button.setAttribute('aria-label', yearFormat.format(day) + (events.length ? ', ' + events.length + ' sesi ditempah' : ''));
            if (dayIso === today) button.setAttribute('aria-current', 'date');
            button.addEventListener('click', () => openDay(cellDate));
            cell.append(button);
            const labels = element('div', 'month-events');
            events.slice(0, 2).forEach(item => labels.append(eventLabel(item)));
            if (events.length > 2) labels.append(element('span', 'more-events', '+' + (events.length - 2) + ' sesi'));
            cell.append(labels);
            grid.append(cell);
        }
        return grid;
    }

    function week([first, last]) {
        const grid = element('div', 'week-grid');
        for (let day = first; day <= last; day = add(day, 1)) {
            const cellDate = day;
            const dayIso = iso(day);
            const cell = element('section', 'week-day' + (dayIso === today ? ' is-today' : ''));
            const label = element('button', 'week-heading', weekdays[dayIndex(day)] + ' · ' + dateFormat.format(day));
            label.type = 'button';
            if (dayIso === today) label.setAttribute('aria-current', 'date');
            label.addEventListener('click', () => openDay(cellDate));
            const events = eventsFor(dayIso);
            cell.append(label);
            if (events.length === 0) cell.append(element('p', 'week-empty', 'Tiada sesi'));
            else events.forEach(item => cell.append(eventLabel(item)));
            grid.append(cell);
        }
        return grid;
    }

    function track(items) {
        const ns = 'http://www.w3.org/2000/svg';
        const chart = document.createElementNS(ns, 'svg');
        chart.setAttribute('class', 'time-track');
        chart.setAttribute('viewBox', '0 0 86400 12');
        chart.setAttribute('preserveAspectRatio', 'none');
        chart.setAttribute('aria-hidden', 'true');
        for (const item of items) {
            const block = document.createElementNS(ns, 'rect');
            block.setAttribute('x', seconds(item.start_time));
            block.setAttribute('width', seconds(item.end_time) - seconds(item.start_time));
            block.setAttribute('height', '12');
            chart.append(block);
        }
        return chart;
    }

    function daySchedule() {
        const list = element('div', 'room-schedule');
        const visible = rooms.filter(room => !roomFilter.value || room.id === roomFilter.value);
        const events = eventsFor(iso(active));
        if (visible.length === 0) list.append(element('p', 'empty', 'Tiada bilik mesyuarat disenaraikan.'));
        else {
            const legend = element('div', 'time-legend');
            legend.append(element('span', 'time-busy', 'Ditempah'), element('span', 'time-free', 'Lapang'));
            list.append(legend);
        }
        for (const room of visible) {
            const items = events.filter(item => item.room === room.name);
            const section = element('section', 'room-row ' + room.color);
            const name = element('h3', '');
            name.append(element('span', 'room-dot'), document.createTextNode(room.name));
            section.append(name);
            const times = element('div', 'daily-times');
            times.append(track(items));
            const hours = element('div', 'time-labels');
            for (const label of ['00:00', '06:00', '12:00', '18:00', '24:00']) hours.append(element('span', '', label));
            times.append(hours);
            const booking = element('div', 'daily-bookings');
            for (const item of items) booking.append(element('span', 'occupied', interval(item)));
            if (items.length === 0) booking.append(element('span', 'muted', 'Tiada sesi ditempah'));
            times.append(booking);
            section.append(times);
            list.append(section);
        }
        return list;
    }

    function render(range) {
        if (view === 'month') period.textContent = monthFormat.format(active);
        if (view === 'week') period.textContent = dateFormat.format(range[0]) + ' – ' + yearFormat.format(range[1]);
        if (view === 'day') period.textContent = weekdays[dayIndex(active)] + ', ' + yearFormat.format(active);
        content.replaceChildren(view === 'month' ? month(range) : view === 'week' ? week(range) : daySchedule());
    }

    async function refresh() {
        updateBookLink();
        const range = dateRange();
        const key = range.map(iso).join('/');
        if (request) request.abort();
        if (loadedRange === key) {
            content.setAttribute('aria-busy', 'false');
            status.hidden = true;
            render(range);
            return;
        }
        const current = new AbortController();
        request = current;
        rows = [];
        loadedRange = '';
        status.hidden = false;
        status.classList.remove('calendar-error');
        status.textContent = 'Memuatkan jadual…';
        render(range);
        content.hidden = true;
        content.setAttribute('aria-busy', 'true');
        try {
            const params = new URLSearchParams({ page: 'calendar', from: iso(range[0]), to: iso(range[1]) });
            const response = await fetch('?' + params, { signal: current.signal });
            const data = await response.json();
            if (!response.ok || !Array.isArray(data)) throw new Error(typeof data.ralat === 'string' ? data.ralat : '');
            if (current.signal.aborted) return;
            rows = data;
            loadedRange = key;
            render(range);
            content.hidden = false;
            status.hidden = true;
        } catch (error) {
            if (current.signal.aborted) return;
            status.classList.add('calendar-error');
            const retry = element('button', 'button secondary', 'Cuba lagi');
            retry.type = 'button';
            retry.addEventListener('click', refresh);
            status.replaceChildren(document.createTextNode(error.message && error.message.startsWith('Terlalu banyak')
                ? error.message : 'Jadual tidak dapat dimuatkan.'), retry);
        } finally {
            if (!current.signal.aborted) content.setAttribute('aria-busy', 'false');
        }
    }

    function setView(next, focus) {
        view = next;
        for (const button of calendar.querySelectorAll('[data-view]')) {
            const selected = button.dataset.view === view;
            button.setAttribute('aria-pressed', String(selected));
            if (selected && focus) button.focus();
        }
        refresh();
    }

    function navigate(direction) {
        active = view === 'month' ? monthStart(active, direction) : add(active, direction * (view === 'week' ? 7 : 1));
        refresh();
    }

    calendar.querySelector('[data-prev]').addEventListener('click', () => navigate(-1));
    calendar.querySelector('[data-next]').addEventListener('click', () => navigate(1));
    calendar.querySelector('[data-today-button]').addEventListener('click', () => { active = date(today); refresh(); });
    for (const button of calendar.querySelectorAll('[data-view]')) {
        button.addEventListener('click', () => setView(button.dataset.view, false));
    }
    roomFilter.addEventListener('change', () => { updateBookLink(); if (loadedRange) render(dateRange()); });
    refresh();
})();
