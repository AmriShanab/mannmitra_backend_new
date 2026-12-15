<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Chat with {{ $ticket->user->name ?? 'User' }} | MannMitra</title>
    @include('partials.portal-head')
    <link rel="stylesheet" href="{{ asset('css/mm-chat.css') }}?v=2">
</head>
<body>

<div class="chat-layout">

    {{-- ── HEADER ────────────────────────────────────────────── --}}
    <header class="chat-header">
        <div class="ch-left">
            <a href="{{ route('listener.dashboard') }}" class="icon-btn" title="Back to dashboard" aria-label="Back to dashboard">
                <i class="fas fa-chevron-left"></i>
            </a>

            <div class="avatar">{{ strtoupper(substr($ticket->user->name ?? 'G', 0, 1)) }}</div>

            <div style="min-width:0">
                <div class="ch-name">{{ $ticket->user->name ?? 'Guest User' }}</div>
                <div class="ch-status" id="peer-status"><span class="online-dot"></span> Connecting…</div>
            </div>
        </div>

        <div class="ch-right">
            <span class="ticket-badge">ID: {{ $ticket->ticket_id }}</span>

            <button class="icon-btn" id="themeToggle" title="Toggle theme" aria-label="Toggle dark/light mode">
                <i class="fas fa-moon" id="themeIcon"></i>
            </button>

            <button class="btn btn-danger btn-end" id="endSessionBtn"><i class="fas fa-phone-slash"></i> <span>End session</span></button>
        </div>
    </header>

    {{-- ── BODY: Messages ───────────────────────────────────── --}}
    <div class="chat-body">
        <div class="chat-messages" id="chat-messages">

            <div class="system-note">
                <span><i class="far fa-clock"></i>&nbsp; Conversation started at {{ $ticket->created_at->format('h:i A') }}</span>
            </div>

            {{-- Initial request bubble --}}
            <div class="message-wrapper theirs">
                <div class="message-bubble">
                    <strong>Initial request</strong><br>
                    {{ $ticket->subject }}
                </div>
                <span class="message-time">System note</span>
            </div>

            {{-- Dynamically loaded history will appear here via JS --}}

            <div class="message-wrapper theirs typing-wrap" id="typing-indicator" hidden aria-label="The user is typing">
                <div class="message-bubble typing-bubble"><i></i><i></i><i></i></div>
            </div>

        </div>
        <button type="button" class="jump-btn" id="jump-btn" hidden><i class="fas fa-arrow-down"></i> <span>Latest</span></button>
    </div>

    {{-- ── FOOTER / INPUT ────────────────────────────────────── --}}
    <footer class="chat-footer">
        <div class="chat-input-row">
            <input
                type="text"
                class="chat-input"
                id="message-input"
                placeholder="Write a supportive message…"
                autocomplete="off"
                aria-label="Type your message"
            >
            <button type="button" class="btn-send" id="send-btn" aria-label="Send message">
                <i class="fas fa-paper-plane"></i>
            </button>
        </div>
        <div class="input-hint" id="input-hint">Press Enter to send</div>
    </footer>

</div>

{{-- Toast --}}
<div class="toast" id="toast" aria-live="polite"></div>


{{-- ── SCRIPTS ─────────────────────────────────────────────── --}}
<script src="https://cdn.socket.io/4.7.2/socket.io.min.js"></script>
<script>
// ── Config ──────────────────────────────────────────────────
const TICKET_ID   = @json($ticket->ticket_id);
const USER_NAME   = @json(Auth::user()->name);
const USER_ID     = @json((string) Auth::id());
const SOCKET_URL  = @json($rt['socket_url']);
const SOCKET_TOKEN = @json($rt['token']);
const CSRF_TOKEN  = "{{ csrf_token() }}";

