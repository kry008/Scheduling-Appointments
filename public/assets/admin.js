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

    const response = await fetch(`admin.php?api=${action}`, options);
    const json = await response.json().catch(() => ({ error: 'Błąd odpowiedzi.' }));

    if (!response.ok) {
        throw new Error(json.error || 'Wystąpił błąd.');
    }

    return json;
}

function showMessage(id, text, isError = false) {
    const el = getEl(id);
    if (el) {
        el.textContent = text;
        el.className = 'small mt-3 ' + (isError ? 'text-danger' : 'text-success');
    }
}

function toInputDateTime(value) {
    return value.replace(' ', 'T').slice(0, 16);
}

function formatDateTime(value) {
    return new Date(value.replace(' ', 'T')).toLocaleString('pl-PL', {
        dateStyle: 'medium',
        timeStyle: 'short'
    });
}

if (!window.ADMIN_LOGGED) {
    getEl('adminLogin')?.addEventListener('click', async () => {
        try {
            await api('login', {
                username: getEl('adminUser').value,
                password: getEl('adminPass').value
            });
            location.reload();
        } catch (err) {
            showMessage('adminNotice', err.message, true);
        }
    });
} else {
    function plural(n, one, few, many) {
        if (n === 1) return one;
        const mod10 = n % 10;
        const mod100 = n % 100;
        return mod10 >= 2 && mod10 <= 4 && (mod100 < 12 || mod100 > 14) ? few : many;
    }

    function formatTime(value) {
        return new Date(value.replace(' ', 'T')).toLocaleTimeString('pl-PL', {
            hour: '2-digit',
            minute: '2-digit'
        });
    }

    function formatDay(value) {
        return new Date(value.replace(' ', 'T')).toLocaleDateString('pl-PL', {
            weekday: 'long',
            day: 'numeric',
            month: 'long',
            year: 'numeric'
        });
    }

    function makeButton(label, className, onClick) {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = `btn btn-sm ${className}`;
        btn.textContent = label;
        btn.onclick = onClick;
        return btn;
    }

    function renderSlot(slot) {
        const booked = Number(slot.booked);
        const capacity = Number(slot.capacity);
        const hidden = Boolean(Number(slot.is_hidden));

        const row = document.createElement('div');
        row.className = 'admin-slot' + (hidden ? ' is-hidden' : '');

        const line = document.createElement('div');
        line.className = 'slot-line';

        const time = document.createElement('span');
        time.className = 'slot-time';
        time.textContent = `${formatTime(slot.starts_at)}–${formatTime(slot.ends_at)}`;

        const occupancy = document.createElement('span');
        occupancy.className = 'badge ' + (booked >= capacity
            ? 'text-bg-danger'
            : booked > 0 ? 'text-bg-warning' : 'text-bg-light border');
        occupancy.textContent = `${booked}/${capacity}`;
        occupancy.title = 'Zajęte miejsca';

        line.append(time, occupancy);

        if (hidden) {
            const hiddenBadge = document.createElement('span');
            hiddenBadge.className = 'badge text-bg-secondary';
            hiddenBadge.textContent = 'ukryty';
            line.append(hiddenBadge);
        }

        const actions = document.createElement('div');
        actions.className = 'slot-actions';
        actions.append(
            makeButton('Edytuj', 'btn-outline-primary', () => {
                getEl('slotId').value = slot.id;
                getEl('slotStart').value = toInputDateTime(slot.starts_at);
                getEl('slotEnd').value = toInputDateTime(slot.ends_at);
                getEl('slotCapacity').value = slot.capacity;
                getEl('cancelEdit').classList.remove('d-none');
                getEl('saveSlot').textContent = 'Zapisz zmiany';
                window.scrollTo({ top: 0, behavior: 'smooth' });
            }),
            makeButton(hidden ? 'Pokaż' : 'Ukryj', 'btn-outline-secondary', async () => {
                try {
                    await api('toggle-slot', { id: Number(slot.id) });
                    loadSlots();
                } catch (err) {
                    alert(err.message);
                }
            })
        );
        line.append(actions);
        row.append(line);

        const people = slot.people || [];
        if (people.length) {
            const details = document.createElement('details');
            details.className = 'slot-people';
            details.dataset.slotId = slot.id;
            if (openSlotIds.has(String(slot.id))) {
                details.open = true;
            }

            const summary = document.createElement('summary');
            summary.textContent = `${people.length} ${plural(people.length, 'osoba', 'osoby', 'osób')}`;

            const list = document.createElement('ul');
            people.forEach((person) => {
                const item = document.createElement('li');
                const name = document.createElement('strong');
                name.textContent = person.full_name;
                const email = document.createElement('span');
                email.textContent = person.email;
                item.append(name, email);
                list.append(item);
            });

            details.append(summary, list);
            row.append(details);
        }

        return row;
    }

    const openSlotIds = new Set();

    async function loadSlots() {
        const box = getEl('adminSlots');
        openSlotIds.clear();
        box.querySelectorAll('details.slot-people[open]').forEach((el) => openSlotIds.add(el.dataset.slotId));

        try {
            const data = await api('slots', null, 'GET');
            box.innerHTML = '';

            if (!data.slots.length) {
                box.textContent = 'Brak terminów.';
                return;
            }

            const days = new Map();
            data.slots.forEach((slot) => {
                const key = slot.starts_at.slice(0, 10);
                if (!days.has(key)) days.set(key, []);
                days.get(key).push(slot);
            });

            days.forEach((slots) => {
                slots.sort((a, b) => a.starts_at.localeCompare(b.starts_at));

                const day = document.createElement('div');
                day.className = 'slot-day';

                const head = document.createElement('div');
                head.className = 'slot-day-head';
                const dayName = document.createElement('span');
                dayName.textContent = formatDay(slots[0].starts_at);
                const booked = slots.reduce((sum, s) => sum + Number(s.booked), 0);
                const capacity = slots.reduce((sum, s) => sum + Number(s.capacity), 0);
                const summary = document.createElement('span');
                summary.textContent = `${slots.length} ${plural(slots.length, 'termin', 'terminy', 'terminów')} · ${booked}/${capacity}`;
                head.append(dayName, summary);

                day.append(head, ...slots.map(renderSlot));
                box.append(day);
            });
        } catch (err) {
            showMessage('adminSlots', err.message, true);
        }
    }

    function resetSlotForm() {
        getEl('slotId').value = '';
        getEl('slotStart').value = '';
        getEl('slotEnd').value = '';
        getEl('slotCapacity').value = 1;
        getEl('cancelEdit').classList.add('d-none');
        getEl('saveSlot').textContent = 'Zapisz termin';
    }

    getEl('saveSlot').onclick = async () => {
        try {
            await api('save-slot', {
                id: Number(getEl('slotId').value || 0),
                starts_at: getEl('slotStart').value,
                ends_at: getEl('slotEnd').value,
                capacity: Number(getEl('slotCapacity').value)
            });
            resetSlotForm();
            loadSlots();
        } catch (err) {
            alert(err.message);
        }
    };

    getEl('bulkSave').onclick = async () => {
        try {
            const result = await api('bulk-slots', {
                date: getEl('bulkDate').value,
                start_time: getEl('bulkStart').value,
                end_time: getEl('bulkEnd').value,
                duration: Number(getEl('bulkDuration').value),
                break: Number(getEl('bulkBreak').value || 0),
                capacity: Number(getEl('bulkCapacity').value || 1)
            });
            showMessage('bulkNotice', `Utworzono terminów: ${result.created}.`);
            loadSlots();
        } catch (err) {
            showMessage('bulkNotice', err.message, true);
        }
    };

    getEl('cancelEdit').onclick = resetSlotForm;
    getEl('refreshSlots').onclick = loadSlots;
    getEl('refreshClients').onclick = loadClients;

    getEl('adminLogout').onclick = async () => {
        try {
            await api('logout', {});
            location.reload();
        } catch (err) {
            alert(err.message);
        }
    };

    getEl('importForm').onsubmit = async (e) => {
        e.preventDefault();
        try {
            const formData = new FormData(e.target);
            const res = await fetch('admin.php?api=import', {
                method: 'POST',
                headers: { 'X-CSRF-Token': window.APP_CSRF },
                body: formData
            });
            const json = await res.json();
            if (!res.ok) {
                throw new Error(json.error);
            }
            showMessage(
                'importNotice',
                `Import zakończony. Dodano: ${json.added}, zaktualizowano: ${json.updated}, pominięto: ${json.skipped}.`
            );
            e.target.reset();
            loadClients();
        } catch (err) {
            showMessage('importNotice', err.message, true);
        }
    };

    let allClients = [];

    function normalize(text) {
        return String(text || '')
            .toLocaleLowerCase('pl-PL')
            .replace(/ł/g, 'l')
            .normalize('NFD')
            .replace(/[\u0300-\u036f]/g, '');
    }

    function appendHighlighted(parent, text, terms) {
        const value = String(text || '');
        if (!terms.length) {
            parent.textContent = value;
            return;
        }

        // Normalizacja zachowuje długość znaków dla polskich liter, więc indeksy się pokrywają.
        const normalized = normalize(value);
        const marks = new Array(value.length).fill(false);
        terms.forEach((term) => {
            let idx = normalized.indexOf(term);
            while (idx !== -1 && term) {
                for (let i = idx; i < idx + term.length; i++) marks[i] = true;
                idx = normalized.indexOf(term, idx + term.length);
            }
        });

        if (normalized.length !== value.length) {
            parent.textContent = value;
            return;
        }

        let i = 0;
        while (i < value.length) {
            const marked = marks[i];
            let j = i;
            while (j < value.length && marks[j] === marked) j++;
            const chunk = value.slice(i, j);
            if (marked) {
                const mark = document.createElement('mark');
                mark.textContent = chunk;
                parent.append(mark);
            } else {
                parent.append(document.createTextNode(chunk));
            }
            i = j;
        }
    }

    function renderClients() {
        const box = getEl('clientList');
        const count = getEl('clientCount');
        const terms = normalize(getEl('clientSearch').value).split(/\s+/).filter(Boolean);
        const filter = getEl('clientFilter').value;

        box.innerHTML = '';

        if (!allClients.length) {
            box.textContent = 'Brak osób w bazie.';
            count.textContent = '';
            return;
        }

        const matches = allClients.filter((client) => {
            if (filter === 'booked' && !client.starts_at) return false;
            if (filter === 'free' && client.starts_at) return false;
            const haystack = normalize(`${client.full_name} ${client.email}`);
            return terms.every((term) => haystack.includes(term));
        });

        count.textContent = `Znaleziono: ${matches.length} z ${allClients.length}`;

        if (!matches.length) {
            box.textContent = 'Brak pasujących osób.';
            return;
        }

        const fragment = document.createDocumentFragment();
        matches.forEach((client) => {
            const row = document.createElement('div');
            row.className = 'client-row';

            const info = document.createElement('div');
            const name = document.createElement('div');
            name.className = 'fw-semibold text-dark';
            appendHighlighted(name, client.full_name, terms);

            const email = document.createElement('div');
            email.className = 'small text-secondary';
            appendHighlighted(email, client.email, terms);

            info.append(name, email);

            const badge = document.createElement('span');
            if (client.starts_at) {
                badge.className = 'badge text-bg-success';
                badge.textContent = 'Zapisany: ' + formatDateTime(client.starts_at);
            } else {
                badge.className = 'badge text-bg-secondary';
                badge.textContent = 'Brak terminu';
            }

            row.append(info, badge);
            fragment.append(row);
        });
        box.append(fragment);
    }

    async function loadClients() {
        try {
            const data = await api('clients', null, 'GET');
            allClients = data.clients;
            renderClients();
        } catch (err) {
            showMessage('clientList', err.message, true);
        }
    }

    getEl('clientSearch').addEventListener('input', renderClients);
    getEl('clientFilter').addEventListener('change', renderClients);

    loadSlots();
    loadClients();
}
