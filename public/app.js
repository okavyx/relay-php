let state = { sessionId: null, token: null, expiresAt: null, isOwner: false };
let refreshInterval = null;
let countdownInterval = null;
let currentSnippets = {};
let currentSnippetTypes = {};
let autoCopyOn = localStorage.getItem('relay-autocopy') === '1';

// THE VISITOR'S CLOCK IS NOT TRUSTED FOR EXPIRY (2026-09-30). Session expiry is
// a server timestamp, so comparing it with Date.now() is only right when the two
// clocks agree. A PC whose clock is more than the 2 hour lifetime ahead (a fresh
// Windows install with the wrong time zone) saw every session as already expired,
// reloaded, and got the same live session straight back, in a loop that made the
// page unusable. serverNow() is the visitor's clock corrected by the offset read
// from the server's HTTP Date header (one second resolution, which is plenty for
// a countdown). No header, or an unreadable one, leaves the offset alone. Guarded
// by clock-check.js.
let clockSkewMs = 0;
function noteServerDate(r) {
  const h = r && r.headers && typeof r.headers.get === 'function' ? r.headers.get('date') : null;
  const t = h ? Date.parse(h) : NaN;
  if (Number.isFinite(t)) clockSkewMs = t - Date.now();
}
function serverNow() { return Date.now() + clockSkewMs; }

// PRIVACY SCREEN (2026-09-24). Hiding is local to THIS screen: it is about who
// can see your display (screen-share, someone over your shoulder), so it never
// touches the other side. Hidden text is taken OUT of the DOM, not blurred, so
// select-all and copy yield only dots; Copy, Select, Reveal and auto-copy all
// refuse a hidden snippet. "Hide all" is sticky: snippets that ARRIVE while it
// is on arrive hidden, which is the case that matters mid screen-share.
// Remembered per tab (sessionStorage) so a reload does not flash text back.
//   hideAll off: a snippet is hidden if it is in hiddenIds.
//   hideAll on:  a snippet is hidden unless it is in shownIds.
// Toggling hideAll clears both sets, so "Show all" really shows all.
//
// SHAPE, NOT TEXT (fix, same day). The first version swapped in a short row of
// dots, which shrank the card and made the whole page jump. Blurring the REAL
// text would keep the size but leave it in the DOM, so Ctrl+A/Ctrl+C would
// still copy it. So every letter and digit is replaced by a random letter and
// the result is blurred. Snippets render in a monospace font, so same length =
// same box. Punctuation and spaces are KEPT on purpose: they are where the
// browser may wrap a long line (hyphens, slashes), and changing them moved the
// wrap points, i.e. the jump came back. Cost: punctuation positions survive,
// blurred; no word or number does. The letters are seeded
// from the snippet ID, never its content, so they carry nothing but the shape
// (which the "N chars" line already discloses) and do not shimmer on the
// 3-second refresh.
function obscureShape(text, seedStr) {
  let h = 2166136261;
  for (const ch of String(seedStr)) { h ^= ch.charCodeAt(0); h = Math.imul(h, 16777619); }
  const rand = () => { h ^= h << 13; h ^= h >>> 17; h ^= h << 5; return (h >>> 0) / 4294967296; };
  const letters = 'abcdefghijklmnopqrstuvwxyz';
  return Array.from(String(text), ch => /[A-Za-z0-9]/.test(ch) ? letters[Math.floor(rand() * 26)] : ch).join('');
}
function loadIdSet(key) {
  try { return new Set(JSON.parse(sessionStorage.getItem(key) || '[]')); } catch { return new Set(); }
}
let hideAll = sessionStorage.getItem('relay-hide-all') === '1';
const hiddenIds = loadIdSet('relay-hidden-ids');
const shownIds = loadIdSet('relay-shown-ids');
let lastSnippetRender = null;
function saveHideState() {
  sessionStorage.setItem('relay-hide-all', hideAll ? '1' : '0');
  sessionStorage.setItem('relay-hidden-ids', JSON.stringify([...hiddenIds]));
  sessionStorage.setItem('relay-shown-ids', JSON.stringify([...shownIds]));
}
// Snippets the OTHER side sent with "Send hidden" start hidden here until Show.
// (The sender's own screen shows them normally.)
const flaggedHiddenIds = new Set();
function isSnippetHidden(id) {
  if (hideAll) return !shownIds.has(id);
  return hiddenIds.has(id) || (flaggedHiddenIds.has(id) && !shownIds.has(id));
}
function rerenderSnippets() { if (lastSnippetRender) renderSnippetsList(lastSnippetRender.data, lastSnippetRender.role); }
function toggleSnippetHidden(id) {
  if (hideAll) { if (shownIds.has(id)) shownIds.delete(id); else shownIds.add(id); }
  else if (isSnippetHidden(id)) { hiddenIds.delete(id); shownIds.add(id); }
  else { shownIds.delete(id); hiddenIds.add(id); }
  saveHideState();
  rerenderSnippets();
}
function updateHideAllBtn() {
  const b = document.getElementById('hideAllBtn');
  if (!b) return;
  b.textContent = hideAll ? '👁 Show all' : '🙈 Hide all';
  b.title = hideAll ? 'Show every snippet on this screen' : 'Hide every snippet on this screen only';
  b.classList.toggle('is-on', hideAll);
  document.body.classList.toggle('privacy-all', hideAll);
}
function toggleHideAll() {
  hideAll = !hideAll;
  hiddenIds.clear(); shownIds.clear();
  // "Show all" means all, including snippets that arrived with "Send hidden".
  if (!hideAll) flaggedHiddenIds.forEach(id => shownIds.add(id));
  saveHideState();
  updateHideAllBtn();
  rerenderSnippets();
  showToast(hideAll ? 'Hidden on this screen' : 'Showing everything');
}
// Owner-side multi-session store. Each entry mirrors server session + per-tab
// UI scratch (draftText, draftPassword, mode, lastSeenSnippetId, skipNextAutoCopy).
const owned = new Map();
let activeId = null;
function activeOwned() { return activeId ? owned.get(activeId) : null; }
let archiveCurrentSnippets = {};
let archiveCurrentSnippetTypes = {};
let archiveState = { mode: 'list', archives: [], detail: null, searchQ: '' };
let archiveSearchTimer = null;
let archiveLabelTimer = null;
let currentFileNames = {}; // file id -> name, for the file buttons (names never go into markup)

// Event delegation for every control on the page. There are NO inline on*=
// handlers anywhere, in index.html or in the markup built here, and there must
// not be: the Content-Security-Policy (csp.js) has no 'unsafe-inline' in
// script-src, so an inline handler is silently dead in production. That is the
// point of the policy, since inline script is how an injected string runs.
// test/csp.test.js fails on any inline handler, in either file.
document.addEventListener('click', (e) => {
  // Clicking the dimmed backdrop (not the card on it) dismisses an overlay.
  const dismiss = e.target.dataset && e.target.dataset.dismiss;
  if (dismiss === 'share-pop') { closeSharePop(); return; }
  if (dismiss === 'archive') { closeArchive(); return; }
  // The drop zone doubles as the "choose a file" button.
  const drop = e.target.closest('[data-drop-role]');
  if (drop) { document.getElementById('fileInput_' + drop.dataset.dropRole).click(); return; }
  // Session tab interactions (chip close > switch > add new)
  const closeChip = e.target.closest('[data-end]');
  if (closeChip) {
    e.preventDefault(); e.stopPropagation();
    endSession(closeChip.dataset.end);
    return;
  }
  const addChip = e.target.closest('[data-add-session]');
  if (addChip) { e.preventDefault(); addNewSession(); return; }
  const tabChip = e.target.closest('[data-tab]');
  if (tabChip) { e.preventDefault(); switchActiveSession(tabChip.dataset.tab); return; }
  // Type pill (compose mode switch)
  const pill = e.target.closest('button[data-type-pill]');
  if (pill) {
    e.preventDefault();
    carryComposeText(pill.dataset.role, pill.dataset.typePill);
    setComposeType(pill.dataset.role, pill.dataset.typePill);
    // Burn after reading defaults ON for passwords and OFF for text; either can be flipped.
    const burnCb = document.getElementById('burnToggle_' + pill.dataset.role);
    if (burnCb) burnCb.checked = pill.dataset.typePill === 'password';
    return;
  }
  // Eye toggle (compose password reveal)
  const eye = e.target.closest('button[data-eye-role]');
  if (eye) {
    e.preventDefault();
    toggleComposeReveal(eye.dataset.eyeRole, eye);
    return;
  }
  // Click on archive list entry (but not on a button inside it) → open detail
  const archEntry = e.target.closest('[data-arch-open]');
  if (archEntry && !e.target.closest('button')) {
    openArchiveDetail(archEntry.dataset.archOpen);
    return;
  }
  const t = e.target.closest('button[data-act]');
  if (!t) return;
  const act = t.dataset.act;
  const id = t.dataset.id;
  e.preventDefault();
  // Copy is ALLOWED while hidden (it copies without showing: unhiding just to
  // copy would put the text on screen, which is what hiding prevents). Select
  // and Reveal would show it, so they are refused.
  if ((act === 'select-snippet' || act === 'reveal-snippet') && isSnippetHidden(id)) return;
  if (act === 'obscure-snippet') toggleSnippetHidden(id);
  else if (act === 'receive-snippet') receiveBurnSnippet(id, t);
  else if (act === 'copy-snippet') copyText(currentSnippets[id], t);
  else if (act === 'select-snippet') selectSnippetText(id);
  else if (act === 'del-snippet') deleteSnippet(id);
  else if (act === 'reveal-snippet') toggleSnippetReveal('snip-' + id, currentSnippets[id], t);
  else if (act === 'copy-archive-snippet') copyText(archiveCurrentSnippets[id], t);
  else if (act === 'select-archive-snippet') selectArchiveSnippet(id);
  else if (act === 'del-archive-snippet') deleteArchiveSnippet(id);
  else if (act === 'reveal-archive-snippet') toggleSnippetReveal('asnip-' + id, archiveCurrentSnippets[id], t);
  else if (act === 'del-archive') deleteArchive(id);
  else if (act === 'archive-back') loadArchiveList();
  else if (act === 'preview-file') openImagePreview(id, currentFileNames[id] || '');
  else if (act === 'download-file') downloadFile(id, currentFileNames[id] || 'download');
  else if (act === 'del-file') deleteFile(id);
  else if (act === 'send-snippet') addSnippet(t.dataset.role);
  else if (act === 'toggle-share-pop') toggleSharePop();
  else if (act === 'close-share-pop') closeSharePop();
  else if (act === 'extend-session') extendActiveSession();
  else if (act === 'open-archive') openArchive();
  else if (act === 'close-archive') closeArchive();
  else if (act === 'hide-all') toggleHideAll();
  else if (act === 'close-session') closeSession();
  else if (act === 'sign-out') signOut();
  else if (act === 'copy-pin') copyPin();
  else if (act === 'copy-share-link') copyShareLink();
  else if (act === 'join-pin') joinWithPin();
});

