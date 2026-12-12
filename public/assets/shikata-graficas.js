/* Shikata · gráficas SVG propias (sin librerías). Paleta validada (CVD/contraste) en claro y oscuro.
   Cada gráfica: animación de entrada (se apaga con «reducir movimiento»), tooltip al pasar el mouse,
   leyenda con valores y vista de tabla (botón ⊞ del encabezado). */
(() => {
  const NS = 'http://www.w3.org/2000/svg';
  const esc = t => String(t ?? '').replace(/[&<>"]/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;'}[c]));
  const num = (n, d = 0) => Number(n).toLocaleString('es-MX', {maximumFractionDigits: d, minimumFractionDigits: 0});
  const col = i => `var(--sg-${(i % 5) + 1})`;
  const el = (tag, at = {}, txt) => { const e = document.createElementNS(NS, tag); for (const k in at) e.setAttribute(k, at[k]); if (txt != null) e.textContent = txt; return e; };
  const quieto = () => matchMedia('(prefers-reduced-motion: reduce)').matches;
  let uid = 0; const nid = p => `sg${p}${++uid}`;

  /* ---------- números que cuentan hacia arriba al aparecer ---------- */
  // <x data-sg-cuenta="1234.5" data-sg-dec="1" data-sg-suf=" %">: se anima de 0 al valor (texto final idéntico al de PHP)
  function contar(nodo, valor, dec = 0, suf = '', pre = '') {
    const fin = pre + num(valor, dec) + suf;
    if (quieto() || !isFinite(valor) || valor === 0 || nodo.closest?.('.sg-quieto')) { nodo.textContent = fin; return; }
    const t0 = performance.now(), dur = 900;
    const paso = t => { const k = Math.min(1, (t - t0) / dur), e = 1 - Math.pow(1 - k, 3);
      nodo.textContent = k < 1 ? pre + num(valor * e, dec) + suf : fin; if (k < 1) requestAnimationFrame(paso); };
    requestAnimationFrame(paso);
  }
  const contarTodo = (raiz = document) => raiz.querySelectorAll('[data-sg-cuenta]:not([data-sg-ok])').forEach(n => {
    n.dataset.sgOk = 1; contar(n, parseFloat(n.dataset.sgCuenta), +(n.dataset.sgDec || 0), n.dataset.sgSuf || '', n.dataset.sgPre || '');
  });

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
  // Al pasar el mouse el segmento se separa y el centro muestra su valor y su %; la entrada barre en el sentido del reloj.
  function dona(box, d) {
    const items = (d.items || []).filter(i => i.value > 0);
    if (!items.length) return vacio(box, d.vacio);
    const total = items.reduce((a, b) => a + b.value, 0), S = 180, R = 80, r = 56, cx = S / 2, cy = S / 2;
    const svg = el('svg', {viewBox: `0 0 ${S} ${S}`, class: 'sg-svg sg-dona', role: 'img', 'aria-label': d.titulo || ''});
    const mid = nid('m'), defs = el('defs'), mk = el('mask', {id: mid});
    const rm = (R + r) / 2, circ = 2 * Math.PI * rm;
    mk.appendChild(el('circle', {cx, cy, r: rm, fill: 'none', stroke: '#fff', 'stroke-width': R - r + 14, 'stroke-dasharray': `${circ} ${circ}`, 'stroke-dashoffset': quieto() ? 0 : circ,
      transform: `rotate(-90 ${cx} ${cy})`, class: 'sg-barre'}));
    defs.appendChild(mk); svg.appendChild(defs);
    const g = el('g', {mask: `url(#${mid})`}); svg.appendChild(g);
    g.appendChild(el('circle', {cx, cy, r: rm, fill: 'none', stroke: 'var(--sg-pista)', 'stroke-width': R - r}));
    const cN = el('text', {x: cx, y: cy + 2, class: 'sg-dona-n', 'text-anchor': 'middle'}), cT = el('text', {x: cx, y: cy + 20, class: 'sg-dona-t', 'text-anchor': 'middle'});
    const nCentro = d.centro?.valor ?? num(total), tCentro = d.centro?.texto ?? 'total';
    const centro = (n, t) => { cN.textContent = n; cT.textContent = t; };
    let a0 = -Math.PI / 2;
    items.forEach((it, i) => {
      const frac = it.value / total, a1 = a0 + frac * Math.PI * 2, c = it.color || col(i), am = (a0 + a1) / 2;
      const p = (a, rr) => [cx + rr * Math.cos(a), cy + rr * Math.sin(a)], gg = frac > .5 ? 1 : 0;
      let path;
      if (frac >= .9999) path = el('circle', {cx, cy, r: rm, fill: 'none', stroke: c, 'stroke-width': R - r});
      else {
        const [x0, y0] = p(a0, R), [x1, y1] = p(a1, R), [x2, y2] = p(a1, r), [x3, y3] = p(a0, r);
        path = el('path', {d: `M${x0} ${y0}A${R} ${R} 0 ${gg} 1 ${x1} ${y1}L${x2} ${y2}A${r} ${r} 0 ${gg} 0 ${x3} ${y3}Z`, fill: c, stroke: 'var(--sg-sup)', 'stroke-width': 2});
      }
      path.classList.add('sg-hit', 'sg-seg');
      path.style.setProperty('--dx', (Math.cos(am) * 5).toFixed(2) + 'px'); path.style.setProperty('--dy', (Math.sin(am) * 5).toFixed(2) + 'px');
      path.addEventListener('mousemove', ev => verTip(ev, `<div class="sg-tip-t">${esc(d.titulo || '')}</div>` + fila(c, it.label, `${num(it.value)} · ${num(frac * 100, 1)} %`)));
      path.addEventListener('mouseenter', () => centro(num(it.value), `${num(frac * 100, frac < .1 ? 1 : 0)} % · ${it.label}`.slice(0, 26)));
      path.addEventListener('mouseleave', () => { ocultarTip(); centro(nCentro, tCentro); });
      if (it.href) { path.style.cursor = 'pointer'; path.addEventListener('click', () => location = it.href); }
      g.appendChild(path); a0 = a1;
    });
    svg.appendChild(cN); svg.appendChild(cT); centro(nCentro, tCentro);
    box.innerHTML = '<div class="sg-dona-w"></div>';
    box.firstChild.appendChild(svg);
    box.firstChild.insertAdjacentHTML('beforeend', leyenda(items.map((it, i) => ({color: it.color || col(i), nombre: it.label, valor: num(it.value)}))).replace('sg-ley', 'sg-ley sg-ley-v'));
    // el número del centro también cuenta hacia arriba si es numérico
    const m = /^([\d,.]+)(\s*%)?$/.exec(String(nCentro));
    if (m) contar(cN, parseFloat(m[1].replace(/,/g, '')), m[1].includes('.') ? 1 : 0, m[2] || '');
  }

  /* ---------- medidor (semicírculo) ---------- */
  function medidor(box, d) {
    if (d.valor == null) return vacio(box, d.vacio);
    const v = Math.max(0, Math.min(100, d.valor)), W = 200, H = 124, cx = 100, cy = 106, R = 84, w = 15;
    const estado = v >= 90 ? ['var(--sg-ok)', 'Cumple meta'] : v >= 75 ? ['var(--sg-warn)', 'Cerca'] : ['var(--sg-crit)', 'Bajo'];
    const p = (a, rr = R) => [cx - rr * Math.cos(a), cy - rr * Math.sin(a)];
    const arco = (a, b) => { const [x0, y0] = p(a), [x1, y1] = p(b); return `M${x0} ${y0}A${R} ${R} 0 0 1 ${x1} ${y1}`; };
    const svg = el('svg', {viewBox: `0 0 ${W} ${H}`, class: 'sg-svg sg-med', role: 'img', 'aria-label': `${d.titulo}: ${v} %`});
    // marcas cada 10 % (las de 0/50/100 más largas) por fuera del arco
    for (let k = 0; k <= 10; k++) { const a = Math.PI * k / 10, lg = k % 5 ? 4 : 7, [x0, y0] = p(a, R + w / 2 + 3), [x1, y1] = p(a, R + w / 2 + 3 + lg);
      svg.appendChild(el('line', {x1: x0, y1: y0, x2: x1, y2: y1, class: k % 5 ? 'sg-tick' : 'sg-tick sg-tick-m'})); }
    svg.appendChild(el('path', {d: arco(0, Math.PI), fill: 'none', stroke: 'var(--sg-pista)', 'stroke-width': w, 'stroke-linecap': 'round'}));
    if (v > 0) {
      const largo = Math.PI * R * v / 100;
      svg.appendChild(el('path', {d: arco(0, Math.PI * v / 100), fill: 'none', stroke: estado[0], 'stroke-width': w, 'stroke-linecap': 'round', class: 'sg-arco sg-brilla',
        style: `--largo:${largo.toFixed(1)};color:${estado[0]}`, 'stroke-dasharray': `${largo.toFixed(1)} 999`}));
      const [ex, ey] = p(Math.PI * v / 100);
      svg.appendChild(el('circle', {cx: ex, cy: ey, r: w / 2 - 3.5, fill: 'var(--sg-sup)', class: 'sg-punta'}));
    }
    if (d.meta) { const a = Math.PI * d.meta / 100, [x0, y0] = p(a, R - 12), [x1, y1] = p(a, R + 12);
      svg.appendChild(el('line', {x1: x0, y1: y0, x2: x1, y2: y1, stroke: 'var(--sg-tinta)', 'stroke-width': 2.5, 'stroke-linecap': 'round'})); }
    const n = el('text', {x: cx, y: cy - 22, 'text-anchor': 'middle', class: 'sg-med-n'}); svg.appendChild(n);
    svg.appendChild(el('text', {x: cx, y: cy - 3, 'text-anchor': 'middle', class: 'sg-med-t'}, d.sub || ''));
    svg.addEventListener('mousemove', ev => verTip(ev, `<div class="sg-tip-t">${esc(d.titulo)}</div>` + fila(estado[0], 'Promedio', num(v, 1) + ' %') + (d.meta ? fila('var(--sg-tinta)', 'Meta', d.meta + ' %') : '') + (d.meta ? `<div class="sg-tip-n">${v >= d.meta ? 'Arriba' : 'Faltan ' + num(d.meta - v, 1) + ' puntos'} de la meta</div>` : '') + (d.extra || '')));
    svg.addEventListener('mouseleave', ocultarTip);
    box.innerHTML = ''; box.appendChild(svg); contar(n, v, 1, ' %');
    box.insertAdjacentHTML('beforeend', `<div class="sg-med-e"><i class="bi bi-${v >= 90 ? 'check-circle-fill' : v >= 75 ? 'exclamation-circle-fill' : 'x-circle-fill'}" style="color:${estado[0]}"></i> ${estado[1]}</div>`);
  }

  /* ---------- barra 100 % apilada (tramos) ---------- */
  function tramos(box, d) {
    const segs = (d.segs || []).filter(s => s.value > 0), total = segs.reduce((a, b) => a + b.value, 0);
    if (!total) return vacio(box, d.vacio);
    const bar = document.createElement('div'); bar.className = 'sg-tramo';
    segs.forEach((s, i) => {
      const b = document.createElement('div'); b.style.flexGrow = s.value; b.style.background = s.color; b.style.animationDelay = (i * 90) + 'ms';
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
        <span class="sg-bh-p"><span style="width:${Math.max(.8, it.value / max * 100)}%;background:${it.color || 'var(--sg-1)'};animation-delay:${i * 45}ms"></span></span>
        <b class="sg-bh-v" data-sg-cuenta="${it.value}" data-sg-dec="${Number.isInteger(it.value) ? 0 : 1}" data-sg-suf="${esc(suf)}">${num(it.value, 1)}${suf}</b>
      </${it.href ? 'a' : 'div'}>`).join('') + '</div>';
    box.querySelectorAll('.sg-bh-f').forEach(f => {
      const it = items[f.dataset.i];
      f.addEventListener('mousemove', ev => verTip(ev, `<div class="sg-tip-t">${esc(it.label)}</div>` + fila(it.color || 'var(--sg-1)', d.serie || 'Valor', num(it.value, 1) + suf) + (it.nota ? `<div class="sg-tip-n">${esc(it.nota)}</div>` : '')));
      f.addEventListener('mouseleave', ocultarTip);
    });
    contarTodo(box);
  }

  /* ---------- columnas apiladas ---------- */
  function columnas(box, d) {
    const series = (d.series || []), x = d.x || [], n = x.length;
    const tot = x.map((_, j) => series.reduce((a, s) => a + (s.vals[j] || 0), 0)), max = Math.max(...tot, 0);
    if (!max) return vacio(box, d.vacio);
    const W = Math.max(320, box.clientWidth || 600), H = d.alto || 220, m = {t: 18, r: 8, b: 26, l: 34}, iw = W - m.l - m.r, ih = H - m.t - m.b;
    const paso = niceStep(max, 4), top = Math.ceil(max / paso) * paso, y = v => m.t + ih - v / top * ih, bw = Math.max(3, Math.min(34, iw / n * .62)), cxj = j => m.l + iw / n * (j + .5);
    const svg = el('svg', {viewBox: `0 0 ${W} ${H}`, class: 'sg-svg', role: 'img', 'aria-label': d.titulo || ''});
    for (let v = 0; v <= top; v += paso) { svg.appendChild(el('line', {x1: m.l, x2: W - m.r, y1: y(v), y2: y(v), class: v ? 'sg-grid' : 'sg-base'})); svg.appendChild(el('text', {x: m.l - 6, y: y(v) + 4, 'text-anchor': 'end', class: 'sg-eje'}, num(v))); }
    const cada = Math.ceil(n / Math.floor(iw / 46));
    x.forEach((lab, j) => { if (j % cada === 0 || j === n - 1) svg.appendChild(el('text', {x: cxj(j), y: H - 8, 'text-anchor': 'middle', class: 'sg-eje'}, lab)); });
    const jMax = tot.indexOf(max);
    x.forEach((lab, j) => {
      let acc = 0; const g = el('g', {class: 'sg-col'}); g.style.animationDelay = (j * 25) + 'ms';
      const vis = series.map((s, i) => [s, i]).filter(([s]) => s.vals[j]);
      vis.forEach(([s, i], k) => {
        const v = s.vals[j], y0 = y(acc), y1 = y(acc + v), h = Math.max(1, y0 - y1 - (k ? 2 : 0)), ultimo = k === vis.length - 1, rr = Math.min(4, bw / 2, h);
        const x0 = cxj(j) - bw / 2;
        g.appendChild(ultimo ? el('path', {d: `M${x0} ${y1 + h}V${y1 + rr}Q${x0} ${y1} ${x0 + rr} ${y1}H${x0 + bw - rr}Q${x0 + bw} ${y1} ${x0 + bw} ${y1 + rr}V${y1 + h}Z`, fill: series[i].color || col(i)})
                             : el('rect', {x: x0, y: y1, width: bw, height: h, fill: series[i].color || col(i)}));
        acc += v;
      });
      // etiqueta directa solo en la columna más alta
      if (j === jMax) svg.appendChild(el('text', {x: cxj(j), y: y(max) - 6, 'text-anchor': 'middle', class: 'sg-lbl'}, num(max)));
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
    const W = Math.max(320, box.clientWidth || 600), H = d.alto || 220, m = {t: 14, r: 46, b: 26, l: 40}, iw = W - m.l - m.r, ih = H - m.t - m.b;
    const vals = series.flatMap(s => s.pts.map(p => p[1])).concat(d.meta ? [d.meta] : []);
    let lo = Math.max(0, Math.floor((Math.min(...vals) - 5) / 10) * 10), hi = 100;
    const t0 = Date.parse(fechas[0]), t1 = Date.parse(fechas[fechas.length - 1]), unico = t0 === t1;
    const X = f => unico ? m.l + iw / 2 : m.l + (Date.parse(f) - t0) / (t1 - t0) * iw, Y = v => m.t + ih - (v - lo) / (hi - lo) * ih;
    const svg = el('svg', {viewBox: `0 0 ${W} ${H}`, class: 'sg-svg sg-lin', role: 'img', 'aria-label': d.titulo || ''});
    const defs = el('defs'); svg.appendChild(defs);
    for (let v = lo; v <= hi; v += (hi - lo) / 4) { svg.appendChild(el('line', {x1: m.l, x2: W - m.r, y1: Y(v), y2: Y(v), class: v === lo ? 'sg-base' : 'sg-grid'})); svg.appendChild(el('text', {x: m.l - 6, y: Y(v) + 4, 'text-anchor': 'end', class: 'sg-eje'}, num(v) + ' %')); }
    // meta: línea con su etiqueta a la izquierda, lejos de las etiquetas del último punto
    if (d.meta) { svg.appendChild(el('line', {x1: m.l, x2: W - m.r, y1: Y(d.meta), y2: Y(d.meta), class: 'sg-meta'})); svg.appendChild(el('text', {x: m.l + 4, y: Y(d.meta) - 5, 'text-anchor': 'start', class: 'sg-eje sg-meta-t'}, `meta ${d.meta} %`)); }
    const fmt = f => { const [a, mm, dd] = f.split('-'); return `${dd}/${mm}`; };
    const cada = Math.ceil(fechas.length / Math.max(1, Math.floor(iw / 60)));
    fechas.forEach((f, j) => { if (j % cada === 0 || j === fechas.length - 1) svg.appendChild(el('text', {x: X(f), y: H - 8, 'text-anchor': 'middle', class: 'sg-eje'}, fmt(f))); });
    series.forEach((s, i) => {
      const linea = s.pts.map((p, k) => (k ? 'L' : 'M') + X(p[0]).toFixed(1) + ' ' + Y(p[1]).toFixed(1)).join('');
      if (s.pts.length > 1) {
        // área con degradado del color de la serie hacia transparente (solo la primera serie para no ensuciar)
        if (i === 0) {
          const gid = nid('a'), lg = el('linearGradient', {id: gid, x1: 0, y1: 0, x2: 0, y2: 1});
          lg.appendChild(el('stop', {offset: '0%', 'stop-color': col(i), 'stop-opacity': .28})); lg.appendChild(el('stop', {offset: '100%', 'stop-color': col(i), 'stop-opacity': 0}));
          defs.appendChild(lg);
          svg.appendChild(el('path', {d: linea + `L${X(s.pts[s.pts.length - 1][0]).toFixed(1)} ${m.t + ih}L${X(s.pts[0][0]).toFixed(1)} ${m.t + ih}Z`, fill: `url(#${gid})`, class: 'sg-area'}));
        }
        svg.appendChild(el('path', {d: linea, fill: 'none', stroke: col(i), 'stroke-width': 2, 'stroke-linejoin': 'round', 'stroke-linecap': 'round', pathLength: 1, class: 'sg-traza sg-brilla', style: `color:${col(i)}`}));
      }
      if (s.pts.length <= 40) s.pts.forEach(p => svg.appendChild(el('circle', {cx: X(p[0]), cy: Y(p[1]), r: s.pts.length > 25 ? 2.5 : 3.5, fill: col(i), stroke: 'var(--sg-sup)', 'stroke-width': 2, class: 'sg-pto'})));
      // punto final con halo que late
      const u = s.pts[s.pts.length - 1];
      svg.appendChild(el('circle', {cx: X(u[0]), cy: Y(u[1]), r: 4, fill: col(i), class: 'sg-halo'}));
      svg.appendChild(el('circle', {cx: X(u[0]), cy: Y(u[1]), r: 4.5, fill: col(i), stroke: 'var(--sg-sup)', 'stroke-width': 2}));
    });
    // etiquetas directas del último punto, separadas para que no se encimen
    if (series.length <= 4) {
      const et = series.map((s, i) => { const u = s.pts[s.pts.length - 1]; return {x: X(u[0]), y: Y(u[1]), v: u[1], i}; }).sort((a, b) => a.y - b.y);
      et.forEach((e, k) => { e.ly = e.y; if (k && e.ly - et[k - 1].ly < 14) e.ly = et[k - 1].ly + 14; });
      et.forEach(e => svg.appendChild(el('text', {x: e.x + 9, y: e.ly + 4, 'text-anchor': 'start', class: 'sg-lbl'}, num(e.v, 1) + ' %')));
    }
    const cruz = el('line', {y1: m.t, y2: m.t + ih, class: 'sg-cruz', style: 'display:none'}); svg.appendChild(cruz);
    const marcas = series.map((s, i) => { const c = el('circle', {r: 5, fill: col(i), stroke: 'var(--sg-sup)', 'stroke-width': 2, style: 'display:none', 'pointer-events': 'none'}); svg.appendChild(c); return c; });
    const hit = el('rect', {x: m.l, y: m.t, width: iw, height: ih, fill: 'transparent', class: 'sg-hit'});
    hit.addEventListener('mousemove', ev => {
      const bb = svg.getBoundingClientRect(), mx = (ev.clientX - bb.left) / bb.width * W;
      const f = fechas.reduce((a, b) => Math.abs(X(b) - mx) < Math.abs(X(a) - mx) ? b : a);
      cruz.setAttribute('x1', X(f)); cruz.setAttribute('x2', X(f)); cruz.style.display = '';
      series.forEach((s, i) => { const p = s.pts.find(q => q[0] === f); marcas[i].style.display = p ? '' : 'none'; if (p) { marcas[i].setAttribute('cx', X(f)); marcas[i].setAttribute('cy', Y(p[1])); } });
      verTip(ev, `<div class="sg-tip-t">${fmt(f)}/${f.slice(0, 4)}</div>` + series.map((s, i) => { const p = s.pts.find(q => q[0] === f); return p ? fila(col(i), s.nombre, `${num(p[1], 1)} % <small>(${p[2]} srv)</small>`) : ''; }).join(''));
    });
    hit.addEventListener('mouseleave', () => { cruz.style.display = 'none'; marcas.forEach(c => c.style.display = 'none'); ocultarTip(); });
    svg.appendChild(hit);
    box.innerHTML = ''; box.appendChild(svg);
    box.insertAdjacentHTML('beforeend', leyenda(series.map((s, i) => ({color: col(i), nombre: s.nombre, valor: num(s.pts[s.pts.length - 1][1], 1) + ' %'}))));
  }

  /* ---------- mosaico con tendencia (encabezado «Pulso de la flota») ---------- */
  // d: {titulo, valor, dec, suf, sub, estado: ok|warn|crit|info, icono, serie:[n…] (chispa) | anillo: 0–100, delta:{v, texto, bueno: 'sube'|'baja'}, href}
  function mosaico(box, d) {
    const c = {ok: 'var(--sg-ok)', warn: 'var(--sg-warn)', crit: 'var(--sg-crit)', serio: 'var(--sg-serio)'}[d.estado] || 'var(--sg-1)';
    const ico = {ok: 'check-circle-fill', warn: 'exclamation-circle-fill', crit: 'x-octagon-fill', serio: 'exclamation-triangle-fill'}[d.estado];
    let delta = '';
    if (d.delta && d.delta.v != null) {
      const v = d.delta.v, bien = v === 0 || d.delta.bueno === 'neutro' ? null : (v > 0) === (d.delta.bueno !== 'baja');
      delta = `<span class="sg-mo-d ${bien === null ? '' : bien ? 'bien' : 'mal'}"><i class="bi bi-${v > 0 ? 'arrow-up-right' : v < 0 ? 'arrow-down-right' : 'dash'}"></i>${v > 0 ? '+' : ''}${num(v, d.delta.dec ?? 0)}${d.delta.suf || ''} <small>${esc(d.delta.texto || '')}</small></span>`;
    }
    const tag = d.href ? 'a' : 'div';
    box.innerHTML = `<${tag} class="sg-mo" ${d.href ? `href="${esc(d.href)}"` : ''} style="--c:${c}">
      <div class="sg-mo-t"><i class="bi bi-${esc(d.icono || 'activity')}"></i>${esc(d.titulo)}</div>
      <div class="sg-mo-v"><span data-sg-cuenta="${d.valor ?? 0}" data-sg-dec="${d.dec || 0}" data-sg-suf="${esc(d.suf || '')}">${d.valor == null ? '—' : num(d.valor, d.dec || 0) + (d.suf || '')}</span>
        ${ico ? `<i class="bi bi-${ico} sg-mo-e" title="${esc(d.estadoTxt || '')}"></i>` : ''}</div>
      <div class="sg-mo-s">${esc(d.sub || '')}</div>${delta}<div class="sg-mo-g"></div></${tag}>`;
    if (d.valor == null) box.querySelector('[data-sg-cuenta]').removeAttribute('data-sg-cuenta');
    const g = box.querySelector('.sg-mo-g');
    if (d.serie && d.serie.length > 1) {
      const W = 160, H = 44, mx = Math.max(...d.serie, 1), mn = Math.min(...d.serie, 0), n = d.serie.length;
      const X = i => i / (n - 1) * W, Y = v => H - 3 - (v - mn) / ((mx - mn) || 1) * (H - 8);
      const lin = d.serie.map((v, i) => (i ? 'L' : 'M') + X(i).toFixed(1) + ' ' + Y(v).toFixed(1)).join(''), gid = nid('c');
      const svg = el('svg', {viewBox: `0 0 ${W} ${H}`, preserveAspectRatio: 'none', class: 'sg-chispa', 'aria-hidden': 'true'});
      const lg = el('linearGradient', {id: gid, x1: 0, y1: 0, x2: 0, y2: 1});
      lg.appendChild(el('stop', {offset: '0%', 'stop-color': c, 'stop-opacity': .35})); lg.appendChild(el('stop', {offset: '100%', 'stop-color': c, 'stop-opacity': 0}));
      const defs = el('defs'); defs.appendChild(lg); svg.appendChild(defs);
      svg.appendChild(el('path', {d: lin + `L${W} ${H}L0 ${H}Z`, fill: `url(#${gid})`, class: 'sg-area'}));
      svg.appendChild(el('path', {d: lin, fill: 'none', stroke: c, 'stroke-width': 2, 'vector-effect': 'non-scaling-stroke', 'stroke-linejoin': 'round', pathLength: 1, class: 'sg-traza'}));
      g.appendChild(svg);
      if (d.serieTxt) g.title = d.serieTxt;
    } else if (d.anillo != null) {
      const a = Math.max(0, Math.min(100, d.anillo)), R = 17, L = 2 * Math.PI * R;
      const svg = el('svg', {viewBox: '0 0 44 44', class: 'sg-anillo', 'aria-hidden': 'true'});
      svg.appendChild(el('circle', {cx: 22, cy: 22, r: R, fill: 'none', stroke: 'var(--sg-pista)', 'stroke-width': 5}));
      svg.appendChild(el('circle', {cx: 22, cy: 22, r: R, fill: 'none', stroke: c, 'stroke-width': 5, 'stroke-linecap': 'round', transform: 'rotate(-90 22 22)',
        'stroke-dasharray': `${(L * a / 100).toFixed(1)} ${L.toFixed(1)}`, class: 'sg-anillo-v', style: `--L:${L.toFixed(1)}`}));
      g.appendChild(svg); g.classList.add('sg-mo-g-anillo');
    }
    contarTodo(box);
  }


  /* ---------- sankey (cadena de consumo / moño de impacto) ---------- */
  // d: {nodos:[{id,l,col,c,h}], ligas:[{s,t,v}], cols:[títulos], unidad, leyenda:[{nombre,color}], alto}
  // Al pasar el mouse por un punto se ilumina toda su cadena (hacia atrás y hacia adelante); clic abre su detalle.
  function sankey(box, d) {
    const N = d.nodos || [], L = (d.ligas || []).filter(l => l.v > 0);
    if (!N.length || !L.length) return vacio(box, d.vacio);
    const por = Object.fromEntries(N.map(n => [n.id, {...n, href: n.h, h: 0, ent: [], sal: [], v: 0}]));
    L.forEach(l => { if (por[l.s] && por[l.t]) { por[l.s].sal.push(l); por[l.t].ent.push(l); } });
    const nodos = Object.values(por).filter(n => n.ent.length || n.sal.length);
    nodos.forEach(n => n.v = Math.max(n.ent.reduce((a, l) => a + l.v, 0), n.sal.reduce((a, l) => a + l.v, 0)));
    const nc = Math.max(...nodos.map(n => n.col)) + 1, cols = Array.from({length: nc}, () => []);
    nodos.forEach(n => cols[n.col].push(n));
    const otros = n => /:_$/.test(n.id);
    cols.forEach(c => c.sort((a, b) => (otros(a) - otros(b)) || (b.v - a.v)));
    const unidad = d.unidad || 'flujos';
    const W = Math.max(520, box.clientWidth || 900), maxK = Math.max(...cols.map(c => c.length)), gap = 10;
    const H = d.alto || Math.max(280, Math.min(640, maxK * 40 + 40)), m = {t: 34, r: 8, b: 6, l: 8}, iw = W - m.l - m.r, ih = H - m.t - m.b, nw = 12;
    const ky = Math.min(...cols.map(c => (ih - gap * (c.length - 1)) / c.reduce((a, n) => a + n.v, 0)));
    const xCol = i => m.l + (nc === 1 ? 0 : i * (iw - nw) / (nc - 1));
    cols.forEach(c => { const alto = c.reduce((a, n) => a + Math.max(3, n.v * ky), 0) + gap * (c.length - 1); let y = m.t + (ih - alto) / 2;
      c.forEach(n => { n.x = xCol(n.col); n.y = y; n.h = Math.max(3, n.v * ky); y += n.h + gap; }); });
    // orden de las bandas dentro de cada punto: según la altura del otro extremo, para que no se crucen de más
    nodos.forEach(n => { n.sal.sort((a, b) => por[a.t].y - por[b.t].y); n.ent.sort((a, b) => por[a.s].y - por[b.s].y);
      let o = 0; n.sal.forEach(l => { l.sy = n.y + o; o += l.v * ky; }); o = 0; n.ent.forEach(l => { l.ty = n.y + o; o += l.v * ky; }); });
    const svg = el('svg', {viewBox: `0 0 ${W} ${H}`, class: 'sg-svg sg-sk', role: 'img', 'aria-label': d.titulo || ''});
    (d.cols || []).forEach((t, i) => { if (i < nc) svg.appendChild(el('text', {x: i === 0 ? xCol(i) : i === nc - 1 ? xCol(i) + nw : xCol(i) + nw / 2, y: 12,
      'text-anchor': i === 0 ? 'start' : i === nc - 1 ? 'end' : 'middle', class: 'sg-sk-c'}, t)); });
    const gL = el('g'), gN = el('g'); svg.appendChild(gL); svg.appendChild(gN);
    // la banda lleva el color de la función de quien la abre; si ese punto es neutro (servicio, el propio servidor), el de quien la recibe
    const neutro = n => ['var(--sg-tinta2)', 'var(--sg-tinta)', 'var(--sg-neutro)'].includes(n.c);
    const vis = L.filter(l => por[l.s]?.x != null && por[l.t]?.x != null);
    vis.forEach(l => {
      const a = por[l.s], b = por[l.t], x0 = a.x + nw, x1 = b.x, h = Math.max(1, l.v * ky), xm = (x0 + x1) / 2;
      const p = el('path', {d: `M${x0} ${l.sy}C${xm} ${l.sy} ${xm} ${l.ty} ${x1} ${l.ty}L${x1} ${l.ty + h}C${xm} ${l.ty + h} ${xm} ${l.sy + h} ${x0} ${l.sy + h}Z`,
        fill: !neutro(a) ? a.c : !neutro(b) ? b.c : 'var(--sg-neutro)', class: 'sg-sk-l'});
      p.style.animationDelay = (a.col * 220 + 120) + 'ms';
      p.addEventListener('mousemove', ev => verTip(ev, `<div class="sg-tip-t">${esc(a.l)} → ${esc(b.l)}</div>` + fila(p.getAttribute('fill'), unidad, num(l.v))));
      p.addEventListener('mouseenter', () => resaltar(null, l)); p.addEventListener('mouseleave', () => { ocultarTip(); resaltar(); });
      l.el = p; gL.appendChild(p);
    });
    const ultima = nc - 1, maxc = Math.max(8, Math.floor(((iw - nw) / Math.max(1, nc - 1) - nw - 16) / 6.4));
    const corta = t => t.length > maxc ? t.slice(0, maxc - 1) + '…' : t;
    nodos.forEach(n => {
      const g = el('g', {class: 'sg-sk-n'}); g.style.animationDelay = (n.col * 220) + 'ms';
      g.appendChild(el('rect', {x: n.x, y: n.y, width: nw, height: n.h, rx: 3, fill: n.c, style: `color:${n.c}`}));
      // el único punto de una columna de en medio (el servidor del moño) lleva su nombre arriba, grande
      const solo = cols[n.col].length === 1 && n.col > 0 && n.col < ultima, der = n.col !== ultima;
      const t = solo ? el('text', {x: n.x + nw / 2, y: Math.max(24, n.y - 8), 'text-anchor': 'middle', class: 'sg-sk-t sg-sk-yo'})
                     : el('text', {x: der ? n.x + nw + 6 : n.x - 6, y: n.y + n.h / 2 + 4, 'text-anchor': der ? 'start' : 'end', class: 'sg-sk-t'});
      t.appendChild(el('tspan', {}, corta(n.l))); t.appendChild(el('tspan', {class: 'sg-sk-v', dx: 5}, num(n.v)));
      g.appendChild(t);
      g.addEventListener('mousemove', ev => verTip(ev, `<div class="sg-tip-t">${esc(n.l)}</div>` + (n.ent.length ? fila(n.c, 'Le llegan', num(n.ent.reduce((a, l) => a + l.v, 0)) + ' ' + unidad) : '')
        + (n.sal.length ? fila(n.c, 'Salen', num(n.sal.reduce((a, l) => a + l.v, 0)) + ' ' + unidad) : '') + (n.href ? '<div class="sg-tip-n">Clic para ver su impacto</div>' : '')));
      g.addEventListener('mouseenter', () => resaltar(n)); g.addEventListener('mouseleave', () => { ocultarTip(); resaltar(); });
      if (n.href) { g.style.cursor = 'pointer'; g.addEventListener('click', () => location = n.href); }
      n.el = g; gN.appendChild(g);
    });
    // toda la cadena del punto: hacia atrás por lo que le llega y hacia adelante por lo que sale
    function resaltar(n, l1) {
      if (!n && !l1) { svg.classList.remove('sg-sk-foco'); vis.forEach(l => l.el.classList.remove('on')); nodos.forEach(x => x.el.classList.remove('on')); return; }
      const ls = new Set(), ns = new Set();
      const atras = x => x.ent.forEach(l => { if (!ls.has(l)) { ls.add(l); ns.add(por[l.s]); atras(por[l.s]); } });
      const adelante = x => x.sal.forEach(l => { if (!ls.has(l)) { ls.add(l); ns.add(por[l.t]); adelante(por[l.t]); } });
      if (n) { ns.add(n); atras(n); adelante(n); } else { ls.add(l1); ns.add(por[l1.s]); ns.add(por[l1.t]); }
      svg.classList.add('sg-sk-foco'); vis.forEach(l => l.el.classList.toggle('on', ls.has(l))); nodos.forEach(x => x.el.classList.toggle('on', ns.has(x)));
    }
    box.innerHTML = ''; box.appendChild(svg);
    if (d.leyenda) box.insertAdjacentHTML('beforeend', leyenda(d.leyenda));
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
    if (tipo === 'sankey') { const n = Object.fromEntries(d.nodos.map(x => [x.id, x.l])); return t(['De', 'A', d.unidad || 'Flujos'], d.ligas.map(l => [n[l.s], n[l.t], num(l.v)])); }
    if (tipo === 'medidor') return t(['Promedio', 'Meta'], [[num(d.valor ?? 0, 1) + ' %', (d.meta || '—') + ' %']]);
    return '';
  }

  const TIPOS = {dona, medidor, tramos, barrasH, columnas, lineas, mosaico, sankey};
  // Se dibuja cuando la tarjeta entra a la pantalla, para que la animación se vea (las de abajo esperan al scroll)
  const vigia = 'IntersectionObserver' in window ? new IntersectionObserver(es => es.forEach(e => {
    if (e.isIntersecting) { vigia.unobserve(e.target); e.target._sgPintar?.(); }
  }), {rootMargin: '0px 0px -40px 0px'}) : null;
  function montar(box, tipo, d) {
    // solo la primera vez se anima; al redibujar por tamaño o por tema sale directo
    const pintar = () => { if (box.classList.contains('sg-listo')) box.classList.add('sg-quieto'); TIPOS[tipo](box, d); box.classList.add('sg-listo'); };
    box._sg = {tipo, d}; box._sgPintar = pintar;
    if (vigia && !quieto()) vigia.observe(box); else pintar();
    if (['columnas', 'lineas', 'sankey'].includes(tipo) && 'ResizeObserver' in window) { let w = box.clientWidth; new ResizeObserver(() => { if (box.classList.contains('sg-listo') && Math.abs(box.clientWidth - w) > 20) { w = box.clientWidth; pintar(); } }).observe(box); }
    new MutationObserver(() => { if (box.classList.contains('sg-listo')) pintar(); }).observe(document.documentElement, {attributes: true, attributeFilter: ['data-bs-theme']});
  }
  document.addEventListener('click', e => {
    const b = e.target.closest('[data-sg-tabla]'); if (!b) return;
    const box = document.getElementById(b.dataset.sgTabla), sg = box?._sg; if (!sg) return;
    const ya = box.nextElementSibling?.classList.contains('sg-tablaw');
    if (ya) { box.nextElementSibling.remove(); box.hidden = false; b.classList.remove('active'); return; }
    box.insertAdjacentHTML('afterend', `<div class="sg-tablaw">${tabla(sg.tipo, sg.d)}</div>`); box.hidden = true; b.classList.add('active');
  });
  /* ---------- contadores .sg-kpi de todas las páginas ---------- */
  // Toman el color de su ícono (acento, degradado y sombra) y su número cuenta hacia arriba al aparecer
  const colorKpi = () => document.querySelectorAll('.sg-kpi').forEach(k => { const ic = k.querySelector('.ico'); if (ic) k.style.setProperty('--c', getComputedStyle(ic).color); });
  function kpis() {
    document.querySelectorAll('.sg-kpi:not([data-sg-k])').forEach(k => {
      k.dataset.sgK = 1;
      const v = k.querySelector('.v'); if (!v || v.children.length) return;
      const m = /^\s*(\d{1,3}(?:,\d{3})*|\d+)(\.\d+)?(\s*%?)\s*$/.exec(v.textContent); if (!m) return;
      v.dataset.sgCuenta = parseFloat((m[1] + (m[2] || '')).replace(/,/g, '')); v.dataset.sgDec = m[2] ? m[2].length - 1 : 0; v.dataset.sgSuf = m[3] || '';
    });
    colorKpi(); contarTodo();
  }
  document.addEventListener('DOMContentLoaded', () => {
    kpis();
    new MutationObserver(colorKpi).observe(document.documentElement, {attributes: true, attributeFilter: ['data-bs-theme']});
  });
  window.SG = {montar, contar: contarTodo};
})();
