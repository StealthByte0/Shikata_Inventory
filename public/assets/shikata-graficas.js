/* Shikata · gráficas SVG propias (sin librerías). Paleta validada (CVD/contraste) en claro y oscuro.
   Cada gráfica: tooltip al pasar el mouse, leyenda con valores y vista de tabla (botón ⊞ del encabezado). */
(() => {
  const NS = 'http://www.w3.org/2000/svg';
  const esc = t => String(t ?? '').replace(/[&<>"]/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;'}[c]));
  const num = (n, d = 0) => Number(n).toLocaleString('es-MX', {maximumFractionDigits: d, minimumFractionDigits: 0});
  const css = v => getComputedStyle(document.documentElement).getPropertyValue(v).trim();
  const col = i => `var(--sg-${(i % 5) + 1})`;
  const el = (tag, at = {}, txt) => { const e = document.createElementNS(NS, tag); for (const k in at) e.setAttribute(k, at[k]); if (txt != null) e.textContent = txt; return e; };

  /* ---------- tooltip compartido ---------- */
  let tip;
  const verTip = (ev, html) => {
    if (!tip) { tip = document.createElement('div'); tip.className = 'sg-tip'; tip.setAttribute('role', 'status'); document.body.appendChild(tip); }
    tip.innerHTML = html; tip.style.display = 'block';
    const r = tip.getBoundingClientRect(); let x = ev.clientX + 14, y = ev.clientY + 14;
    if (x + r.width > innerWidth - 8) x = ev.clientX - r.width - 14;
    if (y + r.height > innerHeight - 8) y = ev.clientY - r.height - 14;
    tip.style.left = x + 'px'; tip.style.top = y + 'px';
  };
  const ocultarTip = () => { if (tip) tip.style.display = 'none'; };
  const fila = (color, nombre, valor) => `<div class="sg-tip-f"><i style="background:${color}"></i><span>${esc(nombre)}</span><b>${valor}</b></div>`;

  const leyenda = items => '<div class="sg-ley">' + items.map(i => `<span class="${i.off ? 'off' : ''}"><i style="background:${i.color}"></i>${esc(i.nombre)}${i.valor != null ? ` <b>${i.valor}</b>` : ''}</span>`).join('') + '</div>';
  const vacio = (box, txt) => { box.innerHTML = `<div class="sg-vacio"><i class="bi bi-bar-chart-line"></i><div>${esc(txt || 'Sin datos todavía: se llena sola conforme uses la app.')}</div></div>`; };

  /* ---------- dona ---------- */
  function dona(box, d) {
    const items = (d.items || []).filter(i => i.value > 0);
    if (!items.length) return vacio(box, d.vacio);
    const total = items.reduce((a, b) => a + b.value, 0), S = 180, R = 80, r = 56, cx = S / 2, cy = S / 2;
    const svg = el('svg', {viewBox: `0 0 ${S} ${S}`, class: 'sg-svg sg-dona', role: 'img', 'aria-label': d.titulo || ''});
    let a0 = -Math.PI / 2;
    items.forEach((it, i) => {
      const frac = it.value / total, a1 = a0 + frac * Math.PI * 2, c = it.color || col(i);
      const p = (a, rr) => [cx + rr * Math.cos(a), cy + rr * Math.sin(a)], g = frac > .5 ? 1 : 0;
      let path;
      if (frac >= .9999) path = el('circle', {cx, cy, r: (R + r) / 2, fill: 'none', stroke: c, 'stroke-width': R - r});
      else {
        const [x0, y0] = p(a0, R), [x1, y1] = p(a1, R), [x2, y2] = p(a1, r), [x3, y3] = p(a0, r);
        path = el('path', {d: `M${x0} ${y0}A${R} ${R} 0 ${g} 1 ${x1} ${y1}L${x2} ${y2}A${r} ${r} 0 ${g} 0 ${x3} ${y3}Z`, fill: c, stroke: 'var(--sg-sup)', 'stroke-width': 2});
      }
      path.classList.add('sg-hit');
      path.addEventListener('mousemove', ev => verTip(ev, `<div class="sg-tip-t">${esc(d.titulo || '')}</div>` + fila(c, it.label, `${num(it.value)} · ${num(frac * 100, 1)} %`)));
      path.addEventListener('mouseleave', ocultarTip);
      if (it.href) { path.style.cursor = 'pointer'; path.addEventListener('click', () => location = it.href); }
      svg.appendChild(path); a0 = a1;
    });
    svg.appendChild(el('text', {x: cx, y: cy + 2, class: 'sg-dona-n', 'text-anchor': 'middle'}, d.centro?.valor ?? num(total)));
    svg.appendChild(el('text', {x: cx, y: cy + 20, class: 'sg-dona-t', 'text-anchor': 'middle'}, d.centro?.texto ?? 'total'));
    box.innerHTML = '<div class="sg-dona-w"></div>';
    box.firstChild.appendChild(svg);
    box.firstChild.insertAdjacentHTML('beforeend', leyenda(items.map((it, i) => ({color: it.color || col(i), nombre: it.label, valor: num(it.value)}))).replace('sg-ley', 'sg-ley sg-ley-v'));
  }

  /* ---------- medidor (semicírculo) ---------- */
  function medidor(box, d) {
    if (d.valor == null) return vacio(box, d.vacio);
    const v = Math.max(0, Math.min(100, d.valor)), W = 200, H = 118, cx = 100, cy = 104, R = 86, w = 16;
    const estado = v >= 90 ? ['var(--sg-ok)', 'Cumple meta'] : v >= 75 ? ['var(--sg-warn)', 'Cerca'] : ['var(--sg-crit)', 'Bajo'];
    const p = a => [cx - R * Math.cos(a), cy - R * Math.sin(a)];
    const arco = (a, b) => { const [x0, y0] = p(a), [x1, y1] = p(b); return `M${x0} ${y0}A${R} ${R} 0 0 1 ${x1} ${y1}`; };
    const svg = el('svg', {viewBox: `0 0 ${W} ${H}`, class: 'sg-svg sg-med', role: 'img', 'aria-label': `${d.titulo}: ${v} %`});
    svg.appendChild(el('path', {d: arco(0, Math.PI), fill: 'none', stroke: 'var(--sg-pista)', 'stroke-width': w, 'stroke-linecap': 'round'}));
    if (v > 0) svg.appendChild(el('path', {d: arco(0, Math.PI * v / 100), fill: 'none', stroke: estado[0], 'stroke-width': w, 'stroke-linecap': 'round', class: 'sg-arco'}));
    if (d.meta) { const a = Math.PI * d.meta / 100, [x0, y0] = [cx - (R - 13) * Math.cos(a), cy - (R - 13) * Math.sin(a)], [x1, y1] = [cx - (R + 13) * Math.cos(a), cy - (R + 13) * Math.sin(a)];
      svg.appendChild(el('line', {x1: x0, y1: y0, x2: x1, y2: y1, stroke: 'var(--sg-tinta)', 'stroke-width': 2})); }
    svg.appendChild(el('text', {x: cx, y: cy - 22, 'text-anchor': 'middle', class: 'sg-med-n'}, num(v, 1) + ' %'));
    svg.appendChild(el('text', {x: cx, y: cy - 2, 'text-anchor': 'middle', class: 'sg-med-t'}, d.sub || ''));
    svg.addEventListener('mousemove', ev => verTip(ev, `<div class="sg-tip-t">${esc(d.titulo)}</div>` + fila(estado[0], 'Promedio', num(v, 1) + ' %') + (d.meta ? fila('var(--sg-tinta)', 'Meta', d.meta + ' %') : '') + (d.extra || '')));
    svg.addEventListener('mouseleave', ocultarTip);
    box.innerHTML = ''; box.appendChild(svg);
    box.insertAdjacentHTML('beforeend', `<div class="sg-med-e"><i class="bi bi-${v >= 90 ? 'check-circle-fill' : v >= 75 ? 'exclamation-circle-fill' : 'x-circle-fill'}" style="color:${estado[0]}"></i> ${estado[1]}</div>`);
  }

  /* ---------- barra 100 % apilada (tramos) ---------- */
  function tramos(box, d) {
    const segs = (d.segs || []).filter(s => s.value > 0), total = segs.reduce((a, b) => a + b.value, 0);
    if (!total) return vacio(box, d.vacio);
    const bar = document.createElement('div'); bar.className = 'sg-tramo';
    segs.forEach(s => {
      const b = document.createElement('div'); b.style.flexGrow = s.value; b.style.background = s.color;
      b.addEventListener('mousemove', ev => verTip(ev, `<div class="sg-tip-t">${esc(d.titulo || '')}</div>` + fila(s.color, s.label, `${num(s.value)} · ${num(s.value / total * 100, 1)} %`)));
      b.addEventListener('mouseleave', ocultarTip); bar.appendChild(b);
    });
    box.innerHTML = ''; box.appendChild(bar);
    box.insertAdjacentHTML('beforeend', leyenda((d.segs || []).map(s => ({color: s.color, nombre: s.label, valor: num(s.value), off: !s.value}))));
  }

  /* ---------- barras horizontales ---------- */
  function barrasH(box, d) {
    const items = d.items || [];
    if (!items.length) return vacio(box, d.vacio);
    const max = d.max || Math.max(...items.map(i => i.value)) || 1, suf = d.sufijo || '';
    box.innerHTML = '<div class="sg-bh">' + items.map((it, i) => `
      <${it.href ? `a href="${esc(it.href)}"` : 'div'} class="sg-bh-f" data-i="${i}">
        <span class="sg-bh-l" title="${esc(it.label)}">${esc(it.label)}${it.badge ? ` <em class="sg-badge">${esc(it.badge)}</em>` : ''}</span>
        <span class="sg-bh-p"><span style="width:${Math.max(.8, it.value / max * 100)}%;background:${it.color || 'var(--sg-1)'}"></span></span>
        <b class="sg-bh-v">${num(it.value, 1)}${suf}</b>
      </${it.href ? 'a' : 'div'}>`).join('') + '</div>';
    box.querySelectorAll('.sg-bh-f').forEach(f => {
      const it = items[f.dataset.i];
      f.addEventListener('mousemove', ev => verTip(ev, `<div class="sg-tip-t">${esc(it.label)}</div>` + fila(it.color || 'var(--sg-1)', d.serie || 'Valor', num(it.value, 1) + suf) + (it.nota ? `<div class="sg-tip-n">${esc(it.nota)}</div>` : '')));
      f.addEventListener('mouseleave', ocultarTip);
    });
  }

  /* ---------- columnas apiladas ---------- */
  function columnas(box, d) {
    const series = (d.series || []), x = d.x || [], n = x.length;
    const tot = x.map((_, j) => series.reduce((a, s) => a + (s.vals[j] || 0), 0)), max = Math.max(...tot, 0);
    if (!max) return vacio(box, d.vacio);
    const W = Math.max(320, box.clientWidth || 600), H = d.alto || 220, m = {t: 12, r: 8, b: 26, l: 34}, iw = W - m.l - m.r, ih = H - m.t - m.b;
    const paso = niceStep(max, 4), top = Math.ceil(max / paso) * paso, y = v => m.t + ih - v / top * ih, bw = Math.max(3, Math.min(34, iw / n * .62)), cxj = j => m.l + iw / n * (j + .5);
    const svg = el('svg', {viewBox: `0 0 ${W} ${H}`, class: 'sg-svg', role: 'img', 'aria-label': d.titulo || ''});
    for (let v = 0; v <= top; v += paso) { svg.appendChild(el('line', {x1: m.l, x2: W - m.r, y1: y(v), y2: y(v), class: v ? 'sg-grid' : 'sg-base'})); svg.appendChild(el('text', {x: m.l - 6, y: y(v) + 4, 'text-anchor': 'end', class: 'sg-eje'}, num(v))); }
    const cada = Math.ceil(n / Math.floor(iw / 46));
    x.forEach((lab, j) => { if (j % cada === 0 || j === n - 1) svg.appendChild(el('text', {x: cxj(j), y: H - 8, 'text-anchor': 'middle', class: 'sg-eje'}, lab)); });
    x.forEach((lab, j) => {
      let acc = 0; const g = el('g');
      const vis = series.map((s, i) => [s, i]).filter(([s]) => s.vals[j]);
      vis.forEach(([s, i], k) => {
        const v = s.vals[j], y0 = y(acc), y1 = y(acc + v), h = Math.max(1, y0 - y1 - (k ? 2 : 0)), ultimo = k === vis.length - 1, rr = Math.min(4, bw / 2, h);
        const x0 = cxj(j) - bw / 2;
        g.appendChild(ultimo ? el('path', {d: `M${x0} ${y1 + h}V${y1 + rr}Q${x0} ${y1} ${x0 + rr} ${y1}H${x0 + bw - rr}Q${x0 + bw} ${y1} ${x0 + bw} ${y1 + rr}V${y1 + h}Z`, fill: series[i].color || col(i)})
                             : el('rect', {x: x0, y: y1, width: bw, height: h, fill: series[i].color || col(i)}));
        acc += v;
      });
      const hit = el('rect', {x: m.l + iw / n * j, y: m.t, width: iw / n, height: ih, fill: 'transparent', class: 'sg-hit'});
      hit.addEventListener('mousemove', ev => { g.classList.add('sg-on'); verTip(ev, `<div class="sg-tip-t">${esc(d.etiquetaX ? d.etiquetaX(lab) : lab)}</div>` +
        series.map((s, i) => s.vals[j] ? fila(s.color || col(i), s.nombre, num(s.vals[j])) : '').join('') + (vis.length > 1 ? `<div class="sg-tip-tot">Total <b>${num(tot[j])}</b></div>` : '') + (vis.length ? '' : '<div class="sg-tip-n">Sin movimientos</div>')); });
      hit.addEventListener('mouseleave', () => { g.classList.remove('sg-on'); ocultarTip(); });
      svg.appendChild(g); svg.appendChild(hit);
    });
    box.innerHTML = ''; box.appendChild(svg);
    box.insertAdjacentHTML('beforeend', leyenda(series.map((s, i) => { const t = s.vals.reduce((a, b) => a + b, 0); return {color: s.color || col(i), nombre: s.nombre, valor: num(t), off: !t}; })));
  }

  /* ---------- líneas (cumplimiento en el tiempo) ---------- */
  function lineas(box, d) {
    const series = (d.series || []).filter(s => s.pts.length);
    if (!series.length) return vacio(box, d.vacio);
    const fechas = [...new Set(series.flatMap(s => s.pts.map(p => p[0])))].sort();
    const W = Math.max(320, box.clientWidth || 600), H = d.alto || 220, m = {t: 14, r: 16, b: 26, l: 40}, iw = W - m.l - m.r, ih = H - m.t - m.b;
    const vals = series.flatMap(s => s.pts.map(p => p[1])).concat(d.meta ? [d.meta] : []);
    let lo = Math.max(0, Math.floor((Math.min(...vals) - 5) / 10) * 10), hi = 100;
    const t0 = Date.parse(fechas[0]), t1 = Date.parse(fechas[fechas.length - 1]), unico = t0 === t1;
    const X = f => unico ? m.l + iw / 2 : m.l + (Date.parse(f) - t0) / (t1 - t0) * iw, Y = v => m.t + ih - (v - lo) / (hi - lo) * ih;
    const svg = el('svg', {viewBox: `0 0 ${W} ${H}`, class: 'sg-svg', role: 'img', 'aria-label': d.titulo || ''});
    for (let v = lo; v <= hi; v += (hi - lo) / 4) { svg.appendChild(el('line', {x1: m.l, x2: W - m.r, y1: Y(v), y2: Y(v), class: v === lo ? 'sg-base' : 'sg-grid'})); svg.appendChild(el('text', {x: m.l - 6, y: Y(v) + 4, 'text-anchor': 'end', class: 'sg-eje'}, num(v) + ' %')); }
    if (d.meta) { svg.appendChild(el('line', {x1: m.l, x2: W - m.r, y1: Y(d.meta), y2: Y(d.meta), class: 'sg-meta'})); svg.appendChild(el('text', {x: W - m.r, y: Y(d.meta) - 5, 'text-anchor': 'end', class: 'sg-eje'}, `meta ${d.meta} %`)); }
    const fmt = f => { const [a, mm, dd] = f.split('-'); return `${dd}/${mm}`; };
    const cada = Math.ceil(fechas.length / Math.max(1, Math.floor(iw / 60)));
    fechas.forEach((f, j) => { if (j % cada === 0 || j === fechas.length - 1) svg.appendChild(el('text', {x: X(f), y: H - 8, 'text-anchor': 'middle', class: 'sg-eje'}, fmt(f))); });
    series.forEach((s, i) => {
      if (s.pts.length > 1) svg.appendChild(el('path', {d: s.pts.map((p, k) => (k ? 'L' : 'M') + X(p[0]) + ' ' + Y(p[1])).join(''), fill: 'none', stroke: col(i), 'stroke-width': 2, 'stroke-linejoin': 'round', 'stroke-linecap': 'round'}));
      s.pts.forEach(p => svg.appendChild(el('circle', {cx: X(p[0]), cy: Y(p[1]), r: s.pts.length > 25 ? 2.5 : 4, fill: col(i), stroke: 'var(--sg-sup)', 'stroke-width': 2})));
    });
    // etiquetas directas del último punto, separadas para que no se encimen
    if (series.length <= 4) {
      const et = series.map((s, i) => { const u = s.pts[s.pts.length - 1]; return {x: X(u[0]), y: Y(u[1]), v: u[1], i}; }).sort((a, b) => a.y - b.y);
      et.forEach((e, k) => { e.ly = e.y; if (k && e.ly - et[k - 1].ly < 14) e.ly = et[k - 1].ly + 14; });
      et.forEach(e => { const der = e.x > W - 90;
        svg.appendChild(el('text', {x: der ? e.x - 10 : e.x + 10, y: e.ly + 4, 'text-anchor': der ? 'end' : 'start', class: 'sg-lbl'}, num(e.v, 1) + ' %')); });
    }
    const cruz = el('line', {y1: m.t, y2: m.t + ih, class: 'sg-cruz', style: 'display:none'}); svg.appendChild(cruz);
    const hit = el('rect', {x: m.l, y: m.t, width: iw, height: ih, fill: 'transparent', class: 'sg-hit'});
    hit.addEventListener('mousemove', ev => {
      const bb = svg.getBoundingClientRect(), mx = (ev.clientX - bb.left) / bb.width * W;
      const f = fechas.reduce((a, b) => Math.abs(X(b) - mx) < Math.abs(X(a) - mx) ? b : a);
      cruz.setAttribute('x1', X(f)); cruz.setAttribute('x2', X(f)); cruz.style.display = '';
      verTip(ev, `<div class="sg-tip-t">${fmt(f)}/${f.slice(0, 4)}</div>` + series.map((s, i) => { const p = s.pts.find(q => q[0] === f); return p ? fila(col(i), s.nombre, `${num(p[1], 1)} % <small>(${p[2]} srv)</small>`) : ''; }).join(''));
    });
    hit.addEventListener('mouseleave', () => { cruz.style.display = 'none'; ocultarTip(); });
    svg.appendChild(hit);
    box.innerHTML = ''; box.appendChild(svg);
    box.insertAdjacentHTML('beforeend', leyenda(series.map((s, i) => ({color: col(i), nombre: s.nombre, valor: num(s.pts[s.pts.length - 1][1], 1) + ' %'}))));
  }

  function niceStep(max, n) { const raw = max / n, p = Math.pow(10, Math.floor(Math.log10(raw))), f = raw / p; return Math.max(1, (f <= 1 ? 1 : f <= 2 ? 2 : f <= 5 ? 5 : 10) * p); }

  /* ---------- tabla equivalente (accesibilidad) ---------- */
  function tabla(tipo, d) {
    const t = (cab, filas) => `<table class="table table-sm small mb-0"><thead><tr>${cab.map(c => `<th>${esc(c)}</th>`).join('')}</tr></thead><tbody>${filas.map(f => `<tr>${f.map(c => `<td>${esc(c)}</td>`).join('')}</tr>`).join('')}</tbody></table>`;
    if (tipo === 'dona') return t(['Concepto', 'Servidores'], d.items.map(i => [i.label, num(i.value)]));
    if (tipo === 'barrasH') return t(['Concepto', 'Valor'], d.items.map(i => [i.label, num(i.value, 1) + (d.sufijo || '')]));
    if (tipo === 'tramos') return t(['Tramo', 'Servidores'], d.segs.map(s => [s.label, num(s.value)]));
    if (tipo === 'columnas') return t(['', ...d.series.map(s => s.nombre)], d.x.map((x, j) => [x, ...d.series.map(s => num(s.vals[j] || 0))]));
    if (tipo === 'lineas') return t(['Estándar', 'Fecha', '% promedio', 'Servidores'], d.series.flatMap(s => s.pts.map(p => [s.nombre, p[0], num(p[1], 1), p[2]])));
    if (tipo === 'medidor') return t(['Promedio', 'Meta'], [[num(d.valor ?? 0, 1) + ' %', (d.meta || '—') + ' %']]);
    return '';
  }

  const TIPOS = {dona, medidor, tramos, barrasH, columnas, lineas};
  function montar(box, tipo, d) {
    const pintar = () => TIPOS[tipo](box, d);
    pintar(); box._sg = {tipo, d};
    if (['columnas', 'lineas'].includes(tipo) && 'ResizeObserver' in window) { let w = box.clientWidth; new ResizeObserver(() => { if (Math.abs(box.clientWidth - w) > 20) { w = box.clientWidth; pintar(); } }).observe(box); }
    new MutationObserver(pintar).observe(document.documentElement, {attributes: true, attributeFilter: ['data-bs-theme']});
  }
  document.addEventListener('click', e => {
    const b = e.target.closest('[data-sg-tabla]'); if (!b) return;
    const box = document.getElementById(b.dataset.sgTabla), sg = box?._sg; if (!sg) return;
    const ya = box.nextElementSibling?.classList.contains('sg-tablaw');
    if (ya) { box.nextElementSibling.remove(); box.hidden = false; b.classList.remove('active'); return; }
    box.insertAdjacentHTML('afterend', `<div class="sg-tablaw">${tabla(sg.tipo, sg.d)}</div>`); box.hidden = true; b.classList.add('active');
  });
  window.SG = {montar};
})();
