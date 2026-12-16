{
const $ = s => document.querySelector(s);
const esc = v => String(v ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const CAT = {seo: 'SEO (on-page)', geo: 'GEO (AI-zichtbaarheid)', sec: 'Beveiliging'};
const ST = {good: 'In orde', warn: 'Kan beter', bad: 'Actie nodig', info: 'Info'};
const LHN = {performance: 'Prestaties', accessibility: 'Toegankelijkheid', 'best-practices': 'Best practices', seo: 'SEO'};
const cls = n => n == null ? 'info' : n >= 90 ? 'good' : n >= 50 ? 'warn' : 'bad';
const clsAudit = s => s >= 0.9 ? 'good' : s >= 0.5 ? 'warn' : 'bad';
const SHARED = document.getElementById('shared');
const svg = p => `<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${p}</svg>`;
const ICON = {eye: svg('<path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/>'), refresh: svg('<path d="M21 12a9 9 0 1 1-2.6-6.4"/><path d="M21 3v6h-6"/>')};
let rep = null, list = [];
const running = new Set();

const CSRF = document.querySelector('meta[name=csrf]')?.content || '';
const api = async (q) => {
  const r = await fetch('api.php?' + new URLSearchParams(q), {headers: {'X-CSRF': CSRF}});
  const j = await r.json().catch(() => ({error: 'Ongeldig antwoord van server (HTTP ' + r.status + ')'}));
  if (!r.ok || j.error) throw new Error(j.error || 'Fout ' + r.status);
  return j;
};

// Markdown-achtige links en `code` uit Lighthouse-teksten, na escapen
const md = s => esc(s).replace(/\[([^\]]+)\]\((https?:[^)\s]+)\)/g, '<a href="$2" target="_blank" rel="noopener">$1</a>').replace(/`([^`]+)`/g, '<code>$1</code>');

const advice = steps => {
  steps = (steps || []).filter(Boolean);
  if (!steps.length) return '';
  return '<ol>' + steps.map(s => {
    const [first, ...rest] = s.split('\n');
    return '<li>' + md(first) + (rest.length ? '<div class="code"><pre>' + esc(rest.join('\n')) + '</pre><button type="button" class="ghost cp">Kopieer</button></div>' : '') + '</li>';
  }).join('') + '</ol>';
};

const details = d => {
  if (!d || (Array.isArray(d) && !d.length)) return '';
  if (typeof d === 'string') return '<div class="det"><pre>' + esc(d) + '</pre></div>';
  return '<div class="det"><ul>' + d.slice(0, 40).map(x => '<li>' + esc(typeof x === 'string' ? x : 'H' + x.l + ': ' + x.t) + '</li>').join('') + '</ul></div>';
};

const itemHtml = (it, prio = 0) => `<details class="item ${it.status}" ${prio ? '' : `id="i-${it.cat}-${esc(it.id)}"`} ${it.status === 'bad' && !prio ? 'open' : ''}>
  <summary><span class="dot" title="${ST[it.status]}"></span><span class="t">${prio ? prio + '. ' : ''}${esc(it.title)} <span class="tag">${prio ? CAT[it.cat] : ST[it.status]}</span>${prio ? ' <span class="tag">Stappenplan: klik hier</span>' : ''}</span><span class="v">${esc(it.value)}</span></summary>
  <div class="body">${advice(it.advice) || (it.status === 'good' ? '<p class="muted">Niets te doen.</p>' : '')}${details(it.details)}</div>