// Drag and drop onto a file drop zone, and the hidden file picker behind it.
document.addEventListener('dragover', (e) => {
  const drop = e.target.closest && e.target.closest('[data-drop-role]');
  if (drop) { e.preventDefault(); drop.classList.add('dragging'); }
});
document.addEventListener('dragleave', (e) => {
  const drop = e.target.closest && e.target.closest('[data-drop-role]');
  if (drop) drop.classList.remove('dragging');
});
document.addEventListener('drop', (e) => {
  const drop = e.target.closest && e.target.closest('[data-drop-role]');
  if (!drop) return;
  e.preventDefault();
  drop.classList.remove('dragging');
  handleDrop(e, drop.dataset.dropRole);
});
document.addEventListener('change', (e) => {
  const input = e.target.closest && e.target.closest('input[data-upload-role]');
  if (input) uploadFile(input, input.dataset.uploadRole);
});

// Sign-in ended (the hourly re-check through Authentik, or the idle limit): send the owner
// to sign in. At most once in 5 minutes, so an Authentik outage or a removed account ends on
// the PIN screen, never in a loop. Returns true when it navigates.
function goSignIn() {
  const last = Number(sessionStorage.getItem('relay_reauth_at') || 0);
  if (Date.now() - last < 300000) return false;
  sessionStorage.setItem('relay_reauth_at', String(Date.now()));
  location.href = '/login.php?return=' + encodeURIComponent(location.pathname + location.search);
  return true;
}

// Error text from an API answer. Relay's own errors are strings; the sign-in library
// answers 401 with { ok: false, error: { code } }.
function errText(d, fallback) {
  const e = d && d.error;
  if (typeof e === 'string') return e;
  if (e && (e.code === 'reauth_required' || e.code === 'unauthorized')) { goSignIn(); return 'Your sign-in has ended. Sign in again.'; }
  return fallback;
}

async function init() {
  // Before anything can start a countdown, learn how far this clock is out.
  try { noteServerDate(await fetch('/api/auth-status', { cache: 'no-store' })); } catch(_) {}
  // Auto-join if ?pin= is in the URL
  const urlPin = new URLSearchParams(location.search).get('pin');
  if (urlPin && /^[a-z0-9]{8}$/.test(urlPin)) {
    history.replaceState(null, '', location.pathname); // clean URL
    document.getElementById('pinInput').value = urlPin;
    await joinWithPin();
    return;
  }

  // Check if we have a session token in sessionStorage (PIN join)
  const saved = sessionStorage.getItem('relay');
  if (saved) {
    try {
      const d = JSON.parse(saved);
      state = { ...d, isOwner: false };
      showSession();
      return;
    } catch(_) {}
  }

  // Check if authenticated via cookie
  try {
    const r = await fetch('/api/auth-status');
    const d = await r.json();
    if (d.reauth && goSignIn()) return;
    if (d.authenticated) {
      // Load all owned sessions (multi-session aware)
      const sr = await fetch('/api/sessions');
      if (sr.status === 401) { if (goSignIn()) return; throw new Error('signed out'); }
      let list = await sr.json();
      if (!Array.isArray(list)) throw new Error('bad session list');
      if (!list.length) {
        // Auto-create one so the first-time owner lands ready to share
        const cr = await fetch('/api/sessions', { method: 'POST', headers: { 'X-Requested-With': 'XMLHttpRequest' } });
        const cs = await cr.json();
        list = [{ id: cs.sessionId, pin: cs.pin, token: cs.token, expiresAt: cs.expiresAt, snippetCount: 0, fileCount: 0, archiveEnabled: false, archiveId: null }];
      }
      list.forEach(addOwnedFromServer);
      activeId = list[0].id;
      syncStateToActive();
      showSession();
      return;
    }
  } catch(_) {}

  // Show landing
  document.getElementById('landing').classList.remove('hidden');
}

function addOwnedFromServer(s) {
  const existing = owned.get(s.id);
  if (existing) {
    existing.pin = s.pin; existing.token = s.token; existing.expiresAt = s.expiresAt;
    existing.snippetCount = s.snippetCount ?? existing.snippetCount;
    existing.archiveEnabled = !!s.archiveEnabled; existing.archiveId = s.archiveId || null;
    return existing;
  }
  const entry = {
    id: s.id, pin: s.pin, token: s.token, expiresAt: s.expiresAt,
    snippetCount: s.snippetCount || 0,
    archiveEnabled: !!s.archiveEnabled, archiveId: s.archiveId || null,
    // per-tab UI scratch
    draftText: '', draftPassword: '', mode: 'text',
    lastSeenSnippetId: null, skipNextAutoCopy: false,
    seenCount: s.snippetCount || 0, hasNew: false
  };
  owned.set(s.id, entry);
  return entry;
}

function syncStateToActive() {
  const a = activeOwned();
  if (!a) return;
  state = {
    sessionId: a.id, pin: a.pin, token: a.token, expiresAt: a.expiresAt,
    isOwner: true,
    archiveEnabled: !!a.archiveEnabled, archiveId: a.archiveId || null
  };
}

async function joinWithPin() {
  const pin = document.getElementById('pinInput').value.trim();
  const errEl = document.getElementById('pinError');
  errEl.classList.add('hidden');
  if (!/^[a-z0-9]{8}$/.test(pin)) { errEl.textContent = 'Enter an 8-character PIN'; errEl.classList.remove('hidden'); return; }
  try {
    const r = await fetch('/api/join', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ pin }) });
    noteServerDate(r);
    const d = await r.json();
    if (!r.ok) { errEl.textContent = errText(d, 'Failed'); errEl.classList.remove('hidden'); return; }
    state = { sessionId: d.sessionId, token: d.token, expiresAt: d.expiresAt, isOwner: false };
    sessionStorage.setItem('relay', JSON.stringify(state));
    showSession();
  } catch(e) { errEl.textContent = 'Connection error'; errEl.classList.remove('hidden'); }
}

function showSession() {
  document.getElementById('landing').classList.add('hidden');
  updateHideAllBtn();
  if (state.isOwner) {
    document.getElementById('ownerView').classList.remove('hidden');
    document.getElementById('sessionBar').classList.remove('hidden');
    document.getElementById('sessionBar').style.display = 'flex';
    document.getElementById('sessionTabs').classList.remove('hidden');
    document.getElementById('archiveBtn').classList.remove('hidden');
    document.getElementById('shareBarBtn').classList.remove('hidden');
    document.getElementById('extendBtn').classList.remove('hidden');
    bindArchiveControls();
    updateArchiveUI();
    wireCompose('owner');
    restoreComposeDraft('owner');
    renderSessionTabs();
    // Auto-open the Share popover on first session view so the new owner sees PIN/QR immediately
    if (!sessionStorage.getItem('relay-share-seen')) {
      setTimeout(() => openSharePop(), 200);
      sessionStorage.setItem('relay-share-seen', '1');
    }
  } else {
    document.getElementById('guestView').classList.remove('hidden');
    wireCompose('guest');
  }
  refreshData();
  refreshInterval = setInterval(refreshData, 3000);
  startCountdown();
}

