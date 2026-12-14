<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dr. {{ $user->name }} | MannMitra</title>
    @include('partials.portal-head')
    <script src="https://cdn.jsdelivr.net/npm/fullcalendar@6.1.10/index.global.min.js"></script>

    <style>
        /* Notifications */
        .notif-wrap { position: relative; }
        .notif-badge { position: absolute; top: -6px; right: -6px; min-width: 20px; height: 20px; padding: 0 5px; border-radius: 10px; background: var(--danger); color: #fff; font-size: 11px; font-weight: 800; display: none; align-items: center; justify-content: center; border: 2px solid var(--bg); }
        .notif-panel { position: absolute; right: 0; top: 54px; width: 370px; max-width: 92vw; max-height: 460px; overflow-y: auto; background: var(--card); border: 1px solid var(--line); border-radius: 18px; box-shadow: var(--shadow); display: none; z-index: 80; }
        .notif-panel.open { display: block; }
        .notif-head { display: flex; justify-content: space-between; align-items: center; padding: 14px 18px; border-bottom: 1px solid var(--line); font-weight: 800; position: sticky; top: 0; background: var(--card); }
        .notif-head button { border: 0; background: none; color: var(--indigo); font-size: .78rem; font-weight: 700; cursor: pointer; }
        html[data-theme="dark"] .notif-head button { color: var(--sky); }
        .notif-item { padding: 13px 18px; border-bottom: 1px solid var(--line); cursor: pointer; position: relative; }
        .notif-item:hover { background: var(--soft); }
        .notif-item.unread { background: color-mix(in srgb, var(--sky) 10%, transparent); padding-left: 28px; }
        .notif-item.unread::before { content: ""; position: absolute; left: 12px; top: 20px; width: 8px; height: 8px; border-radius: 50%; background: var(--grad); }
        .notif-item .t { font-weight: 700; font-size: .88rem; }
        .notif-item .b { font-size: .82rem; color: var(--muted); margin-top: 2px; }
        .notif-item .w { font-size: .72rem; color: var(--faint); margin-top: 4px; font-weight: 600; }
        .notif-empty { padding: 34px 16px; text-align: center; color: var(--faint); font-size: .9rem; }

        /* Agenda */
        .agenda-time { color: var(--indigo); font-weight: 800; font-size: .82rem; }
        html[data-theme="dark"] .agenda-time { color: var(--sky); }
        .section-title { display: flex; align-items: center; justify-content: space-between; margin-bottom: 16px; }
        .section-title h3 { font-size: 1.08rem; font-weight: 800; }
        .loading { text-align: center; padding: 34px; color: var(--faint); }
        .mode-chip { display: inline-flex; gap: 6px; align-items: center; padding: 2px 10px; border-radius: 999px; background: var(--soft); font-size: .72rem; font-weight: 700; color: var(--muted); }

        /* Schedule view */
        .legend { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; margin-bottom: 16px; }
        .legend .lg { display: inline-flex; align-items: center; gap: 8px; padding: 5px 14px; border-radius: 999px; background: var(--card); border: 1px solid var(--line); font-size: .78rem; font-weight: 700; color: var(--muted); }
        .legend .lg i { width: 9px; height: 9px; border-radius: 50%; display: inline-block; }
        #calendar { background: var(--card); border: 1px solid var(--line); border-radius: var(--r); box-shadow: var(--shadow); padding: 24px; }

        /* FullCalendar skin */
        .fc { --fc-border-color: var(--line); --fc-page-bg-color: transparent; --fc-neutral-bg-color: var(--soft); --fc-today-bg-color: color-mix(in srgb, var(--sky) 14%, transparent); --fc-list-event-hover-bg-color: var(--soft); font-family: var(--font); }
        .fc .fc-toolbar-title { font-weight: 800; font-size: 1.25rem; letter-spacing: -.01em; }
        .fc .fc-button { background: var(--soft); border: 1px solid var(--line); color: var(--muted); font-weight: 700; border-radius: 10px; text-transform: capitalize; box-shadow: none !important; padding: 7px 14px; }
        .fc .fc-button:hover { background: var(--card); color: var(--indigo); border-color: var(--sky); }
        .fc .fc-button-primary:not(:disabled).fc-button-active, .fc .fc-button-primary:not(:disabled):active { background: var(--grad); color: #fff; border-color: transparent; }
        .fc .fc-button-primary:disabled { opacity: .5; }
        .fc .fc-col-header-cell-cushion, .fc .fc-daygrid-day-number { color: var(--muted); font-weight: 700; font-size: .82rem; text-decoration: none; }
        .fc .fc-day-today .fc-daygrid-day-number { color: var(--indigo); }
        .fc .fc-event { border-radius: 8px; padding: 2px 6px; border: 0; font-weight: 600; font-size: .78rem; cursor: pointer; }
        .fc-theme-standard .fc-scrollgrid { border-radius: 14px; overflow: hidden; }
        .fc a { color: inherit; }

        @media (max-width: 600px) {
            #calendar { padding: 12px; }
            .fc .fc-toolbar { flex-direction: column; gap: 10px; }
            .notif-panel { position: fixed; left: 12px; right: 12px; top: 70px; width: auto; max-width: none; }
        }
    </style>
</head>
<body>

@php
    $hour = (int) \Carbon\Carbon::now()->format('G');
    $greeting = $hour < 12 ? 'morning' : ($hour < 17 ? 'afternoon' : 'evening');
@endphp

{{-- ── TOP BAR ─────────────────────────────────────────────── --}}
<header class="pt-topbar">
    <div class="pt-topbar-in">
        <a class="pt-brand" href="{{ route('psychiatrist.dashboard') }}">
            <img src="{{ asset('images/app_icon.png') }}" alt="MannMitra">
            <span class="bn">MannMitra</span>
            <span class="role-pill">Doctor</span>
        </a>

        <nav class="pt-nav">
            <button type="button" class="on" id="tab-dashboard" onclick="switchTab('dashboard')"><i class="fas fa-table-columns"></i> Dashboard</button>
            <button type="button" id="tab-schedule" onclick="switchTab('schedule')"><i class="fas fa-calendar-check"></i> Full schedule</button>
            <button type="button" id="tab-availability" onclick="switchTab('availability')"><i class="fas fa-user-pen"></i> My availability</button>
        </nav>

        <div class="pt-right">
            <div class="notif-wrap">
                <button type="button" class="icon-btn" id="notifBtn" aria-label="Notifications">
                    <i class="fas fa-bell"></i>
                    <span class="notif-badge" id="notifBadge">0</span>
                </button>
                <div class="notif-panel" id="notifPanel">
                    <div class="notif-head">
                        <span>Notifications</span>
                        <button type="button" id="notifReadAll">Mark all read</button>
                    </div>
                    <div id="notifList"><div class="notif-empty">Loading…</div></div>
                </div>
            </div>

            <div class="user-chip">
                <div class="avatar sm">{{ strtoupper(substr($user->name, 0, 1)) }}</div>
                <span class="nm">Dr. {{ $user->name }}</span>
            </div>

            <button class="icon-btn" id="themeToggle" aria-label="Toggle dark/light mode"><i class="fas fa-moon" id="themeIcon"></i></button>

            <form action="{{ route('admin.logout') }}" method="POST" style="margin:0">
                @csrf
                <button type="submit" class="icon-btn" title="Sign out" aria-label="Sign out"><i class="fas fa-right-from-bracket"></i></button>
            </form>
        </div>
    </div>
</header>

<main class="pt-page">

    {{-- ── DASHBOARD VIEW ── --}}
    <div id="view-dashboard">

        <section class="hero-card">
            <div class="hero-top">
                <div>
                    <h1>Good {{ $greeting }}, Dr. {{ $user->name }}</h1>
                    <p id="page-subtitle">Here is your daily overview: new requests and today's sessions at a glance.</p>
                </div>
                <span class="hero-date"><i class="far fa-calendar"></i>&nbsp; {{ \Carbon\Carbon::now()->format('D, d M Y') }}</span>
            </div>
        </section>

        <section class="stats">
            <div class="stat">
                <div class="stat-ic warn"><i class="fas fa-clock"></i></div>
                <div><div class="stat-label">Pending requests</div><div class="stat-value" id="stat-pending">0</div></div>
            </div>
            <div class="stat">
                <div class="stat-ic"><i class="fas fa-video"></i></div>
                <div><div class="stat-label">Today's sessions</div><div class="stat-value" id="stat-today">0</div></div>
            </div>
        </section>

        <section class="card" id="cancel-card" style="margin-bottom:18px;display:none">
            <div class="card-head">
                <h2 class="card-title"><i class="fas fa-calendar-xmark"></i> Cancellation requests</h2>
                <span class="badge warn" id="badge-cancel-count">0</span>
            </div>
            <div id="cancel-container"></div>
        </section>

        <section class="card" style="margin-bottom:18px">
            <div class="card-head">
                <h2 class="card-title"><i class="fas fa-calendar-check"></i> Upcoming sessions</h2>
            </div>
            <div id="upcoming-container"><div class="loading">Loading…</div></div>
        </section>

        <div class="grid-7-5">
            <section class="card">
                <div class="card-head">
                    <h2 class="card-title"><i class="fas fa-user-clock"></i> Incoming requests</h2>
                    <span class="badge warn" id="badge-pending-count">0 New</span>
                </div>
                <div id="pending-container"><div class="loading">Checking for updates…</div></div>
            </section>

            <section class="card">
                <div class="card-head">
                    <h2 class="card-title"><i class="fas fa-list-check"></i> Today's agenda</h2>
                </div>
                <div id="agenda-container" style="margin-bottom:16px"></div>
                <button class="btn btn-soft btn-block" onclick="switchTab('schedule')"><i class="far fa-calendar-days"></i> Open full calendar</button>
            </section>
        </div>
    </div>

    {{-- ── SCHEDULE VIEW ── --}}
    <div id="view-schedule" class="hidden">
        <div class="section-title">
            <h3>Full schedule</h3>
        </div>
        <div class="legend">
            <span class="lg"><i style="background:#5b5fe6"></i>Confirmed</span>
            <span class="lg"><i style="background:#12a37a"></i>Completed</span>
            <span class="lg"><i style="background:#64748b"></i>Closed</span>
            <span class="lg"><i style="background:#d6455d"></i>Cancelled</span>
            <span class="lg"><i style="background:#e08a00"></i>Pending</span>
        </div>
        <div id="calendar"></div>
    </div>

    {{-- ── AVAILABILITY VIEW ── --}}
    <div id="view-availability" class="hidden">
        <section class="card">
            <div class="card-head">
                <h2 class="card-title"><i class="fas fa-user-pen"></i> My profile and weekly hours</h2>
            </div>
            <p style="margin-bottom:14px">Patients can book you only after you save at least one working day. Times are Indian Standard Time.</p>
            <form id="profile-form" onsubmit="saveProfile(event)" style="display:grid;gap:10px;max-width:640px">
                <label>Qualification <input id="pf-qualification" maxlength="150" style="width:100%;padding:8px"></label>
                <label>Languages you speak <input id="pf-languages" maxlength="150" style="width:100%;padding:8px"></label>
                <label>Short introduction <textarea id="pf-bio" maxlength="600" rows="3" style="width:100%;padding:8px"></textarea></label>
                <div id="pf-hours" style="display:grid;gap:8px"></div>
                <div><button type="submit" class="btn btn-primary">Save</button></div>
            </form>
        </section>
    </div>

</main>

<script>
    const API_BASE = '/api/v1';
    const HEADERS = {
        'Accept': 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        'X-CSRF-TOKEN': '{{ csrf_token() }}'
    };

    const escHtml = (v) => String(v ?? '').replace(/[&<>"']/g, (c) =>
        ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

    document.addEventListener('DOMContentLoaded', () => {
        loadPendingRequests();
        loadAgenda();
        loadCancelRequests();
        setInterval(loadCancelRequests, 60000);
        loadUpcoming();
        setInterval(loadUpcoming, 60000);
    });

    // PROFILE AND HOURS
    const DAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

    async function loadProfile() {
        document.getElementById('pf-hours').innerHTML = DAYS.map((name, i) => `
            <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
                <label style="width:130px"><input type="checkbox" id="day-${i}"> ${name}</label>
                <input type="time" id="start-${i}" value="10:00"> to <input type="time" id="end-${i}" value="18:00">
            </div>`).join('');
        const res = await fetch(`${API_BASE}/therapist/me`, { headers: HEADERS });
        const json = await res.json();
        if (!json.status) return;
        ['qualification', 'languages', 'bio'].forEach(k => document.getElementById(`pf-${k}`).value = json.data[k]);
        json.data.hours.forEach(h => {
            document.getElementById(`day-${h.weekday}`).checked = true;
            document.getElementById(`start-${h.weekday}`).value = h.start;
            document.getElementById(`end-${h.weekday}`).value = h.end;
        });
    }

    async function saveProfile(event) {
        event.preventDefault();
        const body = {
            qualification: document.getElementById('pf-qualification').value,
            languages: document.getElementById('pf-languages').value,
            bio: document.getElementById('pf-bio').value,
            hours: DAYS.map((_, i) => i)
                .filter(i => document.getElementById(`day-${i}`).checked)
                .map(i => ({ weekday: i, start: document.getElementById(`start-${i}`).value, end: document.getElementById(`end-${i}`).value }))
        };
        try {
            const res = await fetch(`${API_BASE}/therapist/me`, {
                method: 'PUT',
                headers: { ...HEADERS, 'Content-Type': 'application/json' },
                body: JSON.stringify(body)
            });
            const json = await res.json();
            MM.toast(json.status ? 'Saved.' : (json.message || 'Could not save.'), json.status ? 'success' : 'error');
        } catch (e) {
            MM.toast('Network error. Please check your connection and try again.', 'error');
        }
    }

    // UPCOMING SESSIONS
    async function loadUpcoming() {
        const container = document.getElementById('upcoming-container');
        try {
            const res = await fetch(`${API_BASE}/appointments/my-schedule`, { headers: HEADERS });
            const json = await res.json();
            const list = (json.status ? json.data : [])
                .filter(a => a.status === 'confirmed' && new Date(a.scheduled_at.replace(' ', 'T')) > new Date());
            container.innerHTML = list.length ? list.map(apt => `
                <div class="row-item">
                    <div class="row-main">
                        <div class="row-title">${escHtml(apt.user.name)}</div>
                        <div class="row-meta">
                            <span><i class="far fa-clock"></i>${escHtml(new Date(apt.scheduled_at.replace(' ', 'T')).toLocaleString('en-US', {weekday:'short', month:'short', day:'numeric', hour:'numeric', minute:'2-digit'}))}</span>
                            ${apt.notes ? `<span>${escHtml(apt.notes)}</span>` : ''}
                        </div>
                    </div>
                    <div class="row-actions">
                        <button onclick="cancelSession('${escHtml(apt.appointment_id)}')" class="btn">Cancel &amp; refund</button>
                    </div>
                </div>`).join('') : '<div class="empty"><h5>No upcoming sessions</h5></div>';
        } catch (e) {
            console.error(e);
        }
    }

    async function cancelSession(id) {
        const ok = await MM.confirm('Cancel this session? The patient is refunded in full.', { title: 'Cancel session', okText: 'Cancel & refund', danger: true });
        if (!ok) return;
        try {
            const res = await fetch(`${API_BASE}/appointments/${encodeURIComponent(id)}/therapist-cancel`, { method: 'POST', headers: HEADERS });
            const json = await res.json();
            MM.toast(json.status ? 'Cancelled. The refund has been started.' : (json.message || 'Something went wrong.'), json.status ? 'success' : 'error');
            loadUpcoming();
            loadAgenda();
        } catch (e) {
            MM.toast('Network error. Please check your connection and try again.', 'error');
        }
    }

    // TABS
    let calendarInitialized = false;

    function switchTab(tab) {
        document.querySelectorAll('.pt-nav button').forEach(el => el.classList.remove('on'));
        document.getElementById(`tab-${tab}`).classList.add('on');

        document.getElementById('view-availability').classList.toggle('hidden', tab !== 'availability');

        if (tab === 'availability') {
            document.getElementById('view-dashboard').classList.add('hidden');
            document.getElementById('view-schedule').classList.add('hidden');
            loadProfile();
        } else if (tab === 'dashboard') {
            document.getElementById('view-dashboard').classList.remove('hidden');
            document.getElementById('view-schedule').classList.add('hidden');
            loadPendingRequests();
        } else {
            document.getElementById('view-dashboard').classList.add('hidden');
            document.getElementById('view-schedule').classList.remove('hidden');
            if (!calendarInitialized) {
                initCalendar();
                calendarInitialized = true;
            }
        }
    }

    // HELPER: Get Color based on Status
    function getStatusColor(status) {
        switch (status.toLowerCase()) {
            case 'confirmed': return '#5b5fe6';   // Indigo – upcoming
            case 'completed': return '#12a37a';   // Green – done
            case 'closed': return '#64748b';      // Slate – archived
            case 'cancelled':
            case 'expired': return '#d6455d';     // Red
            case 'pending': return '#e08a00';     // Amber – waiting for approval
            default: return '#56b4ea';            // Sky
        }
    }

    // CALENDAR INITIALIZATION
    function initCalendar() {
        var calendar = new FullCalendar.Calendar(document.getElementById('calendar'), {
            initialView: 'dayGridMonth',
            headerToolbar: {
                left: 'prev,next today',
                center: 'title',
                right: 'dayGridMonth,timeGridWeek,timeGridDay'
            },
            height: 'auto',

            // 1. Fetch Events
            events: async (info, success, failure) => {
                try {
                    const res = await fetch(`${API_BASE}/appointments/my-schedule`, {
                        headers: HEADERS
                    });
                    const json = await res.json();

                    if (json.status) {
                        success(json.data.map(apt => ({
                            title: `${apt.user.name} (${apt.mode})`, // Show Name + Mode
                            start: apt.scheduled_at,
                            url: `/meet/${apt.appointment_id}`,
                            color: getStatusColor(apt.status),
                            extendedProps: {
                                status: apt.status,
                                notes: apt.notes
                            }
                        })));
                    }
                } catch (e) {
                    failure(e);
                }
            },

            // 2. Handle Click (Prevent joining if cancelled/closed)
            eventClick: async (info) => {
                info.jsEvent.preventDefault(); // Stop default browser navigation

                const status = info.event.extendedProps.status;
                const url = info.event.url;

                if (['cancelled', 'expired', 'closed', 'completed'].includes(status)) {
                    MM.toast(`This appointment is ${status} and cannot be joined.`, 'warning');
                } else {
                    if (await MM.confirm(`Join video session with ${info.event.title}?`, { title: 'Join session', okText: 'Join now' })) {
                        window.open(url, '_blank');
                    }
                }
            }
        });
        calendar.render();
    }

    // DATA FETCH
    async function loadPendingRequests() {
        const container = document.getElementById('pending-container');
        try {
            const res = await fetch(`${API_BASE}/appointments/pending`, {
                headers: HEADERS
            });
            const json = await res.json();

            if (json.status && json.data.length > 0) {
                document.getElementById('stat-pending').innerText = json.data.length;
                document.getElementById('badge-pending-count').innerText = json.data.length + " New";

                container.innerHTML = json.data.map(apt => `
                    <div class="row-item">
                        <div class="avatar">${escHtml(apt.user.name.charAt(0).toUpperCase())}</div>
                        <div class="row-main">
                            <div class="row-title">${escHtml(apt.user.name)}</div>
                            <div class="row-meta">
                                <span><i class="far fa-clock"></i>${escHtml(new Date(apt.scheduled_at).toLocaleString('en-US', {weekday:'short', month:'short', day:'numeric', hour:'numeric', minute:'2-digit'}))}</span>
                                ${apt.mode ? `<span class="mode-chip"><i class="fas fa-${apt.mode === 'audio' ? 'phone' : 'video'}"></i>${escHtml(apt.mode)}</span>` : ''}
                            </div>
                        </div>
                        <div class="row-actions">
                            <button onclick="acceptAppointment('${escHtml(apt.appointment_id)}')" class="btn btn-primary">Accept <i class="fas fa-check"></i></button>
                        </div>
                    </div>
                `).join('');
            } else {
                container.innerHTML = `<div class="empty"><i class="fas fa-inbox"></i><h5>No new patient requests</h5><p>New requests will appear here.</p></div>`;
                document.getElementById('stat-pending').innerText = "0";
                document.getElementById('badge-pending-count').innerText = "0 New";
            }
        } catch (e) {
            console.error(e);
        }
    }

    async function loadAgenda() {
        const container = document.getElementById('agenda-container');
        try {
            const res = await fetch(`${API_BASE}/appointments/my-schedule`, {
                headers: HEADERS
            });
            const json = await res.json();

            if (json.status && json.data.length > 0) {
                const today = new Date().toISOString().split('T')[0];
                const todaysAppts = json.data.filter(apt => apt.scheduled_at.startsWith(today));

                document.getElementById('stat-today').innerText = todaysAppts.length;

                if (todaysAppts.length > 0) {
                    container.innerHTML = todaysAppts.map(apt => `
                        <div class="row-item agenda">
                            <div class="row-main">
                                <div class="row-title">${escHtml(apt.user.name)}</div>
                                <div class="agenda-time">
                                    <i class="fas fa-${apt.mode === 'audio' ? 'phone' : 'video'}" style="margin-right:6px"></i>${escHtml(new Date(apt.scheduled_at).toLocaleTimeString([], {hour:'2-digit', minute:'2-digit'}))}
                                </div>
                            </div>
                            <div class="row-actions">
                                ${['completed', 'closed', 'cancelled', 'expired'].includes(String(apt.status).toLowerCase())
                                    ? `<span class="badge ${apt.status === 'cancelled' || apt.status === 'expired' ? 'warn' : 'ok'}">${escHtml(apt.status === 'completed' || apt.status === 'closed' ? 'Completed' : apt.status)}</span>`
                                    : `<a href="/meet/${encodeURIComponent(apt.appointment_id)}" class="btn btn-primary">Join</a>`}
                            </div>
                        </div>
                    `).join('');
                } else {
                    container.innerHTML = '<div class="empty"><i class="far fa-calendar-check"></i><h5>Nothing scheduled today</h5><p>Enjoy the breathing room.</p></div>';
                }
            } else {
                container.innerHTML = '<div class="empty"><i class="far fa-calendar-check"></i><h5>Nothing scheduled today</h5><p>Enjoy the breathing room.</p></div>';
            }
        } catch (e) {
            console.error(e);
        }
    }

    async function loadCancelRequests() {
        const card = document.getElementById('cancel-card');
        const container = document.getElementById('cancel-container');
        try {
            const res = await fetch(`${API_BASE}/appointments/my-schedule`, { headers: HEADERS });
            const json = await res.json();
            const reqs = (json.status ? json.data : []).filter(a => a.cancel_requested_at && a.status === 'confirmed');

            card.style.display = reqs.length ? '' : 'none';
            document.getElementById('badge-cancel-count').innerText = reqs.length;

            container.innerHTML = reqs.map(apt => `
                <div class="row-item">
                    <div class="row-main">
                        <div class="row-title">${escHtml(apt.user.name)}</div>
                        <div class="row-meta">
                            <span><i class="far fa-clock"></i>${escHtml(new Date(apt.scheduled_at).toLocaleString('en-US', {weekday:'short', month:'short', day:'numeric', hour:'numeric', minute:'2-digit'}))}</span>
                            <span>Patient asked to cancel. Approving refunds them in full.</span>
                        </div>
                    </div>
                    <div class="row-actions">
                        <button onclick="decideCancel('${escHtml(apt.appointment_id)}', true)" class="btn btn-primary">Approve &amp; refund</button>
                        <button onclick="decideCancel('${escHtml(apt.appointment_id)}', false)" class="btn">Decline</button>
                    </div>
                </div>
            `).join('');
        } catch (e) {
            console.error(e);
        }
    }

    async function decideCancel(id, approve) {
        const msg = approve
            ? "Cancel this appointment and refund the patient in full?"
            : "Decline the cancellation? The appointment stays scheduled.";
        const ok = await MM.confirm(msg, approve
            ? { title: 'Approve cancellation', okText: 'Approve & refund', danger: true }
            : { title: 'Decline cancellation', okText: 'Decline request' });
        if (!ok) return;
        try {
            const res = await fetch(`${API_BASE}/appointments/${encodeURIComponent(id)}/cancel-decision`, {
                method: 'POST',
                headers: { ...HEADERS, 'Content-Type': 'application/json' },
                body: JSON.stringify({ approve })
            });
            const json = await res.json();
            if (json.status) {
                MM.toast(approve ? 'Appointment cancelled. The refund has been started.' : 'Cancellation declined. The appointment stays scheduled.', 'success');
            } else {
                MM.toast(json.message || 'Something went wrong.', 'error');
            }
            loadCancelRequests();
            loadAgenda();
        } catch (e) {
            MM.toast('Network error. Please check your connection and try again.', 'error');
        }
    }

    async function acceptAppointment(id) {
        if (!(await MM.confirm('You will be assigned to this patient and the session will be added to your schedule.', { title: 'Accept this patient?', okText: 'Accept' }))) return;
        try {
            const res = await fetch(`${API_BASE}/appointments/${id}/accept`, {
                method: 'POST',
                headers: HEADERS
            });
            const json = await res.json();
            if (json.status) {
                MM.toast('Patient accepted. The appointment is now on your schedule.', 'success');
                loadPendingRequests();
                loadAgenda();
            } else {
                MM.toast(json.message || 'Could not accept this request.', 'error');
            }
        } catch (e) {
            MM.toast('Network error. Please check your connection and try again.', 'error');
        }
    }
</script>

<script>
    // ---- Notification bell (appointment reminders etc.) ----
    (function () {
        const API = '/api/v1';
        const H = {
            'Accept': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-CSRF-TOKEN': '{{ csrf_token() }}'
        };
        const btn = document.getElementById('notifBtn');
        const panel = document.getElementById('notifPanel');
        const badge = document.getElementById('notifBadge');
        const list = document.getElementById('notifList');
        let items = [];

        const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (c) =>
            ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

        function ago(iso) {
            const mins = Math.max(0, Math.round((Date.now() - new Date(iso).getTime()) / 60000));
            if (mins < 1) return 'Just now';
            if (mins < 60) return mins + ' min ago';
            const h = Math.round(mins / 60);
            if (h < 24) return h + ' hr ago';
            return Math.round(h / 24) + ' day(s) ago';
        }

        function render() {
            const unread = items.filter((n) => !n.isRead).length;
            badge.style.display = unread ? 'flex' : 'none';
            badge.textContent = unread > 99 ? '99+' : unread;

            if (!items.length) {
                list.innerHTML = '<div class="notif-empty">No notifications yet.</div>';
                return;
            }
            list.innerHTML = items.map((n) => `
                <div class="notif-item ${n.isRead ? '' : 'unread'}" data-id="${esc(n.id)}">
                    <div class="t">${esc(n.title)}</div>
                    <div class="b">${esc(n.body)}</div>
                    <div class="w">${esc(ago(n.timestamp))}</div>
                </div>`).join('');
        }

        async function load() {
            try {
                const res = await fetch(`${API}/notifications?limit=30`, { headers: H, credentials: 'same-origin' });
                if (!res.ok) return;
                const json = await res.json();
                if (json.success) { items = json.data; render(); }
            } catch (e) { /* offline: keep what we have */ }
        }

        async function markRead(id) {
            const n = items.find((x) => x.id === id);
            if (!n || n.isRead) return;
            n.isRead = true; render();
            try { await fetch(`${API}/notifications/${encodeURIComponent(id)}/read`, { method: 'POST', headers: H, credentials: 'same-origin' }); } catch (e) {}
        }

        btn.addEventListener('click', (e) => { e.stopPropagation(); panel.classList.toggle('open'); if (panel.classList.contains('open')) load(); });
        document.addEventListener('click', (e) => { if (!panel.contains(e.target)) panel.classList.remove('open'); });
        list.addEventListener('click', (e) => { const el = e.target.closest('.notif-item'); if (el) markRead(el.dataset.id); });
        document.getElementById('notifReadAll').addEventListener('click', async () => {
            items.forEach((n) => (n.isRead = true)); render();
            try { await fetch(`${API}/notifications/read-all`, { method: 'POST', headers: H, credentials: 'same-origin' }); } catch (e) {}
        });

        load();
        setInterval(load, 60000); // pick up new reminders without a page refresh
    })();
</script>
<script src="{{ asset('js/mm-portal.js') }}"></script>
</body>
</html>
