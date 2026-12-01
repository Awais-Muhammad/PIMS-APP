'use strict';
const API = '../api';
const $ = (s, r = document) => r.querySelector(s);
const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const S = { access: null, refresh: sessionStorage.getItem('rt'), me: null, boot: null, schemaCache: {} };

function toast(m, bad) { const t = $('#toast'); t.textContent = m; t.style.background = bad ? '#c62828' : '#222'; t.style.display = 'block'; clearTimeout(toast.t); toast.t = setTimeout(() => t.style.display = 'none', 3500); }
class ApiErr extends Error { constructor(r, j) { super(j?.error?.message || 'Request failed'); this.status = r.status; this.code = j?.error?.code; this.details = j?.error?.details; } }

async function raw(method, path, body, form) {
  const opt = { method, headers: {} };
  if (S.access) opt.headers.Authorization = 'Bearer ' + S.access;
  if (form) opt.body = form; else if (body !== undefined) { opt.headers['Content-Type'] = 'application/json'; opt.body = JSON.stringify(body); }
  return fetch(API + path, opt);
}
async function refresh() {
  if (!S.refresh) return false;
  const r = await fetch(API + '/auth/refresh', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ refresh_token: S.refresh }) });
  if (!r.ok) return false;
  const j = await r.json(); S.access = j.access_token; S.refresh = j.refresh_token; sessionStorage.setItem('rt', S.refresh); return true;
}
async function api(method, path, body, form) {
  let r = await raw(method, path, body, form);
  if (r.status === 401 && await refresh()) r = await raw(method, path, body, form);
  if (r.status === 401) { logout(true); throw new Error('Session expired'); }
  const ct = r.headers.get('content-type') || '';
  const j = ct.includes('json') ? await r.json() : null;
  if (!r.ok) throw new ApiErr(r, j);
  return j;
}
async function download(path, name) {
  const r = await raw('GET', path); if (!r.ok) throw new Error('Download failed');
  const b = await r.blob(); const a = document.createElement('a'); a.href = URL.createObjectURL(b); a.download = name; a.click(); setTimeout(() => URL.revokeObjectURL(a.href), 5000);
}
const guard = fn => async (...a) => { try { return await fn(...a); } catch (e) { toast(e.message + (e.details?.fields ? ': ' + Object.entries(e.details.fields).map(([k, v]) => k + ' ' + v).join(', ') : ''), true); } };

// ---------- auth ----------
async function start() {
  if (S.refresh && await refresh()) { await boot(); return; }
  $('#login').classList.remove('hidden');
}
$('#loginForm').addEventListener('submit', guard(async e => {
  e.preventDefault(); $('#loginErr').textContent = '';
  const f = new FormData(e.target);
  const r = await fetch(API + '/auth/login', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ username: f.get('username'), password: f.get('password'), device: { id: 'web-admin', name: 'Admin web panel', platform: 'web' } }) });
  const j = await r.json();
  if (!r.ok) { $('#loginErr').textContent = j.error?.message || 'Login failed'; return; }
  if (!['super_admin', 'coordinator'].includes(j.user.role)) { $('#loginErr').textContent = 'The web panel is for Super Admin and Coordinator accounts. Use the mobile app.'; return; }
  S.access = j.access_token; S.refresh = j.refresh_token; sessionStorage.setItem('rt', S.refresh);
  $('#login').classList.add('hidden'); await boot();
}));
function logout(silent) {
  if (!silent && S.refresh) fetch(API + '/auth/logout', { method: 'POST', headers: { 'Content-Type': 'application/json', Authorization: 'Bearer ' + S.access }, body: JSON.stringify({ refresh_token: S.refresh }) }).catch(() => { });
  S.access = S.refresh = null; sessionStorage.removeItem('rt'); $('#shell').classList.add('hidden'); $('#login').classList.remove('hidden');
}
$('#logout').onclick = () => logout();
$('#burger').onclick = () => $('#menu').classList.toggle('open');

async function boot() {
  S.boot = await api('GET', '/me/bootstrap'); S.me = S.boot.user;
  $('#who').textContent = S.me.full_name + ' (' + S.me.role + ')';
  document.title = S.boot.settings.institution_name + ' - Admin';
  const items = [{ key: 'home', title: 'Dashboard', screen: 'home' }, ...S.boot.menu.filter(m => ROUTES.has(m.screen.split(':')[0]) || m.screen.startsWith('resource:') || m.screen.startsWith('users:'))];
  if (!items.find(i => i.screen === 'change_password')) items.push({ key: 'pw', title: 'Change password', screen: 'change_password' });
  $('#menu').innerHTML = items.map(i => `<a data-s="${esc(i.screen)}">${esc(i.title)}</a>`).join('');
  $('#menu').onclick = e => { const a = e.target.closest('a'); if (a) { go(a.dataset.s, a.textContent); $('#menu').classList.remove('open'); } };
  $('#shell').classList.remove('hidden'); go('home', 'Dashboard');
}
function go(screen, title) {
  document.querySelectorAll('#menu a').forEach(a => a.classList.toggle('on', a.dataset.s === screen));
  $('#title').textContent = title || screen; const v = $('#view'); v.innerHTML = '<p class="muted">Loading…</p>';
  const [name, arg] = screen.split(':'); const fn = VIEWS[name] || (screen.startsWith('resource:') ? VIEWS.resource : null);
  (guard(async () => { if (!fn) { v.innerHTML = '<p>This screen is available in the mobile app.</p>'; return; } await fn(v, arg, title); }))();
}