function renderSessionTabs() {
  const el = document.getElementById('sessionTabs');
  if (!el || !state.isOwner) return;
  const ids = [...owned.keys()];
  const chips = ids.map(id => {
    const s = owned.get(id);
    const active = id === activeId;
    const left = Math.max(0, s.expiresAt - serverNow());
    const mins = Math.floor(left / 60000);
    const timeTxt = mins >= 60 ? Math.floor(mins / 60) + 'h' : mins + 'm';
    const count = s.snippetCount || 0;
    const hasNew = !active && s.hasNew;
    const classes = ['session-chip'];
    if (active) classes.push('is-active');
    if (hasNew) classes.push('has-new');
    return `<button class="${classes.join(' ')}" data-tab="${id}" title="PIN ${s.pin}">
      <span class="chip-pin">${s.pin}</span>
      ${count ? `<span class="chip-count">${count}</span>` : ''}
      <span class="chip-time">${timeTxt}</span>
      <span class="chip-close" data-end="${id}" title="End session">✕</span>
    </button>`;
  }).join('');
  const addChip = `<button class="session-chip is-new" data-add-session="1" title="Start a new session">+ New</button>`;
  el.innerHTML = chips + addChip;
  // Keep the active chip in view so it's never scrolled off-screen
  const activeEl = el.querySelector('.session-chip.is-active');
  if (activeEl) {
    const aLeft = activeEl.offsetLeft;
    const aRight = aLeft + activeEl.offsetWidth;
    const vLeft = el.scrollLeft;
    const vRight = vLeft + el.clientWidth;
    if (aLeft < vLeft + 8) el.scrollLeft = Math.max(0, aLeft - 12);
    else if (aRight > vRight - 8) el.scrollLeft = aRight - el.clientWidth + 12;
  }
}

function stashComposeDraft(role) {
  if (role !== 'owner') return;
  const a = activeOwned();
  if (!a) return;
  const ta = document.getElementById('snippetInput_owner');
  const pw = document.getElementById('passwordInput_owner');
  const card = document.getElementById('ownerCompose');
  if (ta) a.draftText = ta.value;
  if (pw) a.draftPassword = pw.value;
  if (card) a.mode = card.dataset.mode || 'text';
}

function restoreComposeDraft(role) {
  if (role !== 'owner') return;
  const a = activeOwned();
  if (!a) return;
  const ta = document.getElementById('snippetInput_owner');
  const pw = document.getElementById('passwordInput_owner');
  const card = document.getElementById('ownerCompose');
  if (ta) ta.value = a.draftText || '';
  if (pw) pw.value = a.draftPassword || '';
  // setComposeType handles pill states, focus, count refresh
  setComposeType('owner', a.mode || 'text');
}

async function switchActiveSession(id, opts) {
  if (!owned.has(id) || id === activeId) return;
  stashComposeDraft('owner');
  activeId = id;
  const s = owned.get(id);
  s.hasNew = false; // clearing the badge — they're looking at it now
  syncStateToActive();
  // Update archive controls + UI to reflect new session
  updateArchiveUI();
  const lab = document.getElementById('archiveLabel');
  if (lab) lab.value = ''; // server-side label persists; we don't store it client-side per session
  restoreComposeDraft('owner');
  renderSessionTabs();
  // Wipe current snippets render so we don't show old session content for one tick
  document.getElementById('ownerSnippetsList').innerHTML = '';
  document.getElementById('ownerFilesArea').innerHTML = '';
  await refreshData();
  if (opts && opts.openShare) openSharePop();
}

async function addNewSession() {
  if (owned.size >= 10) { showToast('Max 10 concurrent sessions', true); return; }
  try {
    const r = await fetch('/api/sessions', { method: 'POST', headers: { 'X-Requested-With': 'XMLHttpRequest' } });
    if (!r.ok) {
      const d = await r.json().catch(() => ({}));
      showToast(errText(d, 'Could not start a new session'), true);
      return;
    }
    const cs = await r.json();
    const entry = addOwnedFromServer({ id: cs.sessionId, pin: cs.pin, token: cs.token, expiresAt: cs.expiresAt, snippetCount: 0, archiveEnabled: false, archiveId: null });
    showToast(`New session — PIN ${entry.pin}`);
    await switchActiveSession(entry.id, { openShare: true });
  } catch(_) { showToast('Could not start a new session', true); }
}

function endSession(id) {
  const s = owned.get(id);
  if (!s) return;
  showConfirmModal(
    'End this session?',
    `PIN ${s.pin} · ${s.snippetCount || 0} snippet${s.snippetCount === 1 ? '' : 's'}. All shared snippets and files will be permanently deleted.`,
    'End Session',
    async () => {
      try {
        await fetch(`/api/sessions/${id}`, { method: 'DELETE', headers: { 'X-Requested-With': 'XMLHttpRequest' } });
      } catch(_) {}
      removeOwnedAndAdvance(id, true);
    }
  );
}

function removeOwnedAndAdvance(id, fromUserAction) {
  const wasActive = id === activeId;
  owned.delete(id);
  if (!owned.size) {
    // No sessions left — full reload returns us to auto-create-if-authed path
    sessionStorage.removeItem('relay-share-seen');
    clearInterval(refreshInterval);
    clearInterval(countdownInterval);
    if (fromUserAction) showToast('Session ended');
    setTimeout(() => location.reload(), 600);
    return;
  }
  if (wasActive) {
    // Switch to first remaining
    const nextId = owned.keys().next().value;
    activeId = null; // force switchActiveSession to do its work
    switchActiveSession(nextId);
  } else {
    renderSessionTabs();
  }
}

// The send shortcut is Cmd+Enter on a Mac and Ctrl+Enter everywhere else (the
// handler accepts both). Showing ⌘ on Windows sends people to the Windows key,
// which the OS swallows, so the shortcut looks broken.
const IS_MAC = /mac|iphone|ipad/i.test(navigator.userAgentData?.platform || navigator.platform || navigator.userAgent);
document.querySelectorAll('.kbd-mod').forEach(k => { k.textContent = IS_MAC ? '⌘' : 'Ctrl'; });

function wireCompose(role) {
  const ta = document.getElementById('snippetInput_' + role);
  const pw = document.getElementById('passwordInput_' + role);
  const btn = document.getElementById('sendBtn_' + role);
  const cnt = document.getElementById('composeCount_' + role);
  const card = document.getElementById((role === 'owner' ? 'owner' : 'guest') + 'Compose');
  if (!ta || ta.dataset.wired) return;
  ta.dataset.wired = '1';
  const update = () => {
    const mode = card.dataset.mode || 'text';
    if (mode === 'password') {
      const n = pw.value.length;
      cnt.textContent = n ? 'Password · ' + n + ' char' + (n === 1 ? '' : 's') : 'Password';
      cnt.classList.toggle('has-text', n > 0);
      btn.disabled = pw.value.length === 0;
    } else {
      const n = ta.value.length;
      cnt.textContent = n + ' char' + (n === 1 ? '' : 's');
      cnt.classList.toggle('has-text', n > 0);
      btn.disabled = ta.value.trim().length === 0;
    }
  };
  card._composeUpdate = update;
  ta.addEventListener('input', update);
  pw.addEventListener('input', update);
  const onFocus = () => card.classList.add('is-focused');
  const onBlur = () => card.classList.remove('is-focused');
  ta.addEventListener('focus', onFocus); ta.addEventListener('blur', onBlur);
  pw.addEventListener('focus', onFocus); pw.addEventListener('blur', onBlur);
  const onEnter = e => {
    if ((e.metaKey || e.ctrlKey) && e.key === 'Enter') {
      e.preventDefault();
      if (!btn.disabled) addSnippet(role);
    }
  };
  ta.addEventListener('keydown', onEnter);
  pw.addEventListener('keydown', onEnter);
  // Auto-focus for desktop owners only (don't pop a keyboard on mobile)
  if (role === 'owner' && !/Mobi|Android/i.test(navigator.userAgent)) {
    setTimeout(() => ta.focus(), 150);
  }
  update();
}