</details>`;

const prev = () => list.filter(r => rep && r.host === rep.meta.host && r.id !== rep.id && r.date < rep.meta.scanned_at)[0];
const delta = (now, before) => {
  if (now == null || before == null || now === before) return '';
  const d = now - before;
  return `<span class="delta ${d > 0 ? 'good' : 'bad'}" style="color:var(--c)">${d > 0 ? '+' : ''}${d}</span>`;
};

function lhCard(strategy) {
  const p = rep.psi?.[strategy];
  const name = strategy === 'mobile' ? 'Mobiel' : 'Desktop';
  if (running.has(strategy)) return `<div class="lhcard"><h3>${name}</h3><p class="muted"><span class="spin" style="display:inline-block;vertical-align:middle"></span> Lighthouse draait via Google PageSpeed (30 tot 60 seconden)…</p></div>`;
  if (!p) return `<div class="lhcard"><h3>${name}</h3><p class="muted">Nog niet uitgevoerd.</p>${SHARED ? '' : `<button class="ghost" data-retry="${strategy}">Lighthouse uitvoeren</button>`}</div>`;
  if (!p.ok) return `<div class="lhcard"><h3>${name}</h3><div class="err"><b>Lighthouse mislukt:</b> ${esc(p.error)}${p.hint ? '<p>' + esc(p.hint) + ' <a href="#sleutel">Instructie</a></p>' : ''}${SHARED ? '' : `<p><button class="ghost" data-retry="${strategy}">Opnieuw proberen</button></p>`}</div></div>`;
  const sc = Object.entries(LHN).map(([k, l]) => `<div class="${cls(p.scores[k])}"><b>${p.scores[k] ?? '–'}</b><span>${l}</span></div>`).join('');
  const lab = Object.entries(p.lab || {}).filter(([, v]) => v).map(([k, v]) => `<div class="${v.score == null ? 'info' : clsAudit(v.score)}"><span class="muted">${k}</span><b>${esc(v.value)}</b></div>`).join('');
  const fc = {FAST: 'good', AVERAGE: 'warn', SLOW: 'bad'};
  const field = p.field ? Object.entries(p.field).filter(([k]) => k !== '_overall').map(([k, v]) => `<div class="${fc[v.category] || 'info'}"><span class="muted">${k}</span><b>${esc(v.value)}</b></div>`).join('') : '';
  const issues = (p.issues || []).slice(0, 25).map(i => `<details class="item ${clsAudit(i.score)}">
    <summary><span class="dot"></span><span class="t">${esc(i.title)} <span class="tag">${LHN[i.cat] || i.cat}</span></span><span class="v">${esc(i.display || '')}</span></summary>
    <div class="body"><p>${md(i.description)}</p>${i.advice && i.advice.length ? '<p class="lead">Zo los je het op:</p>' + advice(i.advice) : ''}${i.items && i.items.length ? '<p class="lead">Gevonden op deze pagina:</p>' : ''}${details(i.items)}</div></details>`).join('');
  return `<div class="lhcard"><h3>${name} <a class="tag" href="${esc(p.report_url)}" target="_blank" rel="noopener">volledig rapport bij Google</a></h3>
    <div class="lhs">${sc}</div>
    <h3>Labmeting</h3><div class="metrics">${lab}</div>
    ${field ? `<h3>Echte bezoekers (Chrome-gebruikersdata, 28 dagen)</h3><div class="metrics">${field}</div>` : '<p class="muted">Geen gegevens van echte bezoekers: de site heeft te weinig Chrome-verkeer voor Google’s CrUX-rapport.</p>'}
    <h3>Verbeterpunten (${(p.issues || []).length})</h3>${issues || '<p class="muted">Geen verbeterpunten.</p>'}</div>`;
}

function priorities() {
  const w = {bad: 2, warn: 1};
  const top = rep.items.filter(i => i.status === 'bad' || (i.status === 'warn' && i.weight >= 1))
    .sort((a, b) => (w[b.status] * b.weight) - (w[a.status] * a.weight)).slice(0, 10);
  const lhm = rep.psi?.mobile;
  const extra = lhm?.ok && lhm.scores.performance < 50 ? `<li><b>Mobiele snelheid is laag (${lhm.scores.performance}/100).</b> <span class="tag">Lighthouse</span><br><span class="muted">Begin met de bovenste verbeterpunten in het <a href="#lighthouse">Lighthouse-blok</a>; klik op een punt voor uitleg.</span></li>` : '';
  if (!top.length && !extra) return '<p class="muted">Geen urgente punten gevonden.</p>';
  return (extra ? '<div class="prio"><ol>' + extra + '</ol></div>' : '') + '<p class="muted">Klik op een punt voor het stappenplan: waar je het aanpast en wat er moet komen te staan.</p>' + top.map((i, n) => itemHtml(i, n + 1)).join('');
}

function section(cat) {
  const groups = {};
  rep.items.filter(i => i.cat === cat).forEach(i => (groups[i.group] ??= []).push(i));
  const order = {bad: 0, warn: 1, good: 2, info: 3};
  return '<div class="cat">' + Object.entries(groups).map(([g, items]) => `<div class="grp"><h3>${esc(g)}</h3>` + items.sort((a, b) => order[a.status] - order[b.status]).map(i => itemHtml(i)).join('') + '</div>').join('')
    + '<p class="allok">Geen issues in dit onderdeel: alle controles zijn in orde.</p></div>';
}

function render() {
  const m = rep.meta, s = rep.scores, p = prev();
  const lm = rep.psi?.mobile?.ok ? rep.psi.mobile.scores.performance : null;
  const ld = rep.psi?.desktop?.ok ? rep.psi.desktop.scores.performance : null;
  const tile = (label, n, sub, href, before) => `<a class="score ${cls(n)}" href="${href}"><div class="n">${n ?? (href === '#lighthouse' && running.size ? '…' : '–')}${delta(n, before)}</div><div class="l">${label}</div><div class="s">${n == null && href === '#lighthouse' && !running.size ? 'Nog niet uitgevoerd' : sub}</div><div class="bar"><i style="width:${n ?? 0}%"></i></div></a>`;
  const counts = c => { const r = {bad: 0, warn: 0}; rep.items.filter(i => i.cat === c).forEach(i => r[i.status] = (r[i.status] || 0) + 1); return `${r.bad} actie nodig, ${r.warn} kan beter`; };
  const d = new Date(m.scanned_at);
  $('#report').innerHTML = `
    <div class="rhead"><div>${rep.group && !SHARED ? `<p class="crumb"><a href="?page=overzicht">Overzicht</a> › <a href="?page=groep&id=${rep.group.id}">${esc(rep.group.title)}</a></p>` : ''}<h2>${esc(rep.group?.title || m.host)}</h2>
      ${rep.group && rep.group.title !== m.host ? `<p class="muted host">${esc(m.host)}</p>` : ''}
      <div class="facts"><span>${d.toLocaleString('nl-NL', {dateStyle: 'long', timeStyle: 'short'})}</span><span>Status ${esc(m.status)}</span>${m.cms ? `<span>${esc(m.cms)}</span>` : ''}<span>Reactietijd ${Math.round(m.ttfb * 1000)} ms</span>${m.words != null ? `<span>${m.words} woorden</span>` : ''}${p ? `<span>Vergeleken met ${new Date(p.date).toLocaleDateString('nl-NL')}</span>` : ''}</div></div>
      <div class="actions">${SHARED ? '' : '<button class="ghost" id="share">Delen / mailen</button>'}<button class="ghost" id="copy">Kopieer als tekst</button><button class="ghost" id="print">Print / PDF</button>${SHARED ? '' : '<button id="rescan">Opnieuw controleren</button>'}</div></div>
    <div id="sharebox" class="card" hidden></div>
    ${m.error ? `<div class="err">${esc(m.error)}</div>` : ''}
    <div class="scores">
      ${tile('SEO on-page', s.seo, counts('seo'), '#seo', p?.scores?.seo)}
      ${tile('Lighthouse mobiel', lm, 'Prestaties (PageSpeed)', '#lighthouse', p?.lh?.mobile)}
      ${tile('Lighthouse desktop', ld, 'Prestaties (PageSpeed)', '#lighthouse', p?.lh?.desktop)}
      ${tile('GEO', s.geo, counts('geo'), '#geo', p?.scores?.geo)}
      ${tile('Beveiliging', s.sec, counts('sec'), '#sec', p?.scores?.sec)}
    </div>
    <nav class="nav" aria-label="Onderdelen van het rapport"><div class="links"><a href="#prio">Eerst aanpakken</a><a href="#grafieken">Grafieken</a><a href="#seo">SEO</a><a href="#lighthouse">Lighthouse</a><a href="#geo">GEO</a><a href="#sec">Beveiliging</a></div>
      <label class="switch"><input type="checkbox" id="onlyIssues"${onlyIssues() ? ' checked' : ''}><span class="knob" aria-hidden="true"></span><span class="lbl">Alleen issues</span></label></nav>
    <h2 id="prio">Eerst aanpakken</h2>${priorities()}
    ${window.STViz ? '<h2 id="grafieken">Grafieken</h2>' + STViz.report(rep, list) : ''}
    <h2 id="seo">SEO on-page</h2><p class="muted">Controles in de stijl van een Seobility-audit, op de homepage en een steekproef van interne links.</p>${section('seo')}
    <h2 id="lighthouse">Lighthouse (Google PageSpeed)</h2><div class="lh">${lhCard('mobile')}${lhCard('desktop')}</div>
    <h2 id="geo">GEO: zichtbaarheid in AI-antwoorden</h2><p class="muted">Kunnen ChatGPT, Claude, Perplexity, Copilot en Google AI je site lezen, begrijpen en citeren?</p>${section('geo')}
    <h2 id="sec">Beveiliging</h2><p class="muted">Passieve controle van buitenaf: geen aanvallen, alleen wat iedere bezoeker kan zien.</p>${section('sec')}`;
  $('#report').hidden = false;
  document.body.classList.add('viewing');
  document.body.classList.toggle('issues-only', onlyIssues());
  $('#onlyIssues').onchange = e => { try { localStorage.setItem('st_only_issues', e.target.checked ? '1' : '0'); } catch (x) { /* */ } document.body.classList.toggle('issues-only', e.target.checked); };
  spy();
  $('#copy').onclick = copyText;
  $('#print').onclick = () => { document.querySelectorAll('#report details').forEach(x => x.open = true); window.print(); };
  if (SHARED) return;
  $('#share').onclick = toggleShare;
  $('#rescan').onclick = () => { window.scrollTo({top: 0, behavior: 'smooth'}); scan(m.input, rep.group?.id); };
  document.querySelectorAll('[data-retry]').forEach(b => b.onclick = () => runPsi(b.dataset.retry));
}

function onlyIssues() { try { return localStorage.getItem('st_only_issues') === '1'; } catch (e) { return false; } }

// markeer in het rapportmenu welk onderdeel in beeld is, en zet de hoogte van de vaste balk in een CSS-variabele
function spy() {
  const menu = document.querySelector('.menu');
  const setH = () => document.documentElement.style.setProperty('--menu-h', (menu ? menu.offsetHeight : 0) + 'px');
  setH(); window.addEventListener('resize', setH);
  const links = [...document.querySelectorAll('.nav .links a')];
  const secs = links.map(a => document.querySelector(a.getAttribute('href'))).filter(Boolean);
  if (!('IntersectionObserver' in window) || !secs.length) return;
  const vis = new Map();
  const io = new IntersectionObserver(es => {
    es.forEach(e => vis.set(e.target.id, e.boundingClientRect.top));
    let cur = secs[0].id;
    secs.forEach(sct => { if (sct.getBoundingClientRect().top < 160) cur = sct.id; });
    links.forEach(a => a.toggleAttribute('aria-current', a.getAttribute('href') === '#' + cur));
    const act = links.find(a => a.hasAttribute('aria-current'));
    if (act) act.scrollIntoView({block: 'nearest', inline: 'nearest'});
  }, {rootMargin: '-120px 0px -60% 0px', threshold: [0, 1]});
  secs.forEach(sct => io.observe(sct));
}

function topIssues(n = 5) {
  const w = {bad: 2, warn: 1};
  return rep.items.filter(i => i.status === 'bad' || (i.status === 'warn' && i.weight >= 1))
    .sort((a, b) => (w[b.status] * b.weight) - (w[a.status] * a.weight)).slice(0, n);
}

function mailText(url) {
  const m = rep.meta, s = rep.scores, name = rep.group?.title || m.host;
  const lm = rep.psi?.mobile?.ok ? rep.psi.mobile.scores.performance : null;
  const ld = rep.psi?.desktop?.ok ? rep.psi.desktop.scores.performance : null;
  const date = new Date(m.scanned_at).toLocaleDateString('nl-NL', {dateStyle: 'long'});
  const issues = topIssues().map((i, n) => `${n + 1}. ${i.title}: ${i.value}`).join('\n');
  const subject = `Websitecheck ${name} (${date})`;
  const body = `Hallo,