// ---------- helpers ----------
function modal(html, onReady) { const d = $('#dlg'); d.innerHTML = html; d.showModal(); d.querySelector('[data-close]')?.addEventListener('click', () => d.close()); onReady?.(d); return d; }
function table(cols, rows, actions) {
  return `<div class="scroll"><table><thead><tr>${cols.map(c => `<th>${esc(c.label)}</th>`).join('')}${actions ? '<th></th>' : ''}</tr></thead><tbody>${rows.map((r, i) => `<tr>${cols.map(c => `<td>${c.html ? c.html(r) : esc(fmt(r[c.key]))}</td>`).join('')}${actions ? `<td>${actions(r, i)}</td>` : ''}</tr>`).join('') || `<tr><td colspan="${cols.length + 1}" class="muted">No records</td></tr>`}</tbody></table></div>`;
}
const fmt = v => v === null || v === undefined ? '' : (typeof v === 'object' ? JSON.stringify(v) : String(v));
const can = p => S.boot.permissions.permissions[p] === true || S.me.role === 'super_admin';
async function schema(res) { return S.schemaCache[res] ??= await api('GET', '/r-schema/' + res); }
async function lookup(ref) { return (await api('GET', '/lookup/' + ref)).data; }
function fieldHtml(f, v, opts) {
  const n = esc(f.name), val = v ?? '';
  if (f.t === 'enum') return `<select name="${n}">${f.req ? '' : '<option value=""></option>'}${f.values.map(x => `<option ${x === val ? 'selected' : ''}>${esc(x)}</option>`).join('')}</select>`;
  if (f.t === 'fk') return `<select name="${n}" data-ref="${esc(f.ref)}" data-val="${esc(val)}"><option value=""></option></select>`;
  if (f.t === 'bool') return `<select name="${n}"><option value="0" ${!+val ? 'selected' : ''}>No</option><option value="1" ${+val ? 'selected' : ''}>Yes</option></select>`;
  if (f.t === 'text') return `<textarea name="${n}" rows="3">${esc(val)}</textarea>`;
  const type = { date: 'date', time: 'time', int: 'number', decimal: 'number', datetime: 'datetime-local' }[f.t] || (f.password ? 'password' : 'text');
  return `<input name="${n}" type="${type}" ${f.t === 'decimal' ? 'step="0.01"' : ''} value="${esc(f.t === 'datetime' ? String(val).replace(' ', 'T').slice(0, 16) : (f.t === 'time' ? String(val).slice(0, 5) : val))}">`;
}
async function fillRefs(root) { for (const s of root.querySelectorAll('select[data-ref]')) { const rows = await lookup(s.dataset.ref); s.innerHTML = '<option value=""></option>' + rows.map(r => `<option value="${r.id}" ${String(r.id) === s.dataset.val ? 'selected' : ''}>${esc(r.label)}</option>`).join(''); } }
function collect(form, fields) {
  const out = {};
  for (const f of fields) {
    const el = form.elements[f.name]; if (!el) continue; let v = el.value;
    if (v === '') { out[f.name] = f.req ? '' : null; continue; }
    if (f.t === 'int' || f.t === 'fk') v = parseInt(v, 10); else if (f.t === 'decimal') v = parseFloat(v); else if (f.t === 'bool') v = v === '1'; else if (f.t === 'datetime') v = v.replace('T', ' ') + ':00';
    out[f.name] = v;
  }
  return out;
}
function formDialog(title, fields, values, onSave, extra = '') {
  const labelOf = f => `<label>${esc(f.label)}${f.req ? ' *' : ''}${fieldHtml(f, values?.[f.name])}</label>`;
  const d = modal(`<form><h3>${esc(title)}</h3>${fields.map(labelOf).join('')}${extra}<p class="err" id="ferr"></p><div class="bar"><button class="primary">Save</button><button type="button" data-close>Cancel</button></div></form>`, async d => { await fillRefs(d); });
  d.querySelector('form').onsubmit = async e => {
    e.preventDefault();
    try { const f = e.target; await onSave(collect(f, fields), f); if (d.contains(f)) d.close(); }   // onSave may have replaced the dialog content (e.g. temp password)
    catch (er) { $('#ferr').textContent = er.message + (er.details?.fields ? ' - ' + Object.entries(er.details.fields).map(([k, v]) => k + ': ' + v).join('; ') : ''); }
  };
}
function pager(meta, cb) { if (!meta) return ''; const pages = Math.max(1, Math.ceil(meta.total / meta.per_page)); return `<div class="bar"><button data-p="${meta.page - 1}" ${meta.page <= 1 ? 'disabled' : ''}>Prev</button> Page ${meta.page}/${pages} (${meta.total}) <button data-p="${meta.page + 1}" ${meta.page >= pages ? 'disabled' : ''}>Next</button></div>`; }

// ---------- views ----------
const VIEWS = {};
const ROUTES = new Set(['home', 'permissions', 'settings', 'audit', 'backups', 'devices', 'apk_versions', 'broadcast', 'timetable_manager', 'fees_admin', 'leaves_admin', 'reports', 'teacher_attendance_admin', 'results_admin', 'change_password']);

