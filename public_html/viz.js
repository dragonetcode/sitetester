'use strict';
/* Diagrammen voor Sitetester: bevindingen per ernst, score per onderdeel en verloop over scans.
 * Geen externe bibliotheken: alles is HTML/SVG. Kleuren komen uit CSS-variabelen (app.css, .viz). */
window.STViz = (() => {
  const esc = v => String(v ?? '').replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
  const CATS = [['seo', 'SEO on-page'], ['geo', 'GEO'], ['sec', 'Beveiliging']];
  const STATUS = [['bad', 'Actie nodig'], ['warn', 'Kan beter'], ['good', 'In orde']];

  // ---- één gedeelde tooltip
  let tip;
  const showTip = (html, x, y) => {
    if (!tip) { tip = document.createElement('div'); tip.className = 'viz-tip'; tip.setAttribute('role', 'status'); document.body.appendChild(tip); }
    tip.innerHTML = html;
    tip.hidden = false;
    const r = tip.getBoundingClientRect();
    const left = Math.min(window.innerWidth - r.width - 8, Math.max(8, x + 14));
    const top = y - r.height - 12 < 8 ? y + 18 : y - r.height - 12;
    tip.style.left = left + 'px';
    tip.style.top = top + 'px';
  };
  const hideTip = () => { if (tip) tip.hidden = true; };
  // elementen met data-tip krijgen hover- en focus-tooltips
  const bindTips = root => {
    root.querySelectorAll('[data-tip]').forEach(el => {
      el.addEventListener('pointermove', e => showTip(el.dataset.tip, e.clientX, e.clientY));
      el.addEventListener('pointerleave', hideTip);
      el.addEventListener('focus', () => { const r = el.getBoundingClientRect(); showTip(el.dataset.tip, r.left + r.width / 2, r.top); });
      el.addEventListener('blur', hideTip);
    });
  };

  // ---- score per onderdeel: zelfde weging als de server (info telt niet mee)
  const groupScores = (items, cat) => {
    const g = {};
    items.filter(i => i.cat === cat && i.status !== 'info').forEach(i => {
      const x = g[i.group] ??= {tot: 0, got: 0, bad: 0, warn: 0};
      x.tot += i.weight;
      x.got += i.weight * ({good: 1, warn: 0.5, bad: 0}[i.status] ?? 0);
      if (i.status === 'bad') x.bad++;
      if (i.status === 'warn') x.warn++;
    });
    return Object.entries(g).filter(([, x]) => x.tot > 0)
      .map(([name, x]) => ({name, score: Math.round(x.got / x.tot * 100), bad: x.bad, warn: x.warn}))
      .sort((a, b) => a.score - b.score);
  };

  /** Hoge gesegmenteerde balk per categorie: aantal bevindingen per ernst. */
  function findings(items) {
    const rows = CATS.map(([cat, label]) => {
      const c = {bad: 0, warn: 0, good: 0};
      items.filter(i => i.cat === cat && c[i.status] != null).forEach(i => c[i.status]++);
      const tot = c.bad + c.warn + c.good;
      if (!tot) return '';
      const segs = STATUS.filter(([s]) => c[s] > 0).map(([s, name]) => {
        const pct = c[s] / tot * 100;
        // label alleen binnen het blok als het past
        return `<span class="seg ${s}" style="flex-grow:${c[s]}" tabindex="0" data-tip="<b>${c[s]}</b> ${esc(name.toLowerCase())} <span>· ${esc(label)}, ${Math.round(pct)}%</span>" aria-label="${esc(label)}: ${c[s]} ${esc(name.toLowerCase())}">${pct >= 9 ? c[s] : ''}</span>`;
      }).join('');
      return `<div class="segrow"><a class="segname" href="#${cat}">${esc(label)}</a><div class="segbar" role="img" aria-label="${esc(label)}: ${c.bad} actie nodig, ${c.warn} kan beter, ${c.good} in orde">${segs}</div></div>`;
    }).join('');
    const legend = STATUS.map(([s, name]) => `<span><i class="sw ${s}"></i>${name}</span>`).join('');
    return `<div class="viz-card"><h3>Bevindingen per onderdeel</h3><p class="viz-sub">Aantal controles per uitkomst</p>${rows}<div class="legend">${legend}</div></div>`;
  }

  /** Horizontale balken: score per onderwerp binnen elke categorie, zwakste eerst. */
  function topics(items) {
    const blocks = CATS.map(([cat, label]) => {
      const rows = groupScores(items, cat);
      if (!rows.length) return '';
      return `<h4>${esc(label)}</h4>` + rows.map(r => {
        const st = r.score >= 90 ? 'good' : r.score >= 50 ? 'warn' : 'bad';
        const note = [r.bad ? `${r.bad} actie nodig` : '', r.warn ? `${r.warn} kan beter` : ''].filter(Boolean).join(', ') || 'alles in orde';
        return `<div class="hb" tabindex="0" data-tip="<b>${r.score}</b> ${esc(r.name)} <span>· ${esc(note)}</span>"><span class="hb-l">${esc(r.name)}</span><span class="hb-t"><i class="${st}" style="width:${Math.max(r.score, 1.5)}%"></i></span><span class="hb-v">${r.score}</span></div>`;
      }).join('');
    }).join('');
    return `<div class="viz-card"><h3>Score per onderwerp</h3><p class="viz-sub">0 tot 100, zwakste onderwerp bovenaan</p>${blocks}</div>`;
  }

  /**
   * Lijngrafiek van de scores over scans (oudste links).
   * @param reports [{date, scores:{seo,geo,sec}, lh:{mobile}}] nieuwste eerst, zoals de API ze geeft
   */
  function trend(reports, opts = {}) {
    const pts = reports.slice().reverse().slice(-24);
    if (pts.length < 2) return '';
    const series = [
      ['seo', 'SEO', r => r.scores?.seo],
      ['geo', 'GEO', r => r.scores?.geo],
      ['sec', 'Beveiliging', r => r.scores?.sec],
    ];
    const vals = pts.flatMap(r => series.map(s => s[2](r)).filter(v => v != null));
    if (!vals.length) return '';
    const legend = series.map(([k, name]) => `<span><i class="lk s-${k}"></i>${name}</span>`).join('');
    const id = 'tr' + Math.random().toString(36).slice(2, 8);
    // tabelweergave: dezelfde cijfers zonder grafiek
    const table = `<details class="viz-table"><summary>Als tabel</summary><table><thead><tr><th>Datum</th>${series.map(s => `<th>${s[1]}</th>`).join('')}</tr></thead><tbody>${pts.slice().reverse().map(r => `<tr><td>${new Date(r.date).toLocaleString('nl-NL', {dateStyle: 'medium', timeStyle: 'short'})}</td>${series.map(s => `<td>${s[2](r) ?? '–'}</td>`).join('')}</tr>`).join('')}</tbody></table></details>`;
    setTimeout(() => drawTrend(id, pts, series, vals), 0);
    return `<div class="viz-card ${opts.wide ? 'wide' : ''}"><h3>Verloop over ${pts.length} scans</h3><p class="viz-sub">Score per onderdeel, oudste links</p>
      <div class="legend">${legend}</div>
      <div class="trend" id="${id}" role="img" aria-label="Verloop van de scores over ${pts.length} scans; de cijfers staan ook in de tabel eronder"></div>${table}</div>`;
  }

  /** Tekent de lijngrafiek op de echte breedte van de kaart (tekst blijft dus altijd even groot). */
  function drawTrend(id, pts, series, vals) {
    const box = document.getElementById(id);
    if (!box) return;
    const lo = Math.max(0, Math.min(80, Math.floor((Math.min(...vals) - 5) / 10) * 10));
    const draw = () => {
      const W = Math.max(260, box.clientWidth), H = W < 500 ? 180 : 220, L = 34, R = 14, T = 10, B = 28;
      const x = i => L + i / (pts.length - 1) * (W - L - R);
      const y = v => T + (100 - v) / (100 - lo) * (H - T - B);
      const ticks = [lo, Math.round((lo + 100) / 2), 100];
      const grid = ticks.map(v => `<line class="grid" x1="${L}" x2="${W - R}" y1="${y(v)}" y2="${y(v)}"/><text class="tick" x="${L - 8}" y="${y(v) + 4}" text-anchor="end">${v}</text>`).join('');
      const fmt = d => new Date(d).toLocaleDateString('nl-NL', {day: 'numeric', month: 'short'});
      const xl = [0, pts.length - 1].map(i => `<text class="tick" x="${x(i)}" y="${H - 6}" text-anchor="${i ? 'end' : 'start'}">${fmt(pts[i].date)}</text>`).join('');
      const lines = series.map(([k, , f]) => {
        const p = pts.map((r, i) => [i, f(r)]).filter(([, v]) => v != null);
        if (!p.length) return '';
        const d = p.map(([i, v], n) => `${n ? 'L' : 'M'}${x(i).toFixed(1)},${y(v).toFixed(1)}`).join('');
        const [li, lv] = p[p.length - 1];
        return `<path class="ln s-${k}" d="${d}"/><circle class="dot s-${k}" cx="${x(li)}" cy="${y(lv)}" r="4"/>`;
      }).join('');
      box.innerHTML = `<svg width="${W}" height="${H}" viewBox="0 0 ${W} ${H}" aria-hidden="true">${grid}<line class="axis" x1="${L}" x2="${W - R}" y1="${y(lo)}" y2="${y(lo)}"/>${lines}${xl}<line class="cross" y1="${T}" y2="${H - B}" x1="0" x2="0" visibility="hidden"/></svg>`;
      const svgEl = box.querySelector('svg'), cross = box.querySelector('.cross');
      const at = e => {
        const sx = e.clientX - svgEl.getBoundingClientRect().left;
        let best = 0;
        pts.forEach((p, i) => { if (Math.abs(x(i) - sx) < Math.abs(x(best) - sx)) best = i; });
        return best;
      };
      svgEl.addEventListener('pointermove', e => {
        const i = at(e), p = pts[i];
        cross.setAttribute('x1', x(i)); cross.setAttribute('x2', x(i)); cross.setAttribute('visibility', 'visible');
        const rows = series.map(([k, name, f]) => `<div class="tr"><i class="lk s-${k}"></i><b>${f(p) ?? '–'}</b> ${name}</div>`).join('');
        showTip(`<div class="th">${new Date(p.date).toLocaleString('nl-NL', {dateStyle: 'medium', timeStyle: 'short'})}</div>${rows}`, e.clientX, e.clientY);
      });
      svgEl.addEventListener('pointerleave', () => { cross.setAttribute('visibility', 'hidden'); hideTip(); });
    };
    draw();
    let last = box.clientWidth;
    if (window.ResizeObserver) new ResizeObserver(() => { if (Math.abs(box.clientWidth - last) > 4) { last = box.clientWidth; draw(); } }).observe(box);
  }

  /** Volledig blok voor een rapport. */
  function report(rep, history) {
    const own = (history || []).filter(r => r.host === rep.meta.host);
    const html = `<section class="viz" aria-label="Diagrammen">${findings(rep.items)}${topics(rep.items)}${trend(own, {wide: true})}</section>`;
    setTimeout(() => { const v = document.querySelector('.viz'); if (v) bindTips(v); }, 0);
    return html;
  }

  /** Alleen de trend, voor de projectpagina. */
  function mountTrend(el, reports) {
    el.innerHTML = trend(reports, {wide: true});
    bindTips(el);
  }

  return {report, trend, mountTrend, bindTips};
})();

document.addEventListener('DOMContentLoaded', () => {
  const el = document.getElementById('trend');
  const data = document.getElementById('trend-data');
  if (el && data) {
    try { window.STViz.mountTrend(el, JSON.parse(data.textContent)); } catch (e) { /* geen grafiek */ }
  }
});
