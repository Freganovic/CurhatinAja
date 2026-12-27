'use strict';
const $ = s => document.querySelector(s);
const page = document.body.dataset.page;
let csrf = '';

async function api(action, data = {}) {
  const ctl = new AbortController(), t = setTimeout(() => ctl.abort(), 10000);
  try {
    const r = await fetch(window.API_URL + '?action=' + action, { method: 'POST', signal: ctl.signal,
      headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'fetch', 'X-CSRF': csrf }, body: JSON.stringify(data) });
    const j = await r.json();
    if (r.status === 401 && page === 'admin') location.reload();
    if (!j.ok) throw new Error(j.error);
    return j;
  } catch (e) {
    throw e.name === 'AbortError' || e instanceof TypeError || e instanceof SyntaxError ? new Error('Koneksi bermasalah, mencoba lagi…') : e;
  } finally { clearTimeout(t); }
}
const el = (tag, cls, text) => { const n = document.createElement(tag); if (cls) n.className = cls; if (text !== undefined) n.textContent = text; return n; };
const time = iso => new Date(iso).toLocaleString('id-ID', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
const fail = e => { if ($('#error')) $('#error').textContent = e ? e.message : ''; };
const visible = () => document.visibilityState === 'visible';

// Polling satu-per-satu: tidak pernah ada dua request sync bersamaan
function poller(fn) {
  let timer, busy, again, errors = 0;
  async function run() {
    if (busy) { again = true; return; }
    clearTimeout(timer); busy = true;
    try { if (await fn()) again = true; if (errors) fail(); errors = 0; }
    catch (e) { errors++; fail(e); }
    busy = false;
    timer = setTimeout(run, again && !errors ? 0 : errors ? Math.min(2000 * errors, 15000) : visible() ? 1500 : 8000);
    again = false;
  }
  document.addEventListener('visibilitychange', () => visible() && run());
  run();
  return run;
}

let last = 0;
function reset(msg) { last = 0; $('#list').replaceChildren(el('div', 'empty', msg)); $('#typing').hidden = true; }
function render(res, me, other) {
  const list = $('#list');
  const bottom = !last || list.scrollHeight - list.scrollTop - list.clientHeight < 120;
  for (const m of res.messages) {
    if (+m.id <= last) continue;
    list.querySelector('.empty')?.remove();
    last = +m.id;
    const mine = m.sender_type === me, box = el('div', 'msg' + (mine ? ' mine' : ''));
    const meta = el('small', '', time(m.created_at));
    if (mine) { const tick = el('span', 'tick', ' ✓ Terkirim'); tick.dataset.id = m.id; meta.append(tick); }
    box.append(el('div', '', m.message), meta);
    list.append(box);
  }
  list.querySelectorAll('.tick').forEach(t => { if (+t.dataset.id <= res.read_upto) t.textContent = ' ✓✓ Dibaca'; });
  $('#typing').hidden = !res.typing;
  $('#typing').textContent = other + ' sedang mengetik…';
  if (bottom && res.messages.length) list.scrollTop = list.scrollHeight;
}

function composer(send, typing) {
  const input = $('#input'), btn = $('#send');
  let sending = false, typed = 0;
  async function submit() {
    const message = input.value.trim();
    if (!message || sending) return;
    sending = btn.disabled = true; btn.textContent = '…';
    try { await send(message); if (input.value.trim() === message) input.value = ''; fail(); $('#list').scrollTop = 1e9; }
    catch (e) { fail(e); }
    sending = btn.disabled = false; btn.textContent = 'Kirim'; input.focus();
  }
  btn.onclick = submit;
  input.onkeydown = e => { if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) { e.preventDefault(); submit(); } };
  input.oninput = () => { if (input.value && Date.now() - typed > 3000) { typed = Date.now(); typing().catch(() => {}); } };
}

if (page === 'landing') api('m_init').catch(() => {});

if (page === 'chat') (async function start() {
  try { $('#code').textContent = (await api('m_init')).code; }
  catch (e) { fail(e); setTimeout(start, 5000); return; }
  const hello = 'Belum ada pesan. Ceritakan apa saja, mulai dari yang paling ringan.';
  let cid = null, sync;
  sync = poller(async () => {
    const r = await api('m_sync', { after: last, read: visible() });
    if (r.cid !== cid) { const stale = last > 0; cid = r.cid; reset(hello); if (stale) return true; }
    if (r.cid) render(r, 'member', 'Admin');
    return r.more;
  });
  composer(async message => { await api('m_send', { message }); sync(); }, () => api('m_typing'));
})();

if (page === 'admin') (async function start() {
  try { csrf = (await api('a_me')).csrf; }
  catch (e) { fail(e); setTimeout(start, 5000); return; }
  if (!csrf) {
    const form = $('#login');
    form.hidden = false;
    form.onsubmit = async e => {
      e.preventDefault();
      try { await api('a_login', Object.fromEntries(new FormData(form))); location.reload(); }
      catch (err) { $('#loginerror').textContent = err.message; }
    };
    return;
  }
  $('.dash').hidden = false;
  $('#logout').onclick = async () => { try { await api('a_logout'); location.reload(); } catch (e) { fail(e); } };
  let current = 0, status = 'active', items = [];
  const composerEls = [$('#input'), $('#send')];
  composerEls.forEach(n => n.disabled = true);

  function open(id) {
    current = id; $('#input').value = '';
    const c = items.find(i => +i.id === id);
    $('#title').textContent = c ? c.code : 'Pilih percakapan';
    $('#state').textContent = '';
    reset(id ? 'Memuat…' : 'Belum ada percakapan yang dibuka.');
    $('.actions').hidden = !id;
    composerEls.forEach(n => n.disabled = !id);
    document.body.classList.toggle('open', !!id);
    if (id) thread();
  }
  function drawList() {
    const box = $('#convs');
    box.replaceChildren(...items.map(c => {
      const b = el('button', 'conv' + (+c.id === current ? ' on' : ''));
      const top = el('div'); top.append(el('strong', '', (+c.online ? '🟢 ' : '') + c.code), el('small', 'muted', time(c.at)));
      const bot = el('div'); bot.append(el('span', 'muted', c.preview || ''));
      if (+c.unread) bot.append(el('span', 'badge', c.unread));
      b.append(top, bot); b.onclick = () => { open(+c.id); drawList(); };
      return b;
    }));
    if (!items.length) box.append(el('div', 'empty', 'Belum ada percakapan.'));
    const total = items.reduce((n, c) => n + +c.unread, 0);
    document.title = (total ? `(${total}) ` : '') + 'Dashboard Admin';
    const c = items.find(i => +i.id === current);
    if (c) $('#state').textContent = (+c.online ? 'online' : 'offline') + ' · ' + (c.status === 'active' ? 'aktif' : 'diarsipkan');
  }
  const list = poller(async () => {
    const asked = status, r = await api('a_list', { status, q: $('#search').value.trim() });
    if (asked !== status) return true;
    items = r.items; drawList();
  });
  const thread = poller(async () => {
    const id = current;
    if (!id) return;
    const r = await api('a_thread', { id, after: last, read: visible() });
    if (id !== current) return true;
    $('#list').querySelector('.empty')?.remove();
    render(r, 'admin', 'Member');
    return r.more;
  });
  composer(async message => { await api('a_send', { id: current, message }); thread(); list(); }, () => api('a_typing', { id: current }));

  async function act(action, data) { try { await api(action, data); list(); return true; } catch (e) { fail(e); } }
  $('#search').oninput = () => list();
  $('#back').onclick = () => open(0);
  $('#readall').onclick = () => act('a_readall');
  $('#archive').onclick = async () => { if (await act('a_status', { id: current, status: status === 'active' ? 'archived' : 'active' })) open(0); };
  $('#delete').onclick = async () => { if (confirm('Hapus permanen percakapan ini?') && await act('a_delete', { id: current })) open(0); };
  document.querySelectorAll('[data-status]').forEach(b => b.onclick = () => {
    status = b.dataset.status;
    document.querySelectorAll('[data-status]').forEach(x => x.classList.toggle('on', x === b));
    $('#archive').textContent = status === 'active' ? 'Arsipkan' : 'Pulihkan';
    open(0); list();
  });
})();