// Clicking Text/Password MOVES what you typed into the other box (2026-09-24).
// Before this the two boxes kept separate contents, so pasting a password into
// Text and then choosing Password showed an empty box. It moves rather than
// copies, so a secret switched to Password does not linger readable in Text.
// Only the pill click does this: setComposeType is also called when switching
// session tabs, where each tab's drafts must come back exactly as left.
// A password box is one line, so a trailing line break (common on paste) is
// trimmed; text with a line break in the middle stays in Text, with a note.
// If the target box already holds something, nothing moves (no overwriting).
function carryComposeText(role, type) {
  const card = document.getElementById((role === 'owner' ? 'owner' : 'guest') + 'Compose');
  const ta = document.getElementById('snippetInput_' + role);
  const pw = document.getElementById('passwordInput_' + role);
  if (!card || !ta || !pw) return;
  const next = type === 'password' ? 'password' : 'text';
  if (card.dataset.mode === next) return;
  if (next === 'password') {
    const v = ta.value.replace(/[\r\n]+$/, '');
    if (!v || pw.value) return;
    if (/[\r\n]/.test(v)) { showToast('Kept in Text: a password can\'t contain line breaks'); return; }
    pw.value = v; ta.value = '';
  } else {
    if (!pw.value || ta.value) return;
    ta.value = pw.value; pw.value = '';
  }
}

function setComposeType(role, type) {
  const card = document.getElementById((role === 'owner' ? 'owner' : 'guest') + 'Compose');
  if (!card) return;
  const next = type === 'password' ? 'password' : 'text';
  card.dataset.mode = next;
  card.querySelectorAll('button[data-type-pill][data-role="' + role + '"]').forEach(p => {
    p.classList.toggle('is-active', p.dataset.typePill === next);
  });
  // Preserve both field contents — switching modes shouldn't lose a draft
  const ta = document.getElementById('snippetInput_' + role);
  const pw = document.getElementById('passwordInput_' + role);
  if (next === 'password') { setTimeout(() => pw.focus(), 50); }
  else { resetPasswordEye(role); setTimeout(() => ta.focus(), 50); }
  if (card._composeUpdate) card._composeUpdate();
}

function toggleComposeReveal(role, btn) {
  const pw = document.getElementById('passwordInput_' + role);
  if (!pw) return;
  const showing = pw.type === 'text';
  pw.type = showing ? 'password' : 'text';
  btn.textContent = showing ? '👁' : '🙈';
  btn.setAttribute('aria-label', showing ? 'Show password' : 'Hide password');
}

function resetPasswordEye(role) {
  const pw = document.getElementById('passwordInput_' + role);
  if (pw) pw.type = 'password';
  const btn = document.querySelector('button[data-eye-role="' + role + '"]');
  if (btn) { btn.textContent = '👁'; btn.setAttribute('aria-label', 'Show password'); }
}

function startCountdown() {
  const update = () => {
    const left = Math.max(0, state.expiresAt - serverNow());
    if (left <= 0) { clearInterval(countdownInterval); clearInterval(refreshInterval); showToast('Session expired'); setTimeout(() => location.reload(), 1500); return; }
    const m = Math.floor(left / 60000); const s = Math.floor((left % 60000) / 1000);
    const txt = `${m}m ${s}s remaining`;
    const warn = left < 5 * 60000;
    const crit = left < 60000;
    const el1 = document.getElementById('countdown');
    const el2 = document.getElementById('ownerCountdown');
    [el1, el2].forEach(el => {
      if (!el) return;
      el.textContent = txt;
      el.classList.remove('hidden');
      el.classList.toggle('is-warning', warn && !crit);
      el.classList.toggle('is-critical', crit);
    });
    const ext = document.getElementById('extendBtn');
    if (ext) ext.classList.toggle('is-glow', warn);
  };
  update();
  countdownInterval = setInterval(update, 1000);
}

async function extendActiveSession() {
  if (!state.isOwner || !state.sessionId) return;
  const btn = document.getElementById('extendBtn');
  const origLabel = btn?.textContent;
  if (btn) { btn.disabled = true; btn.textContent = '…'; }
  try {
    const r = await fetch(`/api/sessions/${state.sessionId}/extend`, { method: 'POST', headers: { 'X-Requested-With': 'XMLHttpRequest' } });
    noteServerDate(r);
    if (!r.ok) {
      const d = await r.json().catch(() => ({}));
      showToast(errText(d, 'Extend failed'), true);
      return;
    }
    const d = await r.json();
    state.expiresAt = d.expiresAt;
    const a = activeOwned();
    if (a) a.expiresAt = d.expiresAt;
    showToast('+1 hour ✓');
    renderSessionTabs();
  } catch(_) { showToast('Extend failed', true); }
  finally { if (btn) { btn.disabled = false; btn.textContent = origLabel || '♻️ Extend'; } }
}

async function refreshData() {
  // Background poll of all owned sessions to keep tab badges + counts fresh
  if (state.isOwner) pollOwnedSessions();
  try {
    const r = await fetch(`/api/share/${state.sessionId}`, { headers: { 'x-share-token': state.token } });
    noteServerDate(r);
    if (!r.ok) {
      if (r.status === 410 || r.status === 404) {
        if (state.isOwner) {
          showToast('Session ended');
          removeOwnedAndAdvance(state.sessionId, false);
        } else {
          showToast('Session ended');
          sessionStorage.removeItem('relay');
          setTimeout(() => location.reload(), 1000);
        }
      }
      return;
    }
    const d = await r.json();
    state.expiresAt = d.expiresAt;
    const active = activeOwned();
    if (active) { active.expiresAt = d.expiresAt; active.snippetCount = d.snippets.length; }
    document.getElementById('sessionPin').textContent = d.pin;
    document.getElementById('sessionBar').classList.remove('hidden');
    document.getElementById('sessionBar').style.display = 'flex';
    if (state.isOwner) {
      document.getElementById('ownerPin').textContent = d.pin;
      const shareUrl = `${location.origin}?pin=${d.pin}`;
      document.getElementById('joinLink').textContent = shareUrl;
      renderQR(shareUrl);
    }
    // Auto-copy newest snippet (per-session marker)
    const newest = d.snippets[d.snippets.length - 1];
    const scratch = active || { lastSeenSnippetId: null, skipNextAutoCopy: false };
    if (autoCopyOn && newest && scratch.lastSeenSnippetId !== null && newest.id !== scratch.lastSeenSnippetId && !scratch.skipNextAutoCopy && newest.type !== 'password' && !newest.burn && !isSnippetHidden(newest.id)) {
      hardenedCopy(newest.text).then(r => { if (r.ok) showToast(`Auto-copied ${r.length} chars ✓`); });
    }
    if (active) { active.skipNextAutoCopy = false; active.lastSeenSnippetId = newest ? newest.id : null; }
    const role = state.isOwner ? 'owner' : 'guest';
    renderSnippetsList(d, role);
    renderFilesArea(d, role);
    bindAutoCopyToggle();
    if (state.isOwner) renderSessionTabs();
  } catch(_) {}
}

async function pollOwnedSessions() {
  try {
    const r = await fetch('/api/sessions');
    noteServerDate(r);
    if (r.status === 401) { goSignIn(); return; } // sign-in ended: the hourly re-check, once in 5 minutes
    if (!r.ok) return;
    const list = await r.json();
    const live = new Set(list.map(s => s.id));
    // Update / add
    for (const s of list) {
      const prev = owned.get(s.id);
      const wasCount = prev ? prev.snippetCount : 0;
      const entry = addOwnedFromServer(s);
      // Only mark "new" on non-active sessions that gained snippets since last seen
      if (s.id !== activeId && entry.snippetCount > entry.seenCount) entry.hasNew = true;
      if (s.id === activeId) entry.seenCount = entry.snippetCount; // viewing it
      else if (!prev) entry.seenCount = entry.snippetCount; // first sight, no badge
    }
    // Remove sessions the server no longer knows (expired)
    for (const id of [...owned.keys()]) {
      if (!live.has(id)) {
        if (id === activeId) {
          // active session vanished — refreshData's 410 path will handle it next tick;
          // here we just leave it so renderSessionTabs still shows during the brief window
        } else {
          owned.delete(id);
        }
      }
    }
    if (state.isOwner) renderSessionTabs();
  } catch(_) {}
}

function renderSnippetsList(data, role) {
  const el = document.getElementById(role + 'SnippetsList');
  if (!el) return;
  lastSnippetRender = { data, role };
  currentSnippets = {};
  currentSnippetTypes = {};
  const snippetsOrdered = [...data.snippets].reverse(); // newest first
  const mySide = state.isOwner ? 'owner' : 'guest';
  snippetsOrdered.forEach(s => {
    currentSnippets[s.id] = s.burn ? receivedBurn.get(s.id) : s.text;
    currentSnippetTypes[s.id] = s.type || 'text';
    if (s.sendHidden && s.from && s.from !== mySide) flaggedHiddenIds.add(s.id);
  });

  if (!snippetsOrdered.length) { el.innerHTML = ''; return; }

  const items = snippetsOrdered.map((s, idx) => snippetItemHtml(s, idx, 'snip')).join('');

  el.innerHTML = `
    <div class="list-head"><h2>Shared snippets</h2><span class="list-count">${snippetsOrdered.length}</span></div>
    ${items}
  `;
}