// ── DOM Refs ─────────────────────────────────────────────────
const messagesEl   = document.getElementById('chat-messages');
const messageInput = document.getElementById('message-input');
const sendBtn      = document.getElementById('send-btn');
const endBtn       = document.getElementById('endSessionBtn');
const inputHint    = document.getElementById('input-hint');
const aiLoading    = document.getElementById('ai-loading');
const aiList       = document.getElementById('ai-suggestions-list');
const toast        = document.getElementById('toast');
const statusEl     = document.getElementById('peer-status');
const typingEl     = document.getElementById('typing-indicator');
const jumpBtn      = document.getElementById('jump-btn');

// ── Socket Setup ─────────────────────────────────────────────
const socket = io(SOCKET_URL, { auth: { token: SOCKET_TOKEN } });
let hasConnectedBefore = false;
let peerPresent = null;      // null = the server did not say (older server)
let peerWasHere = false;
let peerTyping = false;
let peerTypingTimer = null;

// (Re)join on every connect so a dropped connection recovers by itself.
socket.on('connect', () => {
    socket.emit('join_room', TICKET_ID);
    if (hasConnectedBefore) loadChatHistory(true); // anything missed while offline is in the database
    hasConnectedBefore = true;
    renderStatus();
});
socket.on('disconnect', () => { peerPresent = null; setPeerTyping(false); renderStatus(); });
socket.on('connect_error', (err) => {
    renderStatus();
    if (err.message === 'unauthorized') showToast("Session expired. Please reload this page.");
});

socket.on('presence', (d) => { peerPresent = !!(d && d.present); if (peerPresent) peerWasHere = true; else setPeerTyping(false); renderStatus(); });
socket.on('peer_joined_chat', () => { peerPresent = true; peerWasHere = true; renderStatus(); });
socket.on('peer_left_chat', () => { peerPresent = false; setPeerTyping(false); renderStatus(); });
socket.on('peer_typing', (d) => setPeerTyping(!!(d && d.typing)));

// Incoming messages from the user (real-time). The sender's clock is not trusted: show arrival time.
socket.on('receive_message', (data) => {
    if (String(data.sender_id) !== String(USER_ID)) {
        setPeerTyping(false);
        addMessage(data.message, 'theirs', new Date());
        fetchAiSuggestions(data.message);
    }
});

// Session ended by user side
socket.on('session_ended', () => {
    messageInput.disabled = true;
    messageInput.placeholder = "This session has ended.";
    sendBtn.disabled = true;
    setHint("Session ended.", false);
    setPeerTyping(false);
    sessionEnded = true;
    renderStatus();
    showToast("The user has left the session.");
});

let sessionEnded = false;

// ── Header status & typing indicator ──────────────────────────
function renderStatus() {
    let text, cls;
    if (sessionEnded)              { text = 'Session ended';       cls = 'off'; }
    else if (!socket.connected)    { text = 'Connecting…';         cls = 'off'; }
    else if (peerTyping)           { text = 'typing…';             cls = 'typing'; }
    else if (peerPresent === null) { text = 'Connected';           cls = ''; }
    else if (peerPresent)          { text = 'User is here';        cls = ''; }
    else                           { text = peerWasHere ? 'User stepped away' : 'Waiting for user'; cls = 'warn'; }
    statusEl.className = 'ch-status ' + cls;
    statusEl.innerHTML = '<span class="online-dot"></span> ' + text;
}

function setPeerTyping(on) {
    clearTimeout(peerTypingTimer);
    peerTyping = on;
    if (on) {
        peerPresent = true; peerWasHere = true;
        // If the "stopped" event is lost, the indicator must not stay forever.
        peerTypingTimer = setTimeout(() => setPeerTyping(false), 6000);
    }
    typingEl.hidden = !on;
    if (on) { messagesEl.appendChild(typingEl); stickToBottom(); }
    renderStatus();
}