VIEWS.home = async v => {
  const d = await api('GET', '/me/dashboard').catch(() => ({}));
  const stats = Object.entries(d).filter(([, x]) => typeof x === 'number' || typeof x === 'string');
  v.innerHTML = `<h2>${esc(S.boot.settings.institution_name)}</h2><div class="grid">${stats.map(([k, x]) => `<div class="stat"><b>${esc(x)}</b>${esc(k.replace(/_/g, ' '))}</div>`).join('')}</div>`;
};

VIEWS.resource = async (v, res, title) => {
  const sc = await schema(res); let page = 1, q = '';
  const extraBtn = (r) => res === 'attendance_stations' ? `<button data-a="qr" data-id="${r.id}">Print QR</button> ` : '';
  async function load() {
    const j = await api('GET', `/r/${res}?page=${page}&per_page=25&q=${encodeURIComponent(q)}`);
    const cols = sc.fields.filter(f => f.t !== 'text').slice(0, 7).map(f => ({ label: f.label, html: r => esc(fmt(f.t === 'fk' ? (r[f.name + '_label'] ?? r[f.name]) : r[f.name])) }));
    v.innerHTML = `<div class="bar"><input id="q" placeholder="Search" value="${esc(q)}">${!sc.readonly && can(sc.module + '.create') ? '<button class="primary" id="add">+ Add</button>' : ''}</div>` +
      table(cols, j.data, r => extraBtn(r) + (!sc.readonly && can(sc.module + '.edit') ? `<button data-a="edit" data-id="${r.id}">Edit</button> ` : '') + (!sc.readonly && can(sc.module + '.delete') ? `<button class="danger" data-a="del" data-id="${r.id}">Delete</button>` : '')) + pager(j.meta);
    $('#q').onchange = e => { q = e.target.value; page = 1; guard(load)(); };
    v.querySelectorAll('[data-p]').forEach(b => b.onclick = () => { page = +b.dataset.p; guard(load)(); });
    $('#add')?.addEventListener('click', () => formDialog('Add ' + sc.title, sc.fields, {}, async body => { await api('POST', `/r/${res}`, body); toast('Saved'); load(); }));
    v.querySelectorAll('[data-a]').forEach(b => b.onclick = guard(async () => {
      const id = b.dataset.id, row = j.data.find(x => String(x.id) === id);
      if (b.dataset.a === 'edit') formDialog('Edit ' + sc.title, sc.fields, await api('GET', `/r/${res}/${id}`), async body => { await api('PUT', `/r/${res}/${id}`, body); toast('Saved'); load(); });
      if (b.dataset.a === 'del' && confirm('Delete this record?')) { await api('DELETE', `/r/${res}/${id}`); toast('Deleted'); load(); }
      if (b.dataset.a === 'qr') printStation(row);
    }));
  }
  await load();
};
async function printStation(st) {
  const j = await api('GET', `/stations/${st.id}/qr`);
  modal(`<h3>${esc(st.name)}</h3><div style="max-width:320px;margin:auto">${j.svg}</div><p class="muted">Print and stick at the gate. Teachers scan it with the app (GPS must be inside ${esc(st.radius_m)} m).</p>
  <div class="bar"><button class="primary" onclick="window.print()">Print</button><button class="danger" id="rep">Replace code</button><button data-close>Close</button></div>`, d => {
    d.querySelector('#rep').onclick = guard(async () => { if (confirm('The old printed QR stops working immediately. Continue?')) { await api('POST', `/stations/${st.id}/replace-code`, {}); d.close(); printStation(st); } });
  });
}
for (const role of ['student', 'teacher', 'coordinator']) { /* registered via users:<role> */ }
VIEWS.users = async (v, role) => {
  let page = 1, q = '';
  async function load() {
    const j = await api('GET', `/users?role=${role}&page=${page}&per_page=25&q=${encodeURIComponent(q)}`);
    v.innerHTML = `<div class="bar"><input id="q" placeholder="Search name/username" value="${esc(q)}">${can(role + 's.create') || can(role + 's.manage') ? '<button class="primary" id="add">+ Add ' + role + '</button>' : ''}</div>` +
      table([{ label: 'Code', key: 'code' }, { label: 'Name', key: 'full_name' }, { label: 'Username', key: 'username' }, { label: 'Email', key: 'email' }, { label: 'Status', html: r => `<span class="tag ${r.status === 'active' ? 'good' : 'bad'}">${esc(r.status)}</span>` }, { label: 'Last login', key: 'last_login_at' }], j.data,
        r => `<button data-a="edit" data-id="${r.id}">Edit</button> <button data-a="pw" data-id="${r.id}">Reset password</button> <button data-a="rev" data-id="${r.id}">Sign out devices</button> ` + (role === 'student' ? `<button class="danger" data-a="del" data-id="${r.id}">Delete</button>` : '')) + pager(j.meta);
    $('#q').onchange = e => { q = e.target.value; page = 1; guard(load)(); };
    v.querySelectorAll('[data-p]').forEach(b => b.onclick = () => { page = +b.dataset.p; guard(load)(); });
    $('#add')?.addEventListener('click', () => userForm(role, null, load));
    v.querySelectorAll('[data-a]').forEach(b => b.onclick = guard(async () => {
      const id = b.dataset.id;
      if (b.dataset.a === 'edit') userForm(role, await api('GET', '/users/' + id), load);
      if (b.dataset.a === 'pw') { const r = await api('POST', `/users/${id}/reset-password`, {}); modal(`<h3>Temporary password</h3><p>Share it securely. The user must change it at next login.</p><h2><code>${esc(r.temporary_password)}</code></h2><button data-close>Close</button>`); }
      if (b.dataset.a === 'rev') { await api('POST', `/users/${id}/revoke-sessions`, {}); toast('All sessions revoked'); }
      if (b.dataset.a === 'del' && confirm('Delete this user permanently?')) { await api('DELETE', '/users/' + id); load(); }
    }));
  }
  await load();
};
const PROFILE_FIELDS = {
  student: [{ name: 'reg_no', label: 'Registration no.', t: 'string', req: true }, { name: 'program_id', label: 'Program', t: 'fk', ref: 'programs', req: true }, { name: 'admission_date', label: 'Admission date', t: 'date' }, { name: 'guardian_name', label: 'Guardian', t: 'string' }, { name: 'guardian_phone', label: 'Guardian phone', t: 'string' }, { name: 'address', label: 'Address', t: 'string' }],
  teacher: [{ name: 'employee_no', label: 'Employee no.', t: 'string', req: true }, { name: 'department_id', label: 'Department', t: 'fk', ref: 'departments', req: true }, { name: 'designation', label: 'Designation', t: 'string' }, { name: 'qualification', label: 'Qualification', t: 'string' }, { name: 'joining_date', label: 'Joining date', t: 'date' }],
  coordinator: [{ name: 'employee_no', label: 'Employee no.', t: 'string', req: true }, { name: 'department_id', label: 'Department', t: 'fk', ref: 'departments' }, { name: 'designation', label: 'Designation', t: 'string' }],
};
function userForm(role, existing, done) {
  const base = [{ name: 'full_name', label: 'Full name', t: 'string', req: true }, { name: 'username', label: 'Username', t: 'string', req: true }, { name: 'email', label: 'Email', t: 'string' }, { name: 'phone', label: 'Phone', t: 'string' }, { name: 'status', label: 'Status', t: 'enum', values: ['active', 'inactive'] }];
  const fields = [...base, ...PROFILE_FIELDS[role], ...(existing ? [] : [{ name: 'password', label: 'Password (blank = generate temporary)', t: 'string', password: true }])];
  const extra = (!existing && role === 'student') ? '<label>Enroll in class (optional)<select name="__class" data-ref="classes"><option value=""></option></select></label>' : '';
  formDialog((existing ? 'Edit ' : 'Add ') + role, fields, existing ? { ...existing, ...(existing.profile || {}) } : { status: 'active' }, async (body, form) => {
    for (const k of Object.keys(body)) if (body[k] === null || body[k] === '') delete body[k];
    if (existing) { await api('PUT', '/users/' + existing.id, body); toast('Saved'); }
    else {
      body.role = role; const cls = form.elements.__class?.value; if (cls) body.enrollment = { class_id: +cls };
      const r = await api('POST', '/users', body);
      if (r.temporary_password) modal(`<h3>User created</h3><p>Temporary password (shown once):</p><h2><code>${esc(r.temporary_password)}</code></h2><button data-close>Close</button>`); else toast('Created');
    }
    done();
  }, extra);
}
VIEWS.users.alias = true;

VIEWS.permissions = async v => {
  const [roles, profiles, catalog] = await Promise.all([api('GET', '/admin/roles'), api('GET', '/admin/profiles'), api('GET', '/admin/permissions/catalog')]);
  const mods = catalog.modules;
  v.innerHTML = `<div class="bar"><select id="tt"><option value="role">Role</option><option value="profile">Permission profile</option><option value="user">Individual user</option></select><select id="tid"></select><input id="uq" placeholder="user name / username" class="hidden"><button id="uf" class="hidden">Find</button><button id="np">+ New profile</button></div><div id="pm"></div>`;
  const tt = $('#tt'), tid = $('#tid');
  function fillIds() {
    $('#uq').classList.toggle('hidden', tt.value !== 'user'); $('#uf').classList.toggle('hidden', tt.value !== 'user'); $('#np').classList.toggle('hidden', tt.value !== 'profile');
    const list = tt.value === 'role' ? (roles.data || roles).filter(r => r.code !== 'super_admin') : tt.value === 'profile' ? (profiles.data || []) : [];
    tid.innerHTML = list.map(r => `<option value="${r.id}">${esc(r.name)}</option>`).join(''); if (tt.value !== 'user') guard(loadMatrix)();
  }
  tt.onchange = fillIds; tid.onchange = guard(loadMatrix);
  $('#uf').onclick = guard(async () => { const out = []; for (const role of ['student', 'teacher', 'coordinator']) { const j = await api('GET', `/users?role=${role}&per_page=15&q=${encodeURIComponent($('#uq').value)}`); out.push(...j.data); } tid.innerHTML = out.map(u => `<option value="${u.id}">${esc(u.full_name)} (${esc(u.username)})</option>`).join(''); if (out.length) loadMatrix(); });
  $('#np').onclick = () => formDialog('New permission profile', [{ name: 'name', label: 'Name', t: 'string', req: true }, { name: 'description', label: 'Description', t: 'string' }, { name: 'copy_from_role_id', label: 'Copy from role', t: 'enum', values: (roles.data || []).filter(r => r.code !== 'super_admin').map(r => String(r.id)) }], {}, async b => { await api('POST', '/admin/profiles', b); VIEWS.permissions(v); });
  async function loadMatrix() {
    if (!tid.value) { $('#pm').innerHTML = ''; return; }
    const target = tt.value, id = tid.value, data = await api('GET', `/admin/permissions/${target}/${id}`);
    const tri = target !== 'role'; const actions = mods[0].actions;
    const cell = (kind, code, val) => `<input type="checkbox" class="tri" data-k="${kind}" data-c="${esc(code)}" data-v="${val === undefined || val === null ? 'n' : val ? '1' : '0'}">`;
    $('#pm').innerHTML = `<p class="muted">${tri ? 'Cycle: inherit (dash) → allow (✔) → deny (✘). Inherit means the role/profile value applies.' : 'Checked = allowed.'} Module OFF hides everything in it.</p><div class="scroll"><table class="pm"><thead><tr><th>Module</th><th>ON</th>${actions.map(a => `<th>${esc(a)}</th>`).join('')}</tr></thead><tbody>${mods.map(m => `<tr class="mod"><td>${esc(m.name)}</td><td>${cell('m', m.code, data.modules[m.code])}</td>${actions.map(a => `<td>${cell('p', m.code + '.' + a, data.permissions[m.code + '.' + a])}</td>`).join('')}</tr>`).join('')}</tbody></table></div><div class="bar"><button class="primary" id="sv">Save permissions</button>${target === 'profile' ? '<button class="danger" id="dp">Delete profile</button>' : ''}${target === 'user' ? '<select id="ap"><option value="">— no profile —</option>' + (profiles.data || []).map(p => `<option value="${p.id}" ${data.profile_id == p.id ? 'selected' : ''}>${esc(p.name)}</option>`).join('') + '</select><button id="sp">Assign profile</button>' : ''}</div>`;
    $('#pm').querySelectorAll('.tri').forEach(c => {
      const sync = () => { const s = c.dataset.v; c.indeterminate = tri && s === 'n'; c.checked = s === '1'; c.style.opacity = s === '0' ? .35 : 1; c.title = { n: 'inherit', 1: 'allow', 0: 'deny' }[s]; };
      sync(); c.onclick = e => { e.preventDefault(); const s = c.dataset.v; c.dataset.v = tri ? ({ n: '1', 1: '0', 0: 'n' }[s]) : (s === '1' ? '0' : '1'); sync(); };
    });
    $('#sv').onclick = guard(async () => { const body = { modules: {}, permissions: {} }; $('#pm').querySelectorAll('.tri').forEach(c => { const val = c.dataset.v === 'n' ? null : c.dataset.v === '1'; (c.dataset.k === 'm' ? body.modules : body.permissions)[c.dataset.c] = tri ? val : !!val; }); await api('PUT', `/admin/permissions/${target}/${id}`, body); toast('Permissions saved - effective on next request'); });
    $('#dp')?.addEventListener('click', guard(async () => { if (confirm('Delete profile? Users revert to their role permissions.')) { await api('DELETE', '/admin/profiles/' + id); VIEWS.permissions(v); } }));
    $('#sp')?.addEventListener('click', guard(async () => { await api('POST', `/admin/users/${id}/profile`, { profile_id: $('#ap').value ? +$('#ap').value : null }); toast('Profile assigned'); loadMatrix(); }));
  }
  fillIds();
};

VIEWS.settings = async v => {
  const s = (await api('GET', '/admin/settings')).settings;
  v.innerHTML = `<form class="card" style="width:min(560px,100%)">${Object.entries(s).map(([k, x]) => `<label>${esc(k.replace(/_/g, ' '))}<input name="${esc(k)}" value="${esc(x)}"></label>`).join('')}<button class="primary">Save settings</button></form>`;
  v.querySelector('form').onsubmit = guard(async e => { e.preventDefault(); const b = {}; for (const [k, x] of new FormData(e.target)) if (String(s[k]) !== x) b[k] = x; if (!Object.keys(b).length) return toast('No changes'); await api('PUT', '/admin/settings', b); toast('Settings saved'); });
};
VIEWS.audit = async v => {
  let page = 1;
  async function load() { const j = await api('GET', `/admin/audit?page=${page}&per_page=50`); v.innerHTML = table([{ label: 'When', key: 'created_at' }, { label: 'User', html: r => esc(r.full_name || r.user_id) }, { label: 'Action', key: 'action' }, { label: 'Entity', html: r => esc(r.entity + ' #' + (r.entity_id ?? '')) }, { label: 'IP', key: 'ip' }, { label: 'Details', key: 'details' }], j.data) + pager(j.meta); v.querySelectorAll('[data-p]').forEach(b => b.onclick = () => { page = +b.dataset.p; guard(load)(); }); }
  await load();
};
VIEWS.backups = async v => {
  async function load() {
    const j = await api('GET', '/admin/backups');
    v.innerHTML = `<div class="bar"><button class="primary" id="mk">Create backup now</button></div><p class="muted">Backups are stored outside public_html. Download and keep an off-server copy regularly.</p>` + table([{ label: 'File', key: 'file' }, { label: 'Size (KB)', html: r => Math.round(r.size / 1024) }, { label: 'Created', key: 'created_at' }], j.data, r => `<button data-f="${esc(r.file)}">Download</button>`);
    $('#mk').onclick = guard(async () => { await api('POST', '/admin/backups', {}); toast('Backup created'); load(); });
    v.querySelectorAll('[data-f]').forEach(b => b.onclick = guard(() => download('/admin/backups/' + b.dataset.f, b.dataset.f)));
  }
  await load();
};
VIEWS.devices = async v => {
  async function load() {
    const [d, s] = await Promise.all([api('GET', '/admin/devices'), api('GET', '/admin/sessions')]);
    v.innerHTML = '<h3>Devices</h3>' + table([{ label: 'User', html: r => esc(r.full_name || r.username) }, { label: 'Device', html: r => esc((r.name || '') + ' ' + r.device_uid.slice(0, 10)) }, { label: 'App', key: 'app_version' }, { label: 'Last seen', key: 'last_seen_at' }, { label: 'Status', key: 'status' }], d.data,
      r => r.status === 'blocked' ? `<button data-d="${r.id}" data-a="unblock">Unblock</button>` : `<button class="danger" data-d="${r.id}" data-a="block">Block</button>`) +
      '<h3>Active sessions</h3>' + table([{ label: 'User', html: r => esc(r.full_name || r.username) }, { label: 'IP', key: 'ip' }, { label: 'Since', key: 'created_at' }, { label: 'Last used', key: 'last_used_at' }], s.data, r => `<button data-s="${r.id}">Revoke</button>`);
    v.querySelectorAll('[data-d]').forEach(b => b.onclick = guard(async () => { await api('POST', `/admin/devices/${b.dataset.d}/${b.dataset.a}`, {}); load(); }));
    v.querySelectorAll('[data-s]').forEach(b => b.onclick = guard(async () => { await api('POST', `/admin/sessions/${b.dataset.s}/revoke`, {}); load(); }));
  }
  await load();
};
VIEWS.apk_versions = async v => {
  async function load() {
    const j = await api('GET', '/admin/app-versions');
    v.innerHTML = `<div class="bar"><button class="primary" id="up">+ Upload new APK</button></div><p class="muted">Release flow: upload → publish. Users see "Update available" in the app and install the new APK over the old one (same signing key required).</p>` +
      table([{ label: 'Version', key: 'version_name' }, { label: 'Code', key: 'version_code' }, { label: 'Status', html: r => `<span class="tag">${esc(r.status)}</span>${+r.is_mandatory ? ' <span class="tag bad">mandatory</span>' : ''}` }, { label: 'Size MB', html: r => (r.size_bytes / 1048576).toFixed(1) }, { label: 'SHA-256', html: r => `<small>${esc((r.sha256 || '').slice(0, 16))}…</small>` }, { label: 'Notes', key: 'release_notes' }], j.data,
        r => (r.status !== 'published' ? `<button data-a="publish" data-id="${r.id}" class="primary">Publish</button> ` : `<button data-a="withdraw" data-id="${r.id}">Withdraw</button> `) + (r.status !== 'published' ? `<button class="danger" data-a="delete" data-id="${r.id}">Delete</button>` : ''));
    $('#up').onclick = () => modal(`<form><h3>Upload APK</h3><label>APK file<input type="file" name="apk" accept=".apk" required></label><label>Version name (e.g. 1.0.1)<input name="version_name" required></label><label>Version code (integer, higher than the previous)<input name="version_code" type="number" required></label><label>Release notes<textarea name="release_notes"></textarea></label><label><input type="checkbox" name="is_mandatory" value="1" style="display:inline;width:auto"> Mandatory update</label><p class="muted">If your host limits uploads, put the APK in uni_private/storage/apk via File Manager and enter its file name in "server_file".</p><label>server_file (optional)<input name="server_file"></label><p class="err" id="ferr"></p><div class="bar"><button class="primary">Upload</button><button type="button" data-close>Cancel</button></div></form>`, d => {
      d.querySelector('form').onsubmit = async e => { e.preventDefault(); const fd = new FormData(e.target); if (!fd.get('apk').name) fd.delete('apk'); if (!fd.get('server_file')) fd.delete('server_file'); try { await api('POST', '/admin/app-versions', undefined, fd); d.close(); toast('Uploaded as draft'); load(); } catch (er) { $('#ferr').textContent = er.message; } };
    });
    v.querySelectorAll('[data-a]').forEach(b => b.onclick = guard(async () => { const id = b.dataset.id, a = b.dataset.a; if (a === 'delete') { if (confirm('Delete this draft?')) await api('DELETE', '/admin/app-versions/' + id); } else await api('POST', `/admin/app-versions/${id}/${a}`, {}); load(); }));
  }
  await load();
};
VIEWS.broadcast = async v => {
  v.innerHTML = `<form class="card" style="width:min(520px,100%)"><label>Audience<select name="audience"><option value="all">Everyone</option><option value="students">All students</option><option value="teachers">All teachers</option><option value="coordinators">All coordinators</option></select></label><label>Title<input name="title" required></label><label>Message<textarea name="body" rows="4" required></textarea></label><button class="primary">Send</button></form>`;
  v.querySelector('form').onsubmit = guard(async e => { e.preventDefault(); const f = Object.fromEntries(new FormData(e.target)); const r = await api('POST', '/admin/notifications/broadcast', { title: f.title, body: f.body, audience: f.audience }); toast('Sent to ' + r.sent + ' users'); e.target.reset(); });
};
VIEWS.leaves_admin = async v => {
  async function load() {
    const j = await api('GET', '/leaves?scope=all');
    v.innerHTML = table([{ label: 'Name', key: 'full_name' }, { label: 'Role', key: 'role' }, { label: 'From', key: 'from_date' }, { label: 'To', key: 'to_date' }, { label: 'Reason', key: 'reason' }, { label: 'Status', key: 'status' }], j.data, r => r.status === 'pending' ? `<button class="primary" data-d="approved" data-id="${r.id}">Approve</button> <button class="danger" data-d="rejected" data-id="${r.id}">Reject</button>` : '');
    v.querySelectorAll('[data-d]').forEach(b => b.onclick = guard(async () => { await api('POST', `/leaves/${b.dataset.id}/decide`, { decision: b.dataset.d }); load(); }));
  }
  await load();
};
VIEWS.fees_admin = async v => {
  let page = 1;
  async function load() {
    const j = await api('GET', `/fees/vouchers?page=${page}&per_page=25`);
    v.innerHTML = `<div class="bar"><button class="primary" id="gen">Generate vouchers for a class</button></div>` + table([{ label: 'Voucher', key: 'voucher_no' }, { label: 'Student', html: r => esc(r.reg_no + ' ' + r.full_name) }, { label: 'Due', key: 'due_date' }, { label: 'Total (with fine)', html: r => esc(r.calc.total) }, { label: 'Paid', html: r => esc(r.calc.paid) }, { label: 'Outstanding', html: r => esc(r.calc.outstanding) }, { label: 'Status', key: 'status' }], j.data, r => `<button data-pay="${r.id}">Record payment</button> <button data-pdf="${r.id}">PDF</button>`) + pager(j.meta);
    v.querySelectorAll('[data-p]').forEach(b => b.onclick = () => { page = +b.dataset.p; guard(load)(); });
    $('#gen').onclick = () => formDialog('Generate fee vouchers', [{ name: 'structure_id', label: 'Fee structure', t: 'fk', ref: 'fee_structures', req: true }, { name: 'class_id', label: 'Class', t: 'fk', ref: 'classes', req: true }, { name: 'due_date', label: 'Due date', t: 'date', req: true }], {}, async b => { const r = await api('POST', '/fees/generate', b); toast('Created ' + (r.created ?? '') + ' vouchers'); load(); });
    v.querySelectorAll('[data-pay]').forEach(b => b.onclick = () => formDialog('Record payment', [{ name: 'amount', label: 'Amount', t: 'decimal', req: true }, { name: 'method', label: 'Method', t: 'enum', values: ['cash', 'bank', 'online', 'other'] }, { name: 'reference', label: 'Reference', t: 'string' }], {}, async body => { await api('POST', `/fees/vouchers/${b.dataset.pay}/payments`, body); toast('Payment recorded'); load(); }));
    v.querySelectorAll('[data-pdf]').forEach(b => b.onclick = guard(() => download(`/fees/vouchers/${b.dataset.pdf}/pdf`, 'voucher-' + b.dataset.pdf + '.pdf')));
  }
  await load();
};
VIEWS.results_admin = async v => {
  const ex = (await api('GET', '/r/examinations?per_page=100')).data;
  v.innerHTML = table([{ label: 'Examination', key: 'name' }, { label: 'Status', key: 'results_status' }], ex, r => `<button class="primary" data-a="publish-results" data-id="${r.id}">Publish results</button> <button data-a="unpublish-results" data-id="${r.id}">Unpublish</button>`) + '<p class="muted">Marks are entered by teachers in the mobile app. Publishing computes grades and GPA and notifies students.</p>';
  v.querySelectorAll('[data-a]').forEach(b => b.onclick = guard(async () => { if (confirm('Proceed?')) { await api('POST', `/examinations/${b.dataset.id}/${b.dataset.a}`, {}); toast('Done'); } }));
};
VIEWS.reports = async v => {
  v.innerHTML = `<div class="bar"><select id="rep"><option value="attendance">Student attendance (choose a class)</option><option value="teacher-workload">Teacher workload</option><option value="teacher-attendance">Teacher attendance</option><option value="fees">Fees</option></select><input type="date" id="from"><input type="date" id="to"><select id="cls"><option value="">All classes</option></select><button class="primary" id="go">Show</button>
  <button id="csv">CSV</button><button id="xlsx">Excel</button><button id="pdf">PDF</button></div><div id="out"></div>`;
  lookup('classes').then(c => $('#cls').innerHTML += c.map(x => `<option value="${x.id}">${esc(x.label)}</option>`).join('')).catch(() => { });
  const qs = () => `?from=${$('#from').value}&to=${$('#to').value}&class_id=${$('#cls').value}`;
  $('#go').onclick = guard(async () => { const j = await api('GET', `/reports/${$('#rep').value}${qs()}`); $('#out').innerHTML = `<h3>${esc(j.title)}</h3>` + table(j.headers.map((h, i) => ({ label: h, html: r => esc(r[i]) })), j.rows); });
  for (const f of ['csv', 'xlsx', 'pdf']) $('#' + f).onclick = guard(() => download(`/reports/${$('#rep').value}${qs()}&format=${f}`, `report.${f}`));
};
VIEWS.teacher_attendance_admin = async v => {
  const j = await api('GET', '/teacher-attendance?per_page=100');
  v.innerHTML = table([{ label: 'Date', key: 'attendance_date' }, { label: 'Teacher', html: r => esc(r.teacher_name || r.full_name || r.teacher_id) }, { label: 'In', key: 'check_in_time' }, { label: 'Out', key: 'check_out_time' }, { label: 'Station', key: 'station' }, { label: 'Verification', html: r => `<span class="tag ${r.verification_status === 'flagged' ? 'bad' : 'good'}">${esc(r.verification_status)}</span>` }, { label: 'Flags', key: 'flags' }], j.data);
};
VIEWS.timetable_manager = async v => {
  async function list() {
    const j = await api('GET', '/timetables');
    v.innerHTML = `<div class="bar"><button class="primary" id="new">+ New timetable</button></div>` + table([{ label: 'Name', key: 'name' }, { label: 'Class', key: 'class_name' }, { label: 'Section', key: 'section_name' }, { label: 'Status', key: 'status' }, { label: 'Version', key: 'version' }], j.data, r => `<button data-id="${r.id}">Open</button>`);
    $('#new').onclick = () => formDialog('New timetable', [{ name: 'name', label: 'Name', t: 'string', req: true }, { name: 'class_id', label: 'Class', t: 'fk', ref: 'classes', req: true }, { name: 'section_id', label: 'Section', t: 'fk', ref: 'sections' }], {}, async b => { const t = await api('POST', '/timetables', b); open(t.id); });
    v.querySelectorAll('[data-id]').forEach(b => b.onclick = () => open(b.dataset.id));
  }
  async function open(id) {
    const t = await api('GET', '/timetables/' + id); const days = ['', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
    const draft = t.status !== 'published';
    v.innerHTML = `<div class="bar"><button id="back">&larr; All</button><b>${esc(t.name)}</b><span class="tag">${esc(t.status)}</span>${draft ? '<button class="primary" id="add">+ Add lecture</button><button id="pub" class="primary">Publish</button>' : '<button id="unpub">Unpublish</button>'}<button id="exp">Export PDF</button></div>` +
      (t.working_days || [1, 2, 3, 4, 5]).map(d => `<h4>${days[d]}</h4>` + table([{ label: 'Time', html: r => esc(r.start_time.slice(0, 5) + ' - ' + r.end_time.slice(0, 5)) }, { label: 'Subject', html: r => esc(r.subject || r.subject_name || r.course_id) }, { label: 'Teacher', html: r => esc(r.teacher_name || r.teacher || r.teacher_id) }, { label: 'Room', html: r => esc(r.room || r.classroom_name || '') }], t.entries.filter(e => +e.day_of_week === d), draft ? r => `<button class="danger" data-del="${r.id}">Remove</button>` : null)).join('');
    $('#back').onclick = () => guard(list)();
    $('#exp').onclick = guard(() => download(`/timetables/${id}/export?format=pdf`, 'timetable.pdf'));
    $('#add')?.addEventListener('click', () => formDialog('Add lecture', [{ name: 'day_of_week', label: 'Day', t: 'enum', values: ['1', '2', '3', '4', '5', '6', '7'], req: true }, { name: 'period_id', label: 'Period', t: 'fk', ref: 'time_periods' }, { name: 'course_id', label: 'Course', t: 'fk', ref: 'courses', req: true }, { name: 'teacher_id', label: 'Teacher', t: 'fk', ref: 'teachers', req: true }, { name: 'classroom_id', label: 'Room', t: 'fk', ref: 'classrooms' }], {}, async b => {
      b.day_of_week = +b.day_of_week; if (!b.period_id) delete b.period_id; if (!b.classroom_id) delete b.classroom_id;
      try { await api('POST', `/timetables/${id}/entries`, b); toast('Lecture added'); open(id); }
      catch (e) { if (e.code === 'timetable_conflict') { throw new Error('Conflict: ' + (e.details?.conflicts || []).map(c => c.message).join(' | ')); } throw e; }
    }));
    v.querySelectorAll('[data-del]').forEach(b => b.onclick = guard(async () => { await api('DELETE', '/timetable-entries/' + b.dataset.del); open(id); }));
    $('#pub')?.addEventListener('click', guard(async () => { if (confirm('Publish and notify students and teachers?')) { await api('POST', `/timetables/${id}/publish`, {}); toast('Published'); open(id); } }));
    $('#unpub')?.addEventListener('click', guard(async () => { await api('POST', `/timetables/${id}/unpublish`, {}); open(id); }));
  }
  await list();
};
VIEWS.change_password = async v => {
  v.innerHTML = `<form class="card"><label>Current password<input type="password" name="current_password" required></label><label>New password<input type="password" name="new_password" required></label><button class="primary">Change</button></form>`;
  v.querySelector('form').onsubmit = guard(async e => { e.preventDefault(); await api('POST', '/auth/change-password', Object.fromEntries(new FormData(e.target))); toast('Password changed'); e.target.reset(); });
};
start();
