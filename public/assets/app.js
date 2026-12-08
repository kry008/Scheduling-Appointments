const getEl = (id) => document.getElementById(id);

async function api(action, data = null, method = 'POST') {
    const options = {
        method,
        headers: {
            'X-CSRF-Token': window.APP_CSRF
        }
    };

    if (data !== null) {
        options.headers['Content-Type'] = 'application/json';
        options.body = JSON.stringify(data);
    }

    const response = await fetch(`?action=${action}`, options);
    const json = await response.json().catch(() => ({ error: 'Błąd odpowiedzi serwera.' }));

    if (!response.ok) {
        throw new Error(json.error || 'Wystąpił błąd.');
    }

    return json;
}

function showNotice(msg, isError = false) {
    const box = getEl('notice');
    if (box) {
        box.textContent = msg;
        box.className = 'small mt-3 ' + (isError ? 'text-danger' : 'text-success');
    }
}

function formatFullDate(value) {
    const date = new Date(value.replace(' ', 'T'));
    const day = date.toLocaleDateString('pl-PL', {
        weekday: 'long',
        day: '2-digit',
        month: 'long',
        year: 'numeric'
    });
    const time = date.toLocaleTimeString('pl-PL', {
        hour: '2-digit',
        minute: '2-digit'
    });
    return `${day} ${time}`;
}

function formatTime(value) {
    const date = new Date(value.replace(' ', 'T'));
    return date.toLocaleTimeString('pl-PL', {
        hour: '2-digit',
        minute: '2-digit'
    });
}

function formatDayLabel(key) {
    const date = new Date(`${key}T12:00:00`);
    return date.toLocaleDateString('pl-PL', {
        weekday: 'long',
        day: 'numeric',
        month: 'long',
        year: 'numeric'
    });
}

if (!window.APP_LOGGED_IN) {
    getEl('requestCode')?.addEventListener('click', async () => {
        const btn = getEl('requestCode');
        try {
            btn.disabled = true;
            const res = await api('verify', {
                first_name: getEl('first_name').value,
                surname_prefix: getEl('surname_prefix').value,
                email: getEl('email').value
            });
            if (res.ok) {
                location.reload();
            }
        } catch (err) {
            showNotice(err.message, true);
        } finally {
            btn.disabled = false;
        }
    });

    getEl('surname_prefix')?.addEventListener('input', (e) => {
        e.target.value = e.target.value.toLocaleUpperCase('pl-PL').slice(0, 3);
    });
} else {
    async function loadSlots() {
        try {
            const [slotsData, bookingData] = await Promise.all([
                api('slots', null, 'GET'),
                api('my-booking', null, 'GET')
            ]);

            const current = bookingData.booking;
            const currentBox = getEl('currentBooking');

            if (current) {
                currentBox.classList.remove('d-none');
                currentBox.textContent = `Aktualna rezerwacja: ${formatFullDate(current.starts_at)} - ${formatTime(current.ends_at)}. Wybranie innego terminu zmieni rezerwację.`;
            } else {
                currentBox.classList.add('d-none');
            }

            const wrap = getEl('slots');
            wrap.innerHTML = '';

            const availableSlots = slotsData.slots.filter((slot) => Number(slot.booked) < Number(slot.capacity));
            if (!availableSlots.length) {
                wrap.innerHTML = '<p class="text-secondary mb-0">Brak dostępnych terminów.</p>';
                return;
            }

            const groupedByDay = new Map();
            availableSlots.forEach((slot) => {
                const dayKey = slot.starts_at.slice(0, 10);
                if (!groupedByDay.has(dayKey)) {
                    groupedByDay.set(dayKey, []);
                }
                groupedByDay.get(dayKey).push(slot);
            });

            groupedByDay.forEach((items, dayKey) => {
                const section = document.createElement('section');
                section.className = 'schedule-day';

                const heading = document.createElement('h2');
                heading.className = 'h6 text-capitalize mb-2';
                heading.textContent = formatDayLabel(dayKey);

                const grid = document.createElement('div');
                grid.className = 'slot-day-grid';

                items.forEach((slot) => {
                    const btn = document.createElement('button');
                    btn.type = 'button';
                    const isSelected = current && Number(current.slot_id) === Number(slot.id);
                    btn.className = 'slot-card text-start' + (isSelected ? ' selected' : '');

                    const freeSpots = Number(slot.capacity) - Number(slot.booked);

                    const strong = document.createElement('strong');
                    strong.textContent = `${formatTime(slot.starts_at)} - ${formatTime(slot.ends_at)}`;

                    const small = document.createElement('small');
                    small.textContent = `Wolne miejsca: ${freeSpots}`;

                    btn.append(strong, small);

                    btn.addEventListener('click', async () => {
                        const confirmMsg = current
                            ? 'Czy na pewno zmienić termin?'
                            : 'Czy potwierdzasz rezerwację tego terminu?';
                        if (!confirm(confirmMsg)) {
                            return;
                        }
                        try {
                            await api('book', { slot_id: Number(slot.id) });
                            showNotice('Rezerwacja została zapisana.');
                            await loadSlots();
                        } catch (err) {
                            showNotice(err.message, true);
                        }
                    });

                    grid.appendChild(btn);
                });

                section.append(heading, grid);
                wrap.appendChild(section);
            });
        } catch (err) {
            showNotice(err.message, true);
        }
    }

    getEl('logoutBtn')?.addEventListener('click', async () => {
        try {
            await api('logout', {});
            location.reload();
        } catch (err) {
            showNotice(err.message, true);
        }
    });

    loadSlots();
}