// What we send: "typing" at most every 3s while writing, "stopped" after a pause or on send.
let typingSentAt = 0, typingIdleTimer = null;
function announceTyping() {
    if (!messageInput.value.trim()) return stopTyping();
    if (Date.now() - typingSentAt >= 3000) {
        typingSentAt = Date.now();
        socket.emit('typing', { room: TICKET_ID, typing: true });
    }
    clearTimeout(typingIdleTimer);
    typingIdleTimer = setTimeout(stopTyping, 3000);
}
function stopTyping() {
    clearTimeout(typingIdleTimer);
    if (!typingSentAt) return;
    typingSentAt = 0;
    socket.emit('typing', { room: TICKET_ID, typing: false });
}
messageInput.addEventListener('input', announceTyping);

// ── Load Chat History ─────────────────────────────────────────
// reload=true: redraw from the database, keeping messages that are still unconfirmed.
async function loadChatHistory(reload = false) {
    try {
        const res = await fetch(`/api/v1/listener/history/${TICKET_ID}`, {
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest'
            },
            credentials: 'include'
        });
        const result = await res.json();
        const rows = (result.status && result.data) ? result.data : [];

        if (reload) {
            // A message we sent that the database already has must not be shown twice.
            const pending = [...messagesEl.querySelectorAll('.message-wrapper.mine.sending, .message-wrapper.mine.failed')];
            const keepFor = [];
            const mine = rows.filter(m => String(m.sender_id) === String(USER_ID));
            pending.forEach(el => {
                const i = mine.findIndex(m => m.message === el.dataset.text && !m.used);
                if (i >= 0) { mine[i].used = true; el.remove(); } else keepFor.push(el);
            });
            messagesEl.querySelectorAll('[data-dyn]').forEach(el => { if (!keepFor.includes(el)) el.remove(); });
            lastMsg = null;
        }

        rows.forEach(msg => {
            const type = (String(msg.sender_id) === String(USER_ID)) ? 'mine' : 'theirs';
            addMessage(msg.message, type, new Date(msg.created_at), { quiet: true });
        });
        // keep unconfirmed ones after the history
        messagesEl.querySelectorAll('.message-wrapper.sending, .message-wrapper.failed').forEach(el => messagesEl.appendChild(el));
        if (typingEl && !typingEl.hidden) messagesEl.appendChild(typingEl);
        jumpToBottom();

        if (reload) return;
        const lastUserMsg = rows.filter(m => String(m.sender_id) !== String(USER_ID)).pop();
        fetchAiSuggestions(lastUserMsg ? lastUserMsg.message : "Hello, I need someone to talk to.");
    } catch (err) {
        console.error("History load error:", err);
        if (!reload) fetchAiSuggestions("Hello, I need someone to talk to.");
    }
}

// ── Send Message ──────────────────────────────────────────────
async function sendMessage() {
    const text = messageInput.value.trim();
    if (!text || messageInput.disabled) return;

    // 1. Show in UI immediately
    const el = addMessage(text, 'mine', new Date(), { state: 'sending' });
    messageInput.value = '';
    stopTyping();
    setHint("Press Enter to send", false);
    jumpToBottom();
    deliver(el, text);
}

// 2. Persist first; only broadcast once the server accepted the message.
async function deliver(el, text) {
    setState(el, 'sending');
    try {
        const res = await fetch('/api/v1/listener/messages', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': CSRF_TOKEN
            },
            credentials: 'include',
            body: JSON.stringify({ ticket_id: TICKET_ID, message: text })
        });
        if (!res.ok) throw new Error('HTTP ' + res.status);

        setState(el, 'sent');
        socket.emit('send_message', {
            room: TICKET_ID,
            message: text,
            sender: USER_NAME,
            sender_id: USER_ID,
            timestamp: new Date().toISOString()
        });
    } catch (err) {
        console.error("Send message error:", err);
        setState(el, 'failed');
        showToast("Message could not be sent. Click it to try again.");
    }
}