// BURN AFTER READING. The server never sends a burn snippet's text in the list;
// the recipient presses Receive, gets it once (POST .../receive), and the server
// destroys it. What was received lives only in this Map, in this tab's memory,
// until the tab is refreshed or closed. Never written to storage.
const receivedBurn = new Map();
async function receiveBurnSnippet(id, btn) {
  if (btn) { btn.disabled = true; btn.textContent = 'Receiving…'; }
  try {
    const r = await fetch(`/api/share/${state.sessionId}/snippet/${id}/receive`, { method: 'POST', headers: { 'x-share-token': state.token } });
    const d = await r.json().catch(() => ({}));
    if (!r.ok) { showToast(errText(d, 'Could not receive it'), true); refreshData(); return; }
    receivedBurn.set(id, d.text);
    currentSnippets[id] = d.text;
    rerenderSnippets();
    const c = await hardenedCopy(d.text);
    showToast(c.ok ? 'Received, copied, and destroyed on the server ✓' : 'Received and destroyed on the server. Press Copy to copy it.');
  } finally { if (btn && btn.isConnected) { btn.disabled = false; btn.textContent = 'Receive'; } }
}
function burnPendingHtml(s, idx, prefix) {
  const mySide = state.isOwner ? 'owner' : 'guest';
  const isSender = s.from === mySide;
  const t = (x) => new Date(x).toLocaleTimeString();
  const what = s.type === 'password' ? 'a password' : `${s.length} chars`;
  const msg = s.burnedAt
    ? `🔥 ${isSender ? 'Received by the other side' : 'Received'} and destroyed at ${t(s.burnedAt)}`
    : isSender
      ? `🔥 Burn after reading · waiting for the other side to receive it`
      : `🔥 Burn after reading · ${what} waiting for you`;
  const receiveBtn = (!s.burnedAt && !isSender)
    ? `<button class="btn btn-copy btn-small" data-act="receive-snippet" data-id="${s.id}">Receive</button>` : '';
  const classes = ['snippet-item', 'is-burn'];
  if (idx === 0 && prefix === 'snip') classes.push('latest');
  if (s.from === 'owner' || s.from === 'guest') { classes.push('from-' + s.from); classes.push(isSender ? 'is-mine' : 'is-theirs'); }
  return `
    <div class="${classes.join(' ')}">
      ${idx === 0 ? '<span class="latest-badge">LATEST</span>' : ''}
      <div class="burn-state">${msg}</div>
      <div class="snippet-meta">
        <span class="snippet-time">${t(s.createdAt)}</span>
        <div class="snippet-btns">
          ${receiveBtn}
          <button class="btn btn-danger btn-small" data-act="del-snippet" data-id="${s.id}">✕</button>
        </div>
      </div>
    </div>`;
}

function snippetItemHtml(s, idx, prefix) {
  if (prefix === 'snip' && s.burn) {
    if (!receivedBurn.has(s.id)) return burnPendingHtml(s, idx, prefix);
    s = { ...s, text: receivedBurn.get(s.id), receivedNote: true };
  }
  const isPw = s.type === 'password';
  const isLatest = idx === 0 && prefix === 'snip';
  const classes = ['snippet-item'];
  if (isLatest) classes.push('latest');
  if (isPw) classes.push('is-password');
  // Which side sent it. `from` is set by the server from the Authentik session
  // (sender.js), so it cannot be forged by a PIN guest. Colour follows the
  // sender and is the same on both screens; the lean is relative, so your own
  // messages sit right and the other side's sit left, wherever you are.
  // Archive rows and pre-feature snippets carry no `from` and stay neutral.
  if (prefix === 'snip' && (s.from === 'owner' || s.from === 'guest')) {
    classes.push('from-' + s.from);
    classes.push((s.from === 'owner') === !!state.isOwner ? 'is-mine' : 'is-theirs');
  }
  const isHidden = prefix === 'snip' && isSnippetHidden(s.id);
  if (isHidden) classes.push('is-obscured');
  const body = isHidden
    ? `<pre class="snippet-text obscured" id="${prefix}-${s.id}" aria-label="Hidden on this screen">${escHtml(isPw ? '••••••••' : obscureShape(s.text, s.id))}</pre>`
    : isPw
    ? `<pre class="snippet-text masked" id="${prefix}-${s.id}" tabindex="0">••••••••</pre>`
    : `<pre class="snippet-text" id="${prefix}-${s.id}" tabindex="0">${escHtml(s.text)}</pre>`;
  const created = s.createdAt || s.created_at;
  const timeStr = (prefix === 'snip' ? new Date(created).toLocaleTimeString() : new Date(created).toLocaleString());
  const meta = isPw
    ? `${timeStr} · password`
    : `${timeStr} · ${s.text.length} chars`;
  const actPrefix = (prefix === 'snip') ? 'snippet' : 'archive-snippet';
  const revealBtn = isPw
    ? `<button class="btn btn-reveal btn-small" data-act="reveal-${actPrefix}" data-id="${s.id}" title="Reveal"${isHidden ? ' disabled' : ''}>👁</button>`
    : '';
  const badge = isPw ? '<span class="type-badge">🔒 Password</span>' : '';
  const latestBadge = isLatest ? '<span class="latest-badge">LATEST</span>' : '';
  const burnNote = s.receivedNote ? '<div class="burn-note">🔥 Destroyed on the server. It stays on this screen only until you leave.</div>' : '';
  return `
    <div class="${classes.join(' ')}">
      ${latestBadge}
      ${badge ? '<div style="margin-bottom:8px">' + badge + '</div>' : ''}
      ${body}
      ${burnNote}
      <div class="snippet-meta">
        <span class="snippet-time">${meta}</span>
        <div class="snippet-btns">
          ${prefix === 'snip' ? `<button class="btn btn-primary btn-small btn-obscure" data-act="obscure-snippet" data-id="${s.id}" title="${isHidden ? 'Show this snippet' : 'Hide this snippet on this screen only'}">${isHidden ? 'Show' : 'Hide'}</button>` : ''}
          ${revealBtn}
          <button class="btn btn-copy btn-small" data-act="copy-${actPrefix}" data-id="${s.id}">Copy</button>
          <button class="btn btn-primary btn-small" data-act="select-${actPrefix}" data-id="${s.id}"${isHidden ? ' disabled' : ''}>Select</button>
          <button class="btn btn-danger btn-small" data-act="del-${actPrefix}" data-id="${s.id}">✕</button>
        </div>
      </div>
    </div>
  `;
}

function toggleSnippetReveal(elId, plain, btn) {
  const el = document.getElementById(elId);
  if (!el) return;
  const masked = el.classList.contains('masked');
  if (masked) {
    el.classList.remove('masked');
    el.textContent = plain;
    if (btn) { btn.textContent = '🙈'; btn.title = 'Hide'; }
  } else {
    el.classList.add('masked');
    el.textContent = '••••••••';
    if (btn) { btn.textContent = '👁'; btn.title = 'Reveal'; }
  }
}

function renderFilesArea(data, role) {
  const el = document.getElementById(role + 'FilesArea');
  if (!el) return;
  currentFileNames = Object.fromEntries(data.files.map(f => [f.id, f.name]));
  const filesHtml = data.files.map(f => `
    <div class="file-item${isPreviewable(f) ? ' has-thumb' : ''}">
      ${isPreviewable(f) ? `<button class="file-thumb-btn" data-act="preview-file" data-id="${f.id}" title="View full size"><img class="file-thumb" data-thumb="${f.id}" alt=""/></button>` : ''}
      <div class="file-info">
        <div class="file-name">${escHtml(f.name)}</div>
        <div class="file-size">${formatSize(f.size)}</div>
      </div>
      <div class="file-btns">
        <button class="btn btn-primary btn-small" data-act="download-file" data-id="${f.id}">↓</button>
        <button class="btn btn-danger btn-small" data-act="del-file" data-id="${f.id}">✕</button>
      </div>
    </div>
  `).join('');

  el.innerHTML = `
    <div class="list-head"><h2>📁 Files</h2>${data.files.length ? `<span class="list-count">${data.files.length}</span>` : ''}</div>
    <div class="file-upload-area" id="dropZone_${role}" data-drop-role="${role}">
      Drop files here, click to upload, or paste a screenshot (${IS_MAC ? '⌘V' : 'Ctrl+V'}) · max 50MB
    </div>
    <input type="file" id="fileInput_${role}" class="hidden" data-upload-role="${role}"/>
    <div class="upload-progress" id="progress_${role}"><div class="upload-progress-bar" id="progressBar_${role}"></div></div>
    ${filesHtml ? `<div style="margin-top:10px">${filesHtml}</div>` : ''}
  `;
  fillThumbnails(data.files);
}