Hierbij de resultaten van de websitecheck van ${name} (${m.host}), uitgevoerd op ${date}.

Scores (0-100):
- SEO: ${s.seo ?? '-'}
- GEO (zichtbaarheid in AI-antwoorden): ${s.geo ?? '-'}
- Beveiliging: ${s.sec ?? '-'}` + (lm != null || ld != null ? `
- Snelheid (Google Lighthouse): mobiel ${lm ?? '-'}, desktop ${ld ?? '-'}` : '') + `

${issues ? 'Belangrijkste verbeterpunten:\n' + issues + '\n\n' : ''}In het volledige rapport staat per punt een stappenplan met waar en hoe het aangepast kan worden:
${url}

Met vriendelijke groet,
`;
  return {subject, body};
}

async function toggleShare() {
  const box = $('#sharebox');
  if (!box.hidden) { box.hidden = true; return; }
  box.hidden = false;
  box.innerHTML = '<p class="muted">Deellink maken…</p>';
  try {
    const {url} = await api({action: 'share', id: rep.id});
    const {subject, body} = mailText(url);
    const mailto = 'mailto:?subject=' + encodeURIComponent(subject) + '&body=' + encodeURIComponent(body);
    box.innerHTML = `<h3>Rapport delen</h3>
      <p class="muted">Iedereen met deze link kan dit rapport bekijken, zonder in te loggen. De link is niet te raden en je kunt hem altijd intrekken.</p>
      <div class="sharerow"><input id="shareurl" readonly value="${esc(url)}"><button type="button" class="ghost" id="sharecopy">Kopieer link</button></div>
      <div class="sharerow"><a class="btn" href="${esc(mailto)}">Mail rapport</a><button type="button" class="ghost" id="mailcopy">Kopieer mailtekst</button><button type="button" class="ghost" id="unshare">Link intrekken</button></div>
      <details class="mailpreview"><summary>Voorbeeld van de mail</summary><pre>${esc('Onderwerp: ' + subject + '\n\n' + body)}</pre></details>`;
    const flash = (b, t) => { const o = b.textContent; b.textContent = t; setTimeout(() => b.textContent = o, 1500); };
    $('#sharecopy').onclick = e => navigator.clipboard.writeText(url).then(() => flash(e.target, 'Gekopieerd'));
    $('#mailcopy').onclick = e => navigator.clipboard.writeText(subject + '\n\n' + body).then(() => flash(e.target, 'Gekopieerd'));
    $('#unshare').onclick = async () => {
      if (!confirm('Deellink intrekken? Wie de link al heeft, kan het rapport dan niet meer openen.')) return;
      await api({action: 'unshare', id: rep.id});
      box.innerHTML = '<p>De deellink is ingetrokken. Klik opnieuw op "Delen / mailen" voor een nieuwe link.</p>';
    };
  } catch (e) {
    box.innerHTML = `<div class="err">${esc(e.message)}</div>`;
  }
}

function copyText() {
  const L = [`# Websitecheck ${rep.meta.host} (${new Date(rep.meta.scanned_at).toLocaleDateString('nl-NL')})`, '',
    `Scores: SEO ${rep.scores.seo}, GEO ${rep.scores.geo}, Beveiliging ${rep.scores.sec}` +
    (rep.psi?.mobile?.ok ? `, Lighthouse mobiel ${rep.psi.mobile.scores.performance}` : '') + (rep.psi?.desktop?.ok ? `, desktop ${rep.psi.desktop.scores.performance}` : ''), ''];
  for (const c of ['seo', 'geo', 'sec']) {
    L.push(`## ${CAT[c]}`, '');
    rep.items.filter(i => i.cat === c && i.status !== 'good').forEach(i => {
      L.push(`- [${ST[i.status]}] ${i.title}: ${i.value}`);
      (i.advice || []).filter(Boolean).forEach((a, n) => L.push(`  ${n + 1}. ${a.replace(/\n/g, '\n     ')}`));
    });
    L.push('');
  }
  const mob = rep.psi?.mobile;
  if (mob?.ok) { L.push('## Lighthouse mobiel: verbeterpunten', ''); mob.issues.slice(0, 12).forEach(i => L.push(`- ${i.title}${i.display ? ' (' + i.display + ')' : ''}`)); }
  navigator.clipboard.writeText(L.join('\n')).then(() => { $('#copy').textContent = 'Gekopieerd'; setTimeout(() => $('#copy').textContent = 'Kopieer als tekst', 2000); }, () => alert('Kopiëren mislukt'));
}