function setState(el, state) {
    el.classList.remove('sending', 'sent', 'failed');
    el.classList.add(state);
    const status = el.querySelector('.message-status');
    if (status) status.innerHTML = state === 'failed' ? '<i class="fas fa-exclamation-circle"></i> Not sent · Click to retry'
                                 : state === 'sending' ? '<i class="far fa-clock"></i>'
                                 : '<i class="fas fa-check"></i>';
}

// ── End Session ───────────────────────────────────────────────
endBtn.addEventListener('click', async () => {
    if (!(await MM.confirm('The user will be notified that the session has ended.', { title: 'End this session?', okText: 'End session', danger: true }))) return;

    try {
        const res = await fetch('/api/v1/listener/end-session', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': CSRF_TOKEN
            },
            credentials: 'include',
            body: JSON.stringify({ ticket_id: TICKET_ID })
        });
        const result = await res.json();

        if (result.status) {
            socket.emit('end_session', { room: TICKET_ID });
            showToast("Session ended.");
            setTimeout(() => {
                window.location.href = "{{ route('listener.dashboard') }}";
            }, 1200);
        } else {
            MM.toast("Could not end session: " + (result.message || "Unknown error"), 'error');
        }
    } catch (err) {
        console.error("End session error:", err);
        MM.toast("An error occurred. Please try again.", 'error');
    }
});

// ── Send on Enter / Button ────────────────────────────────────
messageInput.addEventListener('keydown', (e) => {
    if (e.key === 'Enter' && !e.shiftKey) {
        e.preventDefault();
        sendMessage();
    }
});

sendBtn.addEventListener('click', sendMessage);

// ── Add Message to UI ─────────────────────────────────────────
// Consecutive messages from one person (within 5 minutes) form a group: one time, round corners only at the ends.
let lastMsg = null; // { el, type, date }

function clock(date) {
    return date.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
}

function dayLabel(date) {
    const today = new Date(); const y = new Date(); y.setDate(today.getDate() - 1);
    if (date.toDateString() === today.toDateString()) return 'Today';
    if (date.toDateString() === y.toDateString()) return 'Yesterday';
    return date.toLocaleDateString([], { day: 'numeric', month: 'short', year: 'numeric' });
}

function addMessage(text, type, date = new Date(), opts = {}) {
    if (!(date instanceof Date) || isNaN(date)) date = new Date();

    if (!lastMsg || lastMsg.date.toDateString() !== date.toDateString()) {
        const sep = document.createElement('div');
        sep.className = 'system-note';
        sep.dataset.dyn = '1';
        sep.innerHTML = `<span>${dayLabel(date)}</span>`;
        messagesEl.appendChild(sep);
        lastMsg = null;
    }

    const grouped = lastMsg && lastMsg.type === type && (date - lastMsg.date) < 5 * 60 * 1000;
    if (grouped) lastMsg.el.classList.remove('last');

    const wrapper = document.createElement('div');
    wrapper.className = `message-wrapper ${type} last ${grouped ? 'grouped' : 'first'}` + (opts.quiet ? ' quiet' : '');
    wrapper.dataset.dyn = '1';
    wrapper.dataset.text = text;
    wrapper.innerHTML = `
        <div class="message-bubble">${escapeHtml(text)}</div>
        <span class="message-time">${clock(date)}</span>
        ${type === 'mine' ? '<span class="message-status"></span>' : ''}
    `;
    wrapper.addEventListener('click', () => { if (wrapper.classList.contains('failed')) deliver(wrapper, text); });
    messagesEl.appendChild(wrapper);
    if (type === 'mine') setState(wrapper, opts.state || 'sent');
    lastMsg = { el: wrapper, type, date };

    if (!opts.quiet) {
        if (typingEl && !typingEl.hidden) messagesEl.appendChild(typingEl);
        if (type === 'mine') jumpToBottom(); else stickToBottom(true);
    }
    return wrapper;
}