// PASTE A SCREENSHOT (2026-09-24). Ctrl/Cmd+V anywhere in a session uploads a
// pasted image (or pasted files) through the normal upload path, and images get
// a thumbnail with a full-size view. Nothing new on the server.
//
// When the clipboard holds an image AND text (e.g. copying an image off a web
// page, or from Word), a paste into the compose box keeps the text (the
// browser's default); anywhere else the image wins. A screenshot tool puts only
// an image on the clipboard, so that always uploads.
//
// Previews are fetched with the share-token HEADER (never a URL token, SEC-025)
// into blob: URLs, cached per file so the 3-second refresh does not re-download,
// and released when the file leaves the session. SVG is never previewed: the
// server already refuses to serve it as an image.
const PREVIEW_TYPES = ['image/png', 'image/jpeg', 'image/gif', 'image/webp'];
const thumbUrls = new Map();
function isPreviewable(f) { return PREVIEW_TYPES.includes(f.mimeType); }
async function fillThumbnails(files) {
  const live = new Set(files.map(f => f.id));
  for (const [id, url] of thumbUrls) { if (!live.has(id)) { URL.revokeObjectURL(url); thumbUrls.delete(id); } }
  for (const f of files.filter(isPreviewable)) {
    if (!thumbUrls.has(f.id)) {
      thumbUrls.set(f.id, null); // claim it so overlapping refreshes do not double-fetch
      try {
        const r = await fetch(`/api/share/${state.sessionId}/file/${f.id}`, { headers: { 'x-share-token': state.token } });
        if (!r.ok) { thumbUrls.delete(f.id); continue; }
        thumbUrls.set(f.id, URL.createObjectURL(await r.blob()));
      } catch { thumbUrls.delete(f.id); continue; }
    }
    const url = thumbUrls.get(f.id);
    if (url) document.querySelectorAll(`img[data-thumb="${f.id}"]`).forEach(img => { if (img.src !== url) img.src = url; });
  }
}
function openImagePreview(id, name) {
  const url = thumbUrls.get(id);
  if (!url) return;
  const o = document.createElement('div');
  o.className = 'image-preview-overlay';
  o.innerHTML = `<figure><img src="${url}" alt=""/><figcaption>${escHtml(name)} · click anywhere to close</figcaption></figure>`;
  o.addEventListener('click', () => o.remove());
  document.body.appendChild(o);
}
function stampedName(file) {
  const ext = ({ 'image/png': 'png', 'image/jpeg': 'jpg', 'image/gif': 'gif', 'image/webp': 'webp' })[file.type] || 'png';
  const d = new Date(), z = n => String(n).padStart(2, '0');
  return `screenshot-${d.getFullYear()}${z(d.getMonth() + 1)}${z(d.getDate())}-${z(d.getHours())}${z(d.getMinutes())}${z(d.getSeconds())}.${ext}`;
}
document.addEventListener('paste', e => {
  if (!state || !state.sessionId) return;
  const cd = e.clipboardData;
  if (!cd) return;
  const files = [...cd.items].filter(i => i.kind === 'file').map(i => i.getAsFile()).filter(Boolean);
  if (!files.length) return;
  const hasText = [...cd.types].includes('text/plain');
  const inField = e.target.closest && e.target.closest('textarea, input');
  if (hasText && inField) return;
  e.preventDefault();
  const role = state.isOwner ? 'owner' : 'guest';
  files.forEach(f => {
    // A pasted screenshot arrives as "image.png"; give it a name worth keeping.
    const named = (f.type.startsWith('image/') && /^image\.\w+$/i.test(f.name)) ? new File([f], stampedName(f), { type: f.type }) : f;
    uploadFileObj(named, role);
  });
  showToast(files.length === 1 ? 'Uploading pasted ' + (files[0].type.startsWith('image/') ? 'image' : 'file') + '…' : `Uploading ${files.length} pasted files…`);
});

async function addSnippet(role) {
  const card = document.getElementById((role === 'owner' ? 'owner' : 'guest') + 'Compose');
  const type = (card?.dataset.mode === 'password') ? 'password' : 'text';
  const input = document.getElementById((type === 'password' ? 'passwordInput_' : 'snippetInput_') + role);
  // Passwords aren't trimmed — leading/trailing whitespace can be significant
  const text = type === 'password' ? (input?.value || '') : (input?.value?.trim() || '');
  if (!text) return;
  const btn = document.getElementById('sendBtn_' + role);
  if (btn) { btn.disabled = true; btn.textContent = 'Sharing…'; }
  try {
    const r = await fetch(`/api/share/${state.sessionId}/snippet`, {
      method: 'POST', headers: { 'Content-Type': 'application/json', 'x-share-token': state.token },
      body: JSON.stringify({ text, type,
        burn: !!document.getElementById('burnToggle_' + role)?.checked,
        sendHidden: !!document.getElementById('sendHiddenToggle_' + role)?.checked })
    });
    if (r.ok) {
      input.value = '';
      if (type === 'password') resetPasswordEye(role);
      if (card?._composeUpdate) card._composeUpdate();
      const act = activeOwned();
      if (act) {
        act.skipNextAutoCopy = true;
        if (type === 'password') act.draftPassword = ''; else act.draftText = '';
      }
      showToast(type === 'password' ? 'Shared password ✓' : `Shared ${text.length} chars ✓`);
      if (state.isOwner && sharePopOpen) closeSharePop();
      refreshData();
    } else {
      const d = await r.json().catch(() => ({}));
      showToast(errText(d, 'Failed'), true);
    }
  } finally {
    if (btn) { btn.textContent = 'Share'; if (card?._composeUpdate) card._composeUpdate(); }
  }
}

function deleteSnippet(id) {
  const isPw = currentSnippetTypes[id] === 'password';
  const text = currentSnippets[id] || '';
  const preview = isPw ? '' : (text.length > 80 ? text.slice(0, 80) + '…' : text);
  showConfirmModal(
    isPw ? 'Delete this password?' : 'Delete this snippet?',
    isPw ? 'It will be permanently removed from this session.' : (preview ? escHtml(preview) : 'It will be permanently removed from this session.'),
    'Delete',
    async () => {
      await fetch(`/api/share/${state.sessionId}/snippet/${id}`, { method: 'DELETE', headers: { 'x-share-token': state.token } });
      refreshData();
    }
  );
}

function handleDrop(e, cid) {
  const files = e.dataTransfer?.files;
  if (files?.length) uploadFileObj(files[0], cid);
}

function uploadFile(input, cid) {
  if (input.files?.length) uploadFileObj(input.files[0], cid);
  input.value = '';
}

async function uploadFileObj(file, cid) {
  const prog = document.getElementById('progress_' + cid);
  const bar = document.getElementById('progressBar_' + cid);
  prog.style.display = 'block'; bar.style.width = '0%';

  const form = new FormData();
  form.append('file', file);

  const xhr = new XMLHttpRequest();
  xhr.open('POST', `/api/share/${state.sessionId}/upload`);
  xhr.setRequestHeader('x-share-token', state.token);
  xhr.upload.onprogress = e => { if (e.lengthComputable) bar.style.width = (e.loaded/e.total*100)+'%'; };
  xhr.onload = () => { prog.style.display = 'none'; if (xhr.status === 200) refreshData(); else { try { showToast(JSON.parse(xhr.responseText).error, true); } catch(_) { showToast('Upload failed', true); } } };
  xhr.onerror = () => { prog.style.display = 'none'; showToast('Upload failed', true); };
  xhr.send(form);
}

async function downloadFile(fileId, name) {
  const res = await fetch(`/api/share/${state.sessionId}/file/${fileId}`, {
    headers: { 'x-share-token': state.token }
  });
  if (!res.ok) throw new Error('Download failed');
  const blob = await res.blob();
  const url = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = url;
  a.download = name;
  document.body.appendChild(a);
  a.click();
  document.body.removeChild(a);
  URL.revokeObjectURL(url);
}

function deleteFile(id) {
  showConfirmModal(
    'Delete this file?',
    'It will be permanently removed from this session.',
    'Delete',
    async () => {
      await fetch(`/api/share/${state.sessionId}/file/${id}`, { method: 'DELETE', headers: { 'x-share-token': state.token } });
      refreshData();
    }
  );
}

function closeSession() {
  if (state.isOwner) { endSession(state.sessionId); return; }
  showConfirmModal(
    'Leave this session?',
    'You can rejoin later with the same PIN if the session is still active.',
    'Leave',
    async () => {
      sessionStorage.removeItem('relay');
      clearInterval(refreshInterval);
      clearInterval(countdownInterval);
      showToast('Left session');
      setTimeout(() => location.reload(), 800);
    }
  );
}

function signOut() {
  showConfirmModal(
    'Sign out of Relay?',
    'This signs you out on this browser. Any live share sessions you own stay running until they expire.',
    'Sign out',
    async () => {
      sessionStorage.removeItem('relay');
      const f = document.createElement('form');
      f.method = 'POST';
      f.action = '/logout.php';
      document.body.appendChild(f);
      f.submit();
    }
  );
}