function steps(list) {
  $('#steps').innerHTML = list.map(([t, st]) => `<li>${st === 'busy' ? '<span class="spin"></span>' : `<span class="dot ${st}"></span>`}${esc(t)}</li>`).join('');
}

async function runPsi(strategy) {
  running.add(strategy); render();
  try {
    const cfg = await api({action: 'psi_start', id: rep.id});
    const q = new URLSearchParams({url: cfg.url, strategy, locale: 'nl'});
    ['performance', 'accessibility', 'best-practices', 'seo'].forEach(c => q.append('category', c));
    if (cfg.key) q.set('key', cfg.key);
    const g = await fetch('https://www.googleapis.com/pagespeedonline/v5/runPagespeed?' + q);
    const j = await g.json().catch(() => ({error: {message: 'Geen geldig antwoord van Google (HTTP ' + g.status + ')'}}));
    const lr = j.lighthouseResult;
    if (lr) { delete lr.fullPageScreenshot; delete lr.i18n; delete lr.timing; ['final-screenshot', 'screenshot-thumbnails', 'network-requests', 'main-thread-tasks', 'script-treemap-data'].forEach(k => delete lr.audits?.[k]); }
    const raw = JSON.stringify(lr ? {lighthouseResult: {categories: lr.categories, audits: lr.audits, fetchTime: lr.fetchTime}, loadingExperience: j.loadingExperience} : {error: j.error || {message: 'HTTP ' + g.status}});
    const r = await fetch('api.php?' + new URLSearchParams({action: 'psi_save', id: rep.id, strategy}), {method: 'POST', headers: {'Content-Type': 'application/json', 'X-CSRF': CSRF}, body: raw});
    rep.psi[strategy] = await r.json();
  }
  catch (e) { rep.psi[strategy] = {ok: false, error: e.message}; }
  running.delete(strategy);
  await loadList(); render();
}

async function scan(url, group) {
  $('#go').disabled = true;
  $('#report').hidden = true;
  $('#progress').hidden = false;
  $('#ptitle').textContent = 'Bezig met ' + url;
  steps([['Pagina ophalen, SEO-, GEO- en beveiligingscontroles (15 tot 40 seconden)', 'busy']]);
  try {
    rep = await api(group ? {action: 'scan', url, group} : {action: 'scan', url});
    history.replaceState(null, '', '?id=' + encodeURIComponent(rep.id));
    $('#progress').hidden = true;
    await loadList();
    render();
    await Promise.all(['mobile', 'desktop'].map(runPsi));
  } catch (e) {
    steps([['Mislukt: ' + e.message, 'bad']]);
  } finally {
    $('#go').disabled = false;
  }
}

async function loadList() {
  try {
    const j = await api({action: 'list'});
    list = j.reports;
    const sc = n => `<span class="sc ${cls(n)}">${n ?? '–'}</span>`;
    $('#hist').innerHTML = list.length ? `<table class="list"><thead><tr><th>Website</th><th>SEO</th><th class="x">LH mob.</th><th class="x">LH desk.</th><th>GEO</th><th>Sec.</th><th><span class="sr">Acties</span></th></tr></thead><tbody>` +
      list.slice(0, 2).map(r => `<tr><td><a class="name" href="?id=${encodeURIComponent(r.id)}">${esc(r.group_title || r.host)}</a><span class="sub2">${new Date(r.date).toLocaleString('nl-NL', {dateStyle: 'medium', timeStyle: 'short'})}</span></td>
        <td>${sc(r.scores.seo)}</td><td class="x">${sc(r.lh.mobile)}</td><td class="x">${sc(r.lh.desktop)}</td><td>${sc(r.scores.geo)}</td><td>${sc(r.scores.sec)}</td>
        <td class="acts"><a class="ic" href="?id=${encodeURIComponent(r.id)}" title="Rapport bekijken" aria-label="Rapport bekijken">${ICON.eye}</a><button type="button" class="ic again" data-url="${esc(r.host)}" data-group="${r.group_id}" title="Opnieuw controleren" aria-label="Opnieuw controleren">${ICON.refresh}</button></td></tr>`).join('') + '</tbody></table>'
      + (list.length > 2 ? '<p><a href="?page=overzicht">Alle websites in het overzicht</a></p>' : '')
      : '<p class="muted">Nog geen rapporten.</p>';
  } catch (e) { /* lijst is niet kritisch */ }
}

document.addEventListener('click', e => {
  const a = e.target.closest('.again');
  if (a) { window.scrollTo({top: 0, behavior: 'smooth'}); scan(a.dataset.url, a.dataset.group); return; }
  const b = e.target.closest('.cp');
  if (!b) return;
  navigator.clipboard.writeText(b.previousElementSibling.textContent).then(() => { b.textContent = 'Gekopieerd'; setTimeout(() => b.textContent = 'Kopieer', 1500); });
});

if (SHARED) {
  rep = JSON.parse(SHARED.textContent); rep.psi ??= {}; render();
} else {
{
  const h = $('#history');
  if (h) try { h.open = localStorage.getItem('st_hist_open') === '1'; } catch (e) { /* geen opslag */ }
  if (h) h.addEventListener('toggle', () => { try { localStorage.setItem('st_hist_open', h.open ? '1' : '0'); } catch (e) { /* */ } });
}

$('#f').addEventListener('submit', e => { e.preventDefault(); const u = $('#u').value.trim(); if (u) scan(u); });

(async () => {
  await loadList();
  const q = new URLSearchParams(location.search);
  if (q.get('id')) {
    try { rep = await api({action: 'report', id: q.get('id')}); rep.psi ??= {}; render(); }
    catch (e) { $('#report').innerHTML = `<div class="err">${esc(e.message)}</div>`; $('#report').hidden = false; }
  } else if (q.get('url')) {
    $('#u').value = q.get('url'); scan(q.get('url'), q.get('group'));
  }
})();
}
}