// Follow new messages only while the listener is at the bottom; otherwise offer a button.
function nearBottom() {
    return messagesEl.scrollHeight - messagesEl.scrollTop - messagesEl.clientHeight < 120;
}
let unseen = 0;
function stickToBottom(incoming = false) {
    if (nearBottom()) { jumpToBottom(); return; }
    if (incoming) { unseen++; showJump(); }
}
function jumpToBottom() {
    messagesEl.scrollTo({ top: messagesEl.scrollHeight, behavior: 'smooth' });
    unseen = 0; showJump();
}
function showJump() {
    jumpBtn.hidden = nearBottom() && unseen === 0;
    jumpBtn.querySelector('span').textContent = unseen ? `${unseen} new message${unseen > 1 ? 's' : ''}` : 'Latest';
}
messagesEl.addEventListener('scroll', () => { if (nearBottom()) unseen = 0; showJump(); });
jumpBtn.addEventListener('click', jumpToBottom);

function escapeHtml(str) {
    return str
        .replace(/&/g, "&amp;")
        .replace(/</g, "&lt;")
        .replace(/>/g, "&gt;")
        .replace(/"/g, "&quot;");
}

// ── AI Suggestions ────────────────────────────────────────────
// Debounce: only fetch if no new message arrives within 400ms
let aiDebounceTimer = null;

function fetchAiSuggestions(lastUserMessage) {
    // The suggestions sidebar is currently commented out of the page; nothing to update.
    if (!aiLoading || !aiList) return;
    clearTimeout(aiDebounceTimer);

    // Show loading state
    aiLoading.style.display = 'flex';
    aiList.style.display = 'none';
    aiList.innerHTML = '';
    setHint("Generating suggestions…", true);

    aiDebounceTimer = setTimeout(async () => {
        try {
            const response = await fetch('/api/v1/listener/ai-suggestions', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': CSRF_TOKEN
                },
                credentials: 'include',
                body: JSON.stringify({
                    ticket_id: TICKET_ID,
                    last_user_message: lastUserMessage
                })
            });

            const result = await response.json();

            if (result.status && result.suggestions && result.suggestions.length > 0) {
                renderSuggestions(result.suggestions);
            } else {
                renderSuggestions([
                    "I hear you. Thank you for sharing that with me.",
                    "That sounds really difficult. Can you tell me more?",
                    "You're not alone in this. I'm here."
                ]);
            }
        } catch (err) {
            console.error("AI suggestion error:", err);
            renderSuggestions([
                "I hear you. Thank you for sharing that with me.",
                "That sounds really difficult. Can you tell me more?",
                "You're not alone in this. I'm here."
            ]);
        }
    }, 400);
}

function renderSuggestions(suggestions) {
    aiLoading.style.display = 'none';
    aiList.innerHTML = '';
    aiList.style.display = 'flex';

    suggestions.forEach((text) => {
        const card = document.createElement('div');
        card.className = 'suggestion-card';
        card.innerHTML = `
            <p class="suggestion-text">${escapeHtml(text)}</p>
            <div class="suggestion-use">
                <i class="fas fa-level-down-alt"></i> Use this
            </div>
        `;
        card.addEventListener('click', () => {
            messageInput.value = text;
            messageInput.focus();
            setHint("Suggestion loaded — edit freely before sending", true);
            showToast("Suggestion loaded into the input");
        });
        aiList.appendChild(card);
    });

    setHint("Press Enter to send", false);
}

// ── Hint text helper ──────────────────────────────────────────
function setHint(text, active) {
    inputHint.textContent = text;
    inputHint.classList.toggle('active', active);
}

// ── Toast helper ──────────────────────────────────────────────
let toastTimer;
function showToast(msg) {
    toast.textContent = msg;
    toast.classList.add('show');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => toast.classList.remove('show'), 2500);
}

// ── Bootstrap ─────────────────────────────────────────────────
window.addEventListener('load', () => loadChatHistory());
</script>
<script src="{{ asset('js/mm-portal.js') }}"></script>
</body>
</html>