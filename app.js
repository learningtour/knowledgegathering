/* KnowledgeGathering — frontend */
'use strict';

const KG = {
  csrf: null,
  projects: [],
  currentProject: null,
  concepts: [],
  pendingFiles: [],
  queue: [],
};

const $ = (sel) => document.querySelector(sel);
const $$ = (sel) => Array.from(document.querySelectorAll(sel));

// ---------------------------------------------------------------------------
// API
// ---------------------------------------------------------------------------
async function api(path, { method = 'GET', json, form, timeout = 60000 } = {}) {
  const opts = { method, headers: {}, cache: 'no-store' };
  if (KG.csrf) opts.headers['X-CSRF-Token'] = KG.csrf;
  if (json) { opts.headers['Content-Type'] = 'application/json'; opts.body = JSON.stringify(json); }
  if (form) opts.body = form;

  // Time-out zodat een verzoek nooit eindeloos kan blijven hangen.
  const ctrl = new AbortController();
  opts.signal = ctrl.signal;
  const timer = setTimeout(() => ctrl.abort(), timeout);
  let res;
  try {
    res = await fetch('api/' + path, opts);
  } catch (e) {
    clearTimeout(timer);
    throw new Error(e.name === 'AbortError' ? 'Time-out — probeer opnieuw' : 'Netwerkfout — probeer opnieuw');
  }
  clearTimeout(timer);
  let data = null;
  try { data = await res.json(); } catch (e) {}
  if (!res.ok) throw new Error((data && data.error) || ('Fout ' + res.status));
  return data;
}

// ---------------------------------------------------------------------------
// Boot
// ---------------------------------------------------------------------------
async function boot() {
  try {
    const s = await api('session.php');
    if (s.loggedIn) { KG.csrf = s.csrf; enterApp(s); }
    else showLogin();
  } catch (e) { showLogin(); }
}

function showLogin() {
  $('#appView').classList.add('hidden');
  $('#loginView').classList.remove('hidden');
  setTimeout(() => $('#passwordInput').focus(), 100);
}

async function enterApp(session) {
  $('#loginView').classList.add('hidden');
  $('#appView').classList.remove('hidden');
  if (session && session.hasKey === false) {
    toast('Let op: geen API-key gevonden op de server.', 'err', 6000);
  }
  await loadProjects();
  // Diep-link: ?project=<id> opent direct dat project (bv. terug vanuit de graaf).
  const wanted = new URLSearchParams(location.search).get('project');
  if (wanted && KG.projects.some((p) => p.id === wanted)) {
    selectProject(wanted);
  } else {
    showHome();
  }
}

// ---------------------------------------------------------------------------
// Login
// ---------------------------------------------------------------------------
$('#loginForm').addEventListener('submit', async (e) => {
  e.preventDefault();
  const btn = e.target.querySelector('button');
  const err = $('#loginError');
  err.textContent = '';
  btn.disabled = true;
  try {
    const r = await api('login.php', { method: 'POST', json: { password: $('#passwordInput').value } });
    KG.csrf = r.csrf;
    await enterApp();
  } catch (ex) {
    err.textContent = ex.message;
  } finally {
    btn.disabled = false;
  }
});

$('#logoutBtn').addEventListener('click', async () => {
  await api('logout.php', { method: 'POST' }).catch(() => {});
  location.reload();
});

// ---------------------------------------------------------------------------
// Projecten
// ---------------------------------------------------------------------------
async function loadProjects() {
  const r = await api('projects.php');
  KG.projects = r.projects || [];
  const sel = $('#projectSelect');
  sel.innerHTML = '';
  KG.projects.forEach((p) => {
    const o = document.createElement('option');
    o.value = p.id;
    o.textContent = p.name + ' (' + (p.concepts || 0) + ')';
    sel.appendChild(o);
  });
  const opt = document.createElement('option');
  opt.value = '__new__';
  opt.textContent = '+ Nieuw project…';
  sel.appendChild(opt);

  // Behoud de huidige selectie na een achtergrond-refresh.
  if (KG.currentProject && KG.projects.some((p) => p.id === KG.currentProject)) {
    sel.value = KG.currentProject;
  }
  renderProjectGrid();
}

function hideProjectViews() {
  ['#projectsHome', '#captureCard', '#conceptsCard', '#backBtn', '#noProject'].forEach((s) => $(s).classList.add('hidden'));
}

// Projectoverzicht (de "hoofdpagina")
function showHome() {
  KG.currentProject = null;
  localStorage.removeItem('kg_project');
  hideProjectViews();
  if (KG.projects.length === 0) {
    $('#noProject').classList.remove('hidden');
    $('#projectSelect').classList.add('hidden');
  } else {
    renderProjectGrid();
    $('#projectsHome').classList.remove('hidden');
    $('#projectSelect').classList.add('hidden');
  }
}

function renderProjectGrid() {
  const grid = $('#projectGrid');
  if (!grid) return;
  grid.innerHTML = '';
  KG.projects.forEach((p) => {
    const tile = document.createElement('div');
    tile.className = 'project-tile';
    const n = p.concepts || 0;
    tile.innerHTML =
      '<h3>' + esc(p.name) + '</h3>' +
      '<div class="pt-desc">' + esc(p.description || '') + '</div>' +
      '<div class="pt-meta"><span class="pt-count">' + n + '</span> concept' + (n === 1 ? '' : 'en') + '</div>';
    tile.onclick = () => selectProject(p.id);
    grid.appendChild(tile);
  });
}

$('#homeBtn').addEventListener('click', showHome);
$$('[data-action="go-home"]').forEach((b) => b.addEventListener('click', showHome));

$('#projectSelect').addEventListener('change', (e) => {
  if (e.target.value === '__new__') { openProjectModal(); e.target.value = KG.currentProject || ''; return; }
  selectProject(e.target.value);
});

async function selectProject(id) {
  const p = KG.projects.find((x) => x.id === id);
  if (!p) return;
  KG.currentProject = id;
  localStorage.setItem('kg_project', id);
  hideProjectViews();
  $('#captureCard').classList.remove('hidden');
  $('#conceptsCard').classList.remove('hidden');
  $('#backBtn').classList.remove('hidden');
  $('#projectSelect').classList.remove('hidden');
  $('#projectSelect').value = id;
  $('#projectHeading').textContent = p.name;
  $('#projectDesc').textContent = p.description || '';
  $('#exportLink').href = 'api/export.php?project=' + encodeURIComponent(id);
  $('#graphLink').href = 'graph.php?project=' + encodeURIComponent(id);
  clearPending();
  await loadConcepts();
}

// Nieuw project
function openProjectModal() { $('#projectModal').classList.remove('hidden'); setTimeout(() => $('#projectName').focus(), 80); }
$$('[data-action="new-project"]').forEach((b) => b.addEventListener('click', openProjectModal));
$$('[data-action="close-project-modal"]').forEach((b) => b.addEventListener('click', () => $('#projectModal').classList.add('hidden')));

$('#projectForm').addEventListener('submit', async (e) => {
  e.preventDefault();
  const name = $('#projectName').value.trim();
  if (!name) return;
  const btn = e.target.querySelector('button');
  btn.disabled = true;
  try {
    const r = await api('projects.php', { method: 'POST', json: { name, description: $('#projectDescription').value.trim() } });
    $('#projectModal').classList.add('hidden');
    $('#projectForm').reset();
    await loadProjects();
    await selectProject(r.project.id);
    toast('Project aangemaakt', 'ok');
  } catch (ex) {
    toast(ex.message, 'err');
  } finally {
    btn.disabled = false;
  }
});

// ---------------------------------------------------------------------------
// Bestanden kiezen
// ---------------------------------------------------------------------------
$('#photoInput').addEventListener('change', (e) => addFiles(e.target.files, e.target));
$('#docInput').addEventListener('change', (e) => addFiles(e.target.files, e.target));

function addFiles(fileList, inputEl) {
  Array.from(fileList).forEach((f) => KG.pendingFiles.push(f));
  if (inputEl) inputEl.value = '';
  renderFileList();
}

function renderFileList() {
  const wrap = $('#fileList');
  wrap.innerHTML = '';
  KG.pendingFiles.forEach((f, i) => {
    const chip = document.createElement('div');
    chip.className = 'file-chip';
    const isImg = f.type.startsWith('image/');
    if (isImg) {
      const img = document.createElement('img');
      img.src = URL.createObjectURL(f);
      chip.appendChild(img);
    } else {
      const ic = document.createElement('span');
      ic.textContent = '📄';
      chip.appendChild(ic);
    }
    const name = document.createElement('span');
    name.className = 'file-name';
    name.textContent = f.name + ' · ' + Math.round(f.size / 1024) + ' kB';
    chip.appendChild(name);
    const x = document.createElement('span');
    x.className = 'file-x';
    x.textContent = '✕';
    x.onclick = () => { KG.pendingFiles.splice(i, 1); renderFileList(); };
    chip.appendChild(x);
    wrap.appendChild(chip);
  });
}

function clearPending() {
  KG.pendingFiles = [];
  renderFileList();
  $('#noteInput').value = '';
  $('#urlsInput').value = '';
  $('#contextInput').value = '';
  $('#researchInput').checked = false;
  $('#captureStatus').textContent = '';
  $('#captureStatus').className = 'capture-status';
}

// ---------------------------------------------------------------------------
// Vastleggen — non-blocking: verwerking draait op de achtergrond zodat je
// meteen kunt doorgaan met de volgende foto/notitie.
// ---------------------------------------------------------------------------
$('#captureBtn').addEventListener('click', capture);
let jobSeq = 0;

function capture() {
  const note = $('#noteInput').value.trim();
  const urls = $('#urlsInput').value.trim();
  if (!note && !urls && KG.pendingFiles.length === 0) {
    toast('Voeg tekst, een foto, een document of een link toe.', 'err');
    return;
  }
  const fd = new FormData();
  fd.append('project', KG.currentProject);
  fd.append('text', note);
  fd.append('urls', urls);
  fd.append('context', $('#contextInput').value.trim());
  fd.append('research', $('#researchInput').checked ? '1' : '0');
  KG.pendingFiles.forEach((f) => fd.append('files[]', f, f.name));

  const label = note ? note.slice(0, 42) : (urls ? urls.split('\n')[0].slice(0, 42) : (KG.pendingFiles.length + ' bijlage' + (KG.pendingFiles.length === 1 ? '' : 'n')));
  const job = { id: ++jobSeq, form: fd, label, projectId: KG.currentProject, status: 'busy' };

  clearPending();             // formulier meteen leeg voor de volgende vastlegging
  KG.queue.push(job);
  renderQueue();
  runJob(job);
}

function runJob(job) {
  job.status = 'busy';
  renderQueue();
  api('capture.php', { method: 'POST', form: job.form })
    .then(async (r) => {
      KG.queue = KG.queue.filter((j) => j.id !== job.id);
      renderQueue();
      const n = (r.created || []).length;
      toast('✓ ' + n + ' concept' + (n === 1 ? '' : 'en') + ' · ' + job.label, 'ok');
      await loadProjects();                 // tellers in overzicht/dropdown bijwerken
      if (KG.currentProject === job.projectId) {
        $('#projectSelect').value = KG.currentProject;
        await loadConcepts();
      }
    })
    .catch((ex) => {
      job.status = 'error';
      job.error = ex.message;
      renderQueue();
      toast('✗ Mislukt: ' + ex.message, 'err', 5000);
    });
}

function retryJob(id) {
  const job = KG.queue.find((j) => j.id === id);
  if (!job) return;
  runJob(job);
}

function dropJob(id) {
  KG.queue = KG.queue.filter((j) => j.id !== id);
  renderQueue();
}

function renderQueue() {
  const wrap = $('#queue');
  if (!wrap) return;
  wrap.innerHTML = '';
  KG.queue.forEach((job) => {
    const el = document.createElement('div');
    el.className = 'queue-item ' + job.status;
    if (job.status === 'busy') {
      el.innerHTML = '<span class="spin"></span><span class="q-label">' + esc(job.label) + '</span><span class="q-note">verwerken…</span>';
    } else {
      el.innerHTML = '<span class="q-warn">⚠️</span><span class="q-label">' + esc(job.label) + '</span>' +
        '<button class="q-btn q-retry">Opnieuw</button><button class="q-btn q-drop">✕</button>';
      el.querySelector('.q-retry').onclick = () => retryJob(job.id);
      el.querySelector('.q-drop').onclick = () => dropJob(job.id);
    }
    wrap.appendChild(el);
  });
}

// ---------------------------------------------------------------------------
// Concepten
// ---------------------------------------------------------------------------
async function loadConcepts() {
  const r = await api('concepts.php?project=' + encodeURIComponent(KG.currentProject));
  KG.concepts = r.concepts || [];
  $('#conceptCount').textContent = KG.concepts.length;
  renderConcepts();
}

$('#conceptSearch').addEventListener('input', renderConcepts);

function renderConcepts() {
  const q = $('#conceptSearch').value.toLowerCase().trim();
  const list = $('#conceptList');
  list.innerHTML = '';
  const items = KG.concepts.filter((c) => {
    if (!q) return true;
    return (c.title + ' ' + c.description + ' ' + c.domain + ' ' + (c.tags || []).join(' ')).toLowerCase().includes(q);
  });
  if (items.length === 0) {
    list.innerHTML = '<div class="empty">' + (KG.concepts.length === 0 ? 'Nog geen kennis verzameld. Leg je eerste notitie of foto vast.' : 'Niets gevonden.') + '</div>';
    return;
  }
  items.forEach((c) => {
    const el = document.createElement('div');
    el.className = 'concept-item';
    el.innerHTML =
      '<div class="ci-top"><span class="ci-domain">' + esc(c.domain) + '</span>' +
      '<span class="ci-type">' + esc(c.type || '') + '</span></div>' +
      '<h3>' + esc(c.title) + '</h3>' +
      (c.description ? '<p>' + esc(c.description) + '</p>' : '');
    el.onclick = () => openConcept(c);
    list.appendChild(el);
  });
}

async function openConcept(c) {
  $('#modalBody').innerHTML = '<div class="empty"><span class="spin"></span> Laden…</div>';
  $('#modal').classList.remove('hidden');
  try {
    const r = await api('concepts.php?project=' + encodeURIComponent(KG.currentProject) + '&path=' + encodeURIComponent(c.path));
    const { body, meta } = parseFrontmatter(r.markdown);
    let html = '';
    const pills = [];
    if (meta.type) pills.push(meta.type);
    if (meta.domain) pills.push(meta.domain);
    if (meta.level) pills.push(meta.level);
    if (pills.length) html += '<div class="meta-row">' + pills.map((p) => '<span class="meta-pill">' + esc(p) + '</span>').join('') + '</div>';
    html += renderMarkdown(body);
    $('#modalBody').innerHTML = html;
  } catch (ex) {
    $('#modalBody').innerHTML = '<div class="empty">' + esc(ex.message) + '</div>';
  }
}

$$('[data-action="close-modal"]').forEach((b) => b.addEventListener('click', () => $('#modal').classList.add('hidden')));
$('#modal').addEventListener('click', (e) => { if (e.target.id === 'modal') $('#modal').classList.add('hidden'); });
$('#projectModal').addEventListener('click', (e) => { if (e.target.id === 'projectModal') $('#projectModal').classList.add('hidden'); });

// ---------------------------------------------------------------------------
// Personenlijst genereren
// ---------------------------------------------------------------------------
$('#peopleBtn').addEventListener('click', () => generatePeople(false));

async function generatePeople(research, force) {
  $('#modalBody').innerHTML = '<div class="empty"><span class="spin"></span> ' +
    (research ? 'Profiel-links opzoeken (LinkedIn e.d.)…' : 'Personen verzamelen…') +
    '<br><span class="muted">' + (research ? 'Claude zoekt online — dit duurt wat langer.' : 'Alleen nieuw materiaal wordt opnieuw gescand.') + '</span></div>';
  $('#modal').classList.remove('hidden');
  try {
    const fd = new FormData();
    fd.append('project', KG.currentProject);
    if (research) fd.append('research', '1');
    if (force) fd.append('force', '1');
    const r = await api('people.php', { method: 'POST', form: fd, timeout: (research || force) ? 290000 : 180000 });
    renderPeople(r.people || [], { researched: !!r.researched, cached: !!r.cached, generated: r.generated });
  } catch (ex) {
    $('#modalBody').innerHTML = '<div class="empty">✗ ' + esc(ex.message) + '</div>';
  }
}

function renderPeople(people, meta) {
  meta = meta || {};
  if (!people.length) {
    $('#modalBody').innerHTML = '<div class="empty">Geen personen gevonden in de bronnen.</div>';
    return;
  }
  let html = '<div class="people-head"><h1 style="margin:0">👥 Personen <span class="meta-pill">' + people.length + '</span></h1><div class="people-actions">';
  if (!meta.researched) html += '<button class="btn btn-soft" id="peopleResearchBtn">🔎 Profiel-links</button>';
  html += '<button class="btn btn-ghost" id="peopleRescanBtn">↻ Opnieuw scannen</button></div></div>';
  html += '<div class="people-note muted">' + (meta.cached ? 'Uit cache' + (meta.generated ? ' · bijgewerkt ' + fmtDate(meta.generated) : '') + ' — alleen nieuw materiaal wordt opnieuw verwerkt.' : 'Zojuist bijgewerkt.') + '</div>';
  people.forEach((p) => {
    html += '<div class="person"><h3>' + esc(p.name) + '</h3>';
    if (p.role) html += '<div class="person-role">' + esc(p.role) + '</div>';
    if (p.description) html += '<p>' + esc(p.description) + '</p>';
    if (p.links && p.links.length) {
      html += '<div class="person-links">';
      p.links.forEach((l) => { html += '<a class="link-pill" href="' + esc(l.url) + '" target="_blank" rel="noopener">' + esc(l.label) + ' ↗</a>'; });
      html += '</div>';
    }
    if (p.sources && p.sources.length) {
      html += '<div class="person-src">';
      p.sources.forEach((s) => { html += '<a class="src-pill" data-path="' + esc(s.path) + '">' + esc(s.title) + '</a>'; });
      html += '</div>';
    }
    html += '</div>';
  });
  $('#modalBody').innerHTML = html;
  const rb = $('#peopleResearchBtn');
  if (rb) rb.onclick = () => generatePeople(true, false);
  const rs = $('#peopleRescanBtn');
  if (rs) rs.onclick = () => generatePeople(meta.researched, true);
  $$('#modalBody .src-pill').forEach((a) => {
    a.onclick = () => { const c = KG.concepts.find((x) => x.path === a.dataset.path); if (c) openConcept(c); };
  });
}

function fmtDate(iso) {
  try { return new Date(iso).toLocaleString('nl-NL', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }); }
  catch (e) { return ''; }
}

// ---------------------------------------------------------------------------
// Helpers: frontmatter + mini-markdown
// ---------------------------------------------------------------------------
function parseFrontmatter(md) {
  const meta = {};
  let body = md;
  const m = md.match(/^---\n([\s\S]*?)\n---\n?/);
  if (m) {
    body = md.slice(m[0].length);
    m[1].split('\n').forEach((line) => {
      const mm = line.match(/^(\w+):\s*(.*)$/);
      if (mm) meta[mm[1]] = mm[2].replace(/^["']|["']$/g, '');
    });
  }
  return { meta, body };
}

function esc(s) {
  return String(s == null ? '' : s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

function renderMarkdown(md) {
  const lines = md.split('\n');
  let html = '';
  let inList = false, inCode = false;
  const closeList = () => { if (inList) { html += '</ul>'; inList = false; } };
  for (let raw of lines) {
    if (raw.trim().startsWith('```')) {
      if (inCode) { html += '</pre>'; inCode = false; }
      else { closeList(); html += '<pre>'; inCode = true; }
      continue;
    }
    if (inCode) { html += esc(raw) + '\n'; continue; }
    const line = raw.replace(/\s+$/, '');
    // Afbeelding op eigen regel: ![alt](src)
    const imgM = line.match(/^!\[([^\]]*)\]\(([^)]+)\)\s*$/);
    if (imgM) { closeList(); html += '<img class="concept-img" alt="' + esc(imgM[1]) + '" src="' + esc(mediaUrl(imgM[2])) + '">'; continue; }
    if (/^> /.test(line)) { closeList(); html += '<blockquote>' + inline(line.slice(2)) + '</blockquote>'; continue; }
    const hM = line.match(/^(#{1,6})\s+(.*)$/);
    if (hM) { closeList(); const lvl = hM[1].length; html += '<h' + lvl + '>' + inline(hM[2]) + '</h' + lvl + '>'; continue; }
    if (/^\s*[-*]\s+/.test(line)) {
      if (!inList) { html += '<ul>'; inList = true; }
      html += '<li>' + inline(line.replace(/^\s*[-*]\s+/, '')) + '</li>';
      continue;
    }
    closeList();
    if (line.trim() === '') continue;
    html += '<p>' + inline(line) + '</p>';
  }
  closeList();
  if (inCode) html += '</pre>';
  return html;
}

function inline(s) {
  let out = esc(s);
  // Externe links openen in nieuw tabblad; interne OKF-links (.md) niet navigeren.
  out = out.replace(/\[([^\]]+)\]\(([^)]+)\)/g, (m, t, h) => {
    // Lokale video's (mp4/webm) uit de OKF-bundel als speler tonen.
    if (/\.(mp4|webm)$/i.test(h) && !/^https?:\/\//i.test(h)) {
      return '<video controls preload="metadata" src="' + esc(mediaUrl(h)) +
        '" style="max-width:100%;border-radius:8px;display:block;margin:10px 0;background:#000"></video>';
    }
    if (/^https?:\/\//i.test(h)) return '<a href="' + esc(h) + '" target="_blank" rel="noopener">' + t + '</a>';
    // Interne .md-conceptlinks: niet navigeren (kruisverwijzing).
    if (/\.md$/i.test(h)) return '<a href="' + esc(h) + '" onclick="return false">' + t + '</a>';
    // Overige interne links = bestand uit de OKF-bundel (pdf/afbeelding/doc):
    // open geauthenticeerd via media.php in een nieuw tabblad.
    return '<a href="' + esc(mediaUrl(h)) + '" target="_blank" rel="noopener">' + t + ' ↗</a>';
  });
  out = out.replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>');
  out = out.replace(/`([^`]+)`/g, '<code>$1</code>');
  return out;
}

// Herschrijf media-paden uit de OKF-bundel naar het geauthenticeerde endpoint.
function mediaUrl(src) {
  if (/^https?:\/\//i.test(src)) return src;
  const path = src.replace(/^\//, ''); // bv. "_media/foto.jpg"
  return 'api/media.php?project=' + encodeURIComponent(KG.currentProject) + '&path=' + encodeURIComponent(path);
}

// ---------------------------------------------------------------------------
// Toast
// ---------------------------------------------------------------------------
let toastTimer = null;
function toast(msg, kind = '', ms = 3000) {
  const t = $('#toast');
  t.textContent = msg;
  t.className = 'toast ' + kind;
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => t.classList.add('hidden'), ms);
}

boot();