function showConfirmModal(title, message, confirmText, onConfirm) {
  const overlay = document.createElement('div');
  overlay.id = 'confirmOverlay';
  overlay.style.cssText = 'position:fixed;inset:0;background:rgba(0,0,0,.6);display:flex;align-items:center;justify-content:center;z-index:9999;backdrop-filter:blur(4px)';
  const card = document.createElement('div');
  card.style.cssText = 'background:rgba(255,255,255,.08);border:1px solid rgba(255,255,255,.15);border-radius:16px;padding:32px;max-width:380px;width:90%;text-align:center;backdrop-filter:blur(12px)';
  card.innerHTML = `<h3 style="margin:0 0 8px;font-size:1.2rem">${title}</h3><p style="color:rgba(255,255,255,.6);margin:0 0 24px;font-size:.9rem">${message}</p><div style="display:flex;gap:12px;justify-content:center"><button class="btn" id="confirmCancel">Cancel</button><button class="btn btn-danger" id="confirmOk">${confirmText}</button></div>`;
  overlay.appendChild(card);
  document.body.appendChild(overlay);
  overlay.addEventListener('click', (e) => { if (e.target === overlay) dismiss(); });
  card.querySelector('#confirmCancel').onclick = dismiss;
  card.querySelector('#confirmOk').onclick = () => { dismiss(); onConfirm(); };
  function dismiss() { overlay.remove(); }
}

async function hardenedCopy(text) {
  if (!text && text !== '') return { ok: false };
  // Primary path: async clipboard API
  try {
    await navigator.clipboard.writeText(text);
    return { ok: true, length: text.length };
  } catch(_) {}
  // Fallback: hidden textarea + execCommand (works when async API is blocked / unfocused)
  try {
    const ta = document.createElement('textarea');
    ta.value = text;
    ta.setAttribute('readonly', '');
    ta.style.cssText = 'position:fixed;top:0;left:0;width:1px;height:1px;opacity:0';
    document.body.appendChild(ta);
    ta.focus();
    ta.select();
    ta.setSelectionRange(0, text.length);
    const ok = document.execCommand && document.execCommand('copy');
    document.body.removeChild(ta);
    if (ok) return { ok: true, length: text.length };
  } catch(_) {}
  return { ok: false };
}

async function copyText(text, btn) {
  const r = await hardenedCopy(text);
  if (r.ok) {
    showToast(`Copied ${r.length} char${r.length === 1 ? '' : 's'} ✓`);
    if (btn) flashButton(btn);
  } else {
    showToast('Copy failed — use Select then Ctrl+C', true);
  }
}

function flashButton(btn) {
  const orig = btn.dataset.origLabel || btn.textContent;
  btn.dataset.origLabel = orig;
  btn.textContent = '✓ Copied';
  btn.classList.add('copied');
  clearTimeout(btn._flashT);
  btn._flashT = setTimeout(() => {
    btn.textContent = orig;
    btn.classList.remove('copied');
  }, 1800);
}

function selectSnippetText(id) {
  const el = document.getElementById('snip-' + id);
  if (!el) return;
  if (el.classList.contains('masked')) {
    el.classList.remove('masked');
    el.textContent = currentSnippets[id] || '';
  }
  const range = document.createRange();
  range.selectNodeContents(el);
  const sel = window.getSelection();
  sel.removeAllRanges();
  sel.addRange(range);
  el.focus();
}

async function copyPin() {
  const r = await hardenedCopy(document.getElementById('ownerPin').textContent);
  showToast(r.ok ? 'PIN copied ✓' : 'Copy failed', !r.ok);
}

async function copyShareLink() {
  const pin = document.getElementById('ownerPin').textContent;
  const r = await hardenedCopy(`${location.origin}?pin=${pin}`);
  showToast(r.ok ? 'Link copied ✓' : 'Copy failed', !r.ok);
}

function renderQR(url) {
  if (typeof QRCode === 'undefined') return;
  const canvas = document.getElementById('qrCanvas');
  if (!canvas || canvas.dataset.url === url) return;
  QRCode.toCanvas(canvas, url, { width: 160, margin: 1, color: { dark: '#121828', light: '#ffffff' } }, () => {});
  canvas.dataset.url = url;
}

// --- Share popover ---
let sharePopOpen = false;
function syncModalTop() {
  const bar = document.getElementById('sessionBar');
  const offset = bar ? bar.getBoundingClientRect().bottom + 8 : 104;
  document.documentElement.style.setProperty('--modal-top', offset + 'px');
  return offset;
}
function openSharePop() {
  if (sharePopOpen) return;
  sharePopOpen = true;
  const pop = document.getElementById('sharePop');
  pop.style.top = syncModalTop() + 'px';
  pop.classList.add('show');
  document.getElementById('sharePopBackdrop').classList.add('show');
  document.getElementById('shareBarBtn').classList.add('active');
  // Force QR redraw — canvases hidden via display:none can come up blank
  const c = document.getElementById('qrCanvas');
  if (c) { delete c.dataset.url; const url = document.getElementById('joinLink').textContent; if (url) renderQR(url); }
}
function closeSharePop() {
  if (!sharePopOpen) return;
  sharePopOpen = false;
  document.getElementById('sharePop').classList.remove('show');
  document.getElementById('sharePopBackdrop').classList.remove('show');
  document.getElementById('shareBarBtn').classList.remove('active');
}
function toggleSharePop() { sharePopOpen ? closeSharePop() : openSharePop(); }
document.addEventListener('keydown', e => {
  if (e.key !== 'Escape') return;
  if (sharePopOpen) closeSharePop();
  else if (!document.getElementById('archiveView').classList.contains('hidden')) closeArchive();
});

function bindAutoCopyToggle() {
  ['autoCopyToggle', 'autoCopyToggleGuest'].forEach(id => {
    const cb = document.getElementById(id);
    if (!cb) return;
    cb.checked = autoCopyOn;
    cb.onchange = () => {
      autoCopyOn = cb.checked;
      localStorage.setItem('relay-autocopy', autoCopyOn ? '1' : '0');
      ['autoCopyToggle', 'autoCopyToggleGuest'].forEach(i => { const o = document.getElementById(i); if (o && o !== cb) o.checked = autoCopyOn; });
      showToast(autoCopyOn ? 'Auto-copy on' : 'Auto-copy off');
    };
  });
}

function showToast(msg, isError) {
  const t = document.getElementById('toast');
  t.textContent = msg;
  t.style.background = isError ? 'rgba(179,55,46,.20)' : 'rgba(46,125,79,.20)';
  t.style.color = isError ? '#E2A19B' : '#7FBF9A';
  t.style.borderColor = isError ? 'rgba(179,55,46,.35)' : 'rgba(46,125,79,.35)';
  t.classList.add('show');
  setTimeout(() => t.classList.remove('show'), 2000);
}

function escHtml(s) { const d=document.createElement('div'); d.textContent=s; return d.innerHTML; }
function formatSize(b) { if(b<1024) return b+'B'; if(b<1048576) return (b/1024).toFixed(1)+'KB'; return (b/1048576).toFixed(1)+'MB'; }

// Enter key on PIN input
document.getElementById('pinInput').addEventListener('keydown', e => { if(e.key==='Enter') joinWithPin(); });

// --- Archive ---
const CSRF_HEADERS = { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' };

function bindArchiveControls() {
  const cb = document.getElementById('archiveToggle');
  const lab = document.getElementById('archiveLabel');
  if (!cb || cb.dataset.bound) return;
  cb.dataset.bound = '1';
  cb.onchange = () => setArchive(cb.checked);
  lab.oninput = () => {
    if (!state.archiveEnabled) return;
    setLabelState('dirty', 'Saving…');
    clearTimeout(archiveLabelTimer);
    archiveLabelTimer = setTimeout(() => sendArchiveLabel(lab.value.trim()), 600);
  };
}

function setLabelState(kind, text) {
  const lab = document.getElementById('archiveLabel');
  const st = document.getElementById('archiveLabelState');
  if (!st) return;
  st.className = 'archive-label-state show ' + kind;
  st.textContent = text;
  lab.classList.toggle('dirty', kind === 'dirty');
  if (kind === 'saved') {
    clearTimeout(st._t);
    st._t = setTimeout(() => { st.classList.remove('show'); }, 1800);
  }
}

function updateArchiveUI() {
  const cb = document.getElementById('archiveToggle');
  const wrap = document.getElementById('archiveLabelWrap');
  const status = document.getElementById('archiveStatus');
  if (!cb) return;
  cb.checked = !!state.archiveEnabled;
  if (state.archiveEnabled) {
    wrap.classList.remove('hidden');
    status.classList.remove('hidden');
  } else {
    wrap.classList.add('hidden');
    status.classList.add('hidden');
  }
}

async function setArchive(on) {
  const label = document.getElementById('archiveLabel')?.value?.trim();
  const r = await fetch(`/api/sessions/${state.sessionId}/archive`, {
    method: 'PATCH', headers: CSRF_HEADERS,
    body: JSON.stringify({ archive: on, label: on ? label : undefined })
  });
  if (!r.ok) {
    const d = await r.json().catch(() => ({}));
    showToast(errText(d, 'Archive toggle failed'), true);
    // Revert checkbox
    document.getElementById('archiveToggle').checked = !!state.archiveEnabled;
    return;
  }
  const d = await r.json();
  state.archiveEnabled = d.archiveEnabled;
  state.archiveId = d.archiveId;
  const act = activeOwned();
  if (act) { act.archiveEnabled = d.archiveEnabled; act.archiveId = d.archiveId; }
  updateArchiveUI();
  showToast(on ? 'Archiving on — snippets will be saved' : 'Archiving off');
}

async function sendArchiveLabel(label) {
  if (!state.archiveEnabled) return;
  try {
    const r = await fetch(`/api/sessions/${state.sessionId}/archive`, {
      method: 'PATCH', headers: CSRF_HEADERS,
      body: JSON.stringify({ label })
    });
    if (r.ok) {
      setLabelState('saved', '✓ Saved');
      showToast(label ? `Label saved: "${label.length > 30 ? label.slice(0,30) + '…' : label}"` : 'Label cleared');
    } else {
      setLabelState('dirty', 'Save failed');
      showToast('Label save failed', true);
    }
  } catch(_) {
    setLabelState('dirty', 'Save failed');
    showToast('Label save failed', true);
  }
}

async function openArchive() {
  syncModalTop();
  document.getElementById('archiveView').classList.remove('hidden');
  const sb = document.getElementById('archiveSearch');
  if (!sb.dataset.bound) {
    sb.dataset.bound = '1';
    sb.oninput = () => {
      clearTimeout(archiveSearchTimer);
      archiveSearchTimer = setTimeout(() => doArchiveSearch(sb.value.trim()), 250);
    };
  }
  sb.value = '';
  archiveState.searchQ = '';
  await loadArchiveList();
  sb.focus();
}

function closeArchive() {
  document.getElementById('archiveView').classList.add('hidden');
}

async function loadArchiveList() {
  const body = document.getElementById('archiveBody');
  body.innerHTML = '<div class="empty-state">Loading…</div>';
  try {
    const r = await fetch('/api/archive');
    if (!r.ok) throw new Error();
    const d = await r.json();
    archiveState.archives = d.archives || [];
    archiveState.mode = 'list';
    renderArchiveList();
  } catch(_) {
    body.innerHTML = '<div class="empty-state">Failed to load archive.</div>';
  }
}

function renderArchiveList() {
  const body = document.getElementById('archiveBody');
  if (!archiveState.archives.length) {
    body.innerHTML = '<div class="empty-state">No archived sessions yet.<br><br>Turn on <strong>Save this session to my archive</strong> on the owner card to capture a session.</div>';
    return;
  }
  body.innerHTML = archiveState.archives.map(a => `
    <div class="archive-entry" data-arch-open="${a.id}">
      <div class="archive-entry-head">
        <div class="archive-entry-label">${escHtml(a.label || 'Untitled session')}</div>
        <div class="archive-entry-meta">${new Date(a.created_at).toLocaleString()} · ${a.snippet_count} snippet${a.snippet_count === 1 ? '' : 's'}</div>
      </div>
      <div class="archive-entry-preview">${escHtml(a.preview || '(empty)')}</div>
    </div>
  `).join('');
}

async function doArchiveSearch(q) {
  archiveState.searchQ = q;
  if (!q) { await loadArchiveList(); return; }
  try {
    const r = await fetch('/api/archive?q=' + encodeURIComponent(q));
    if (!r.ok) return;
    const d = await r.json();
    archiveState.mode = 'search';
    renderArchiveSearch(d.results || [], q);
  } catch(_) {}
}

function renderArchiveSearch(results, q) {
  const body = document.getElementById('archiveBody');
  if (!results.length) {
    body.innerHTML = `<div class="empty-state">No matches for "${escHtml(q)}"</div>`;
    return;
  }
  archiveCurrentSnippets = {};
  results.forEach(r => { archiveCurrentSnippets[r.snippet_id] = r.text; });
  body.innerHTML = results.map(r => `
    <div class="snippet-item">
      <pre class="snippet-text" id="asnip-${r.snippet_id}" tabindex="0">${escHtml(r.text)}</pre>
      <div class="snippet-meta">
        <span class="snippet-time">${escHtml(r.label || 'Untitled')} · ${new Date(r.snippet_created_at).toLocaleString()}</span>
        <div class="snippet-btns">
          <button class="btn btn-copy btn-small" data-act="copy-archive-snippet" data-id="${r.snippet_id}">Copy</button>
          <button class="btn btn-primary btn-small" data-act="select-archive-snippet" data-id="${r.snippet_id}">Select</button>
          <button class="btn btn-danger btn-small" data-act="del-archive-snippet" data-id="${r.snippet_id}">✕</button>
        </div>
      </div>
    </div>
  `).join('');
}

async function openArchiveDetail(id) {
  const body = document.getElementById('archiveBody');
  body.innerHTML = '<div class="empty-state">Loading…</div>';
  try {
    const r = await fetch('/api/archive/' + encodeURIComponent(id));
    if (!r.ok) { body.innerHTML = '<div class="empty-state">Not found.</div>'; return; }
    const d = await r.json();
    archiveState.mode = 'detail';
    archiveState.detail = d;
    renderArchiveDetail();
  } catch(_) {
    body.innerHTML = '<div class="empty-state">Failed to load.</div>';
  }
}

function renderArchiveDetail() {
  const body = document.getElementById('archiveBody');
  const { archive: a, snippets } = archiveState.detail;
  archiveCurrentSnippets = {};
  archiveCurrentSnippetTypes = {};
  snippets.forEach(s => { archiveCurrentSnippets[s.id] = s.text; archiveCurrentSnippetTypes[s.id] = s.type || 'text'; });
  const ordered = snippets.slice().reverse(); // newest first
  body.innerHTML = `
    <button class="archive-back" data-act="archive-back">← Back to list</button>
    <div class="glass-card" style="margin-bottom:14px;padding:14px">
      <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:8px">
        <div style="min-width:0">
          <div style="font-weight:600;font-size:1rem;word-break:break-word">${escHtml(a.label || 'Untitled session')}</div>
          <div style="font-size:.75rem;color:#6A6E79;margin-top:4px">${new Date(a.created_at).toLocaleString()} · ${snippets.length} snippet${snippets.length === 1 ? '' : 's'}</div>
        </div>
        <button class="btn btn-danger btn-small" data-act="del-archive" data-id="${a.id}">Delete archive</button>
      </div>
    </div>
    ${ordered.length ? ordered.map((s, idx) => snippetItemHtml(s, idx, 'asnip')).join('') : '<div class="empty-state">No snippets in this archive.</div>'}
  `;
}

function selectArchiveSnippet(id) {
  const el = document.getElementById('asnip-' + id);
  if (!el) return;
  if (el.classList.contains('masked')) {
    el.classList.remove('masked');
    el.textContent = archiveCurrentSnippets[id] || '';
  }
  const range = document.createRange();
  range.selectNodeContents(el);
  const sel = window.getSelection();
  sel.removeAllRanges();
  sel.addRange(range);
  el.focus();
}

function deleteArchive(id) {
  showConfirmModal('Delete this archive?', 'All snippets in this archive will be permanently deleted. This cannot be undone.', 'Delete', async () => {
    const r = await fetch('/api/archive/' + encodeURIComponent(id), { method: 'DELETE', headers: CSRF_HEADERS });
    if (r.ok) { showToast('Archive deleted'); await loadArchiveList(); }
    else showToast('Delete failed', true);
  });
}

function deleteArchiveSnippet(id) {
  const isPw = archiveCurrentSnippetTypes[id] === 'password';
  const text = archiveCurrentSnippets[id] || '';
  const preview = isPw ? '' : (text.length > 80 ? text.slice(0, 80) + '…' : text);
  showConfirmModal(
    isPw ? 'Delete this password?' : 'Delete this snippet?',
    isPw ? 'It will be permanently removed from this archive.' : (preview ? escHtml(preview) : 'It will be permanently removed from this archive.'),
    'Delete',
    async () => {
      const r = await fetch('/api/archive/snippet/' + encodeURIComponent(id), { method: 'DELETE', headers: CSRF_HEADERS });
      if (!r.ok) { showToast('Delete failed', true); return; }
      if (archiveState.mode === 'detail') {
        archiveState.detail.snippets = archiveState.detail.snippets.filter(s => s.id !== id);
        renderArchiveDetail();
      } else if (archiveState.mode === 'search') {
        doArchiveSearch(archiveState.searchQ);
      }
    }
  );
}

init();
