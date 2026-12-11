/* Shikata · mapa de relaciones (grafo de puntos con fuerzas, estilo vista gráfica de Obsidian). Sin librerías.
   Canvas + simulación propia: resortes en las ligas, repulsión Barnes-Hut entre nodos y una gravedad suave al centro.
   Rueda = zoom, arrastrar fondo = mover, arrastrar punto = acomodarlo, pasar el mouse = resaltar vecinos, clic = fijar y ver detalle. */
(() => {
  const css = v => getComputedStyle(document.documentElement).getPropertyValue(v).trim();
  const esc = t => String(t ?? '').replace(/[&<>"]/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;'}[c]));
  const resolver = c => { const m = /^var\((--[\w-]+)\)$/.exec(c || ''); return m ? css(m[1]) : c; };

  function montar(box, datos, opc) {
    const cv = document.createElement('canvas'), ctx = cv.getContext('2d');
    box.innerHTML = ''; box.appendChild(cv); box.style.position = 'relative';
    const N = datos.nodos.map(n => ({...n})), idx = new Map(N.map((n, i) => [n.id, i]));
    const L = datos.ligas.map(([a, b, m]) => ({s: N[idx.get(a)], t: N[idx.get(b)], m})).filter(l => l.s && l.t);
    const dirigido = !!opc.dirigido, vMax = Math.max(1, ...L.map(l => l.m?.v || 1));
    const grosor = l => dirigido ? .8 + 2.2 * Math.log1p(l.m?.v || 1) / Math.log1p(vMax) : 1;
    const vec = new Map(N.map(n => [n, new Set()]));
    L.forEach(l => { vec.get(l.s).add(l.t); vec.get(l.t).add(l.s); });
    N.forEach((n, i) => { const a = i * 2.39996, r = 12 * Math.sqrt(i + 1); n.x = r * Math.cos(a); n.y = r * Math.sin(a); n.vx = n.vy = 0; n.r = n.t === 'srv' ? 3 + Math.min(4, Math.sqrt(n.k)) : 4 + Math.min(12, Math.sqrt(n.k) * 1.6); });

    const orden = [...N].sort((a, b) => (a.t === 'srv') - (b.t === 'srv') || b.k - a.k);
    // Flujo animado: puntitos que viajan de origen a destino. Traza: «seguir el flujo» salto por salto desde un punto.
    const quieto = matchMedia('(prefers-reduced-motion: reduce)').matches;
    let particulas = false, traza = null, futuro = !!opc.futuro;
    // Paleta neón del modo futuro (por tipo); en modo vulnerabilidades/healthcheck mandan los colores de estado
    const NEON = {abap: '#38bdf8', java: '#fb923c', bd: '#34d399', web: '#facc15', arch: '#f472b6', otro: '#94a3b8', srv: '#38bdf8', ext: '#8b9bb8', esx: '#fb923c', clu: '#34d399', sw: '#facc15', ubi: '#f472b6', app: '#c084fc'};   // traza = {origen, dir: 'sale'|'entra', t0, nivel: Map(liga → salto), alcanza: Map(nodo → salto), max}
    const PASO = 900;                        // ms que tarda en «llenarse» cada salto
    L.forEach((l, i) => { l.off = (i * .6180339) % 1; });
    const pocosHubs = N.filter(n => n.t !== 'srv').length <= 60;
    let W = 0, H = 0, autoAjuste = true, dpr = 1, vista = {x: 0, y: 0, k: 1}, alpha = 1, hover = null, fijo = null, arr = null, busca = null, modo = opc.modo || 'tipo', pausa = false, colores = {};
    const tipos = opc.tipos, est = opc.estados;
    const leerColores = () => { colores = {}; for (const k in tipos) colores['t:' + k] = resolver(tipos[k][1]); for (const m in est) for (const k in est[m]) colores[m + ':' + k] = resolver(est[m][k][1]);
      colores.liga = css('--sg-eje') || '#999'; colores.tinta = css('--sg-tinta') || '#222'; colores.tinta2 = css('--sg-tinta2') || '#666'; colores.sup = css('--sg-sup') || '#fff'; colores.neutro = css('--sg-neutro') || '#aaa'; };
    const color = n => modo !== 'tipo' && n.t === 'srv' ? (colores[modo + ':' + (n[modo] ?? '_')] || colores.neutro) : (futuro ? NEON[n.c] || NEON[n.t] || '#38bdf8' : colores['t:' + (n.c && tipos[n.c] ? n.c : n.t)]);

    /* ---------- simulación ---------- */
    function quad(ns) {
      let x0 = Infinity, y0 = Infinity, x1 = -Infinity, y1 = -Infinity;
      for (const n of ns) { if (n.x < x0) x0 = n.x; if (n.y < y0) y0 = n.y; if (n.x > x1) x1 = n.x; if (n.y > y1) y1 = n.y; }
      const s = Math.max(x1 - x0, y1 - y0) + 1;
      const hoja = (x, y, s) => ({x, y, s, m: 0, cx: 0, cy: 0, h: null, n: null});
      const hijo = (q, n, d) => { const h = q.s / 2, i = (n.x >= q.x + h ? 1 : 0) + (n.y >= q.y + h ? 2 : 0);
        q.h[i] ??= hoja(q.x + (i & 1 ? h : 0), q.y + (i & 2 ? h : 0), h); meter(q.h[i], n, d + 1); };
      const meter = (q, n, d) => {
        if (!q.m && !q.h) { q.n = n; q.m = 1; q.cx = n.x; q.cy = n.y; return; }
        q.cx = (q.cx * q.m + n.x) / (q.m + 1); q.cy = (q.cy * q.m + n.y) / (q.m + 1); q.m++;
        if (d >= 40) return;                       // puntos encimados: se quedan como masa de esta hoja
        if (!q.h) { q.h = [null, null, null, null]; const o = q.n; q.n = null; hijo(q, o, d); }
        hijo(q, n, d);
      };
      const raiz = hoja(x0, y0, s);
      for (const n of ns) meter(raiz, n, 0);
      return raiz;
    }
    function repeler(q, n, fuerza) {
      if (!q || !q.m || q.n === n) return;
      const dx = q.cx - n.x, dy = q.cy - n.y, d2 = dx * dx + dy * dy + .01;
      if (!q.h || (q.s * q.s) / d2 < .64) {   // θ = 0.8
        const f = fuerza * q.m / d2; n.vx -= dx * f; n.vy -= dy * f; return;
      }
      for (const h of q.h) repeler(h, n, fuerza);
    }
    function paso() {
      const q = quad(N), fr = -32 * alpha;
      for (const n of N) repeler(q, n, -fr);
      for (const l of L) {
        const dx = l.t.x - l.s.x, dy = l.t.y - l.s.y, d = Math.sqrt(dx * dx + dy * dy) || 1;
        const largo = (dirigido ? 45 : 18) + l.s.r + l.t.r, ks = .5 / Math.min(vec.get(l.s).size, vec.get(l.t).size), f = (d - largo) / d * alpha * ks;
        const bs = vec.get(l.s).size / (vec.get(l.s).size + vec.get(l.t).size);
        l.t.vx -= dx * f * bs; l.t.vy -= dy * f * bs; l.s.vx += dx * f * (1 - bs); l.s.vy += dy * f * (1 - bs);
      }
      for (const n of N) {
        n.vx -= n.x * .012 * alpha; n.vy -= n.y * .012 * alpha;
        if (n.fx != null) { n.x = n.fx; n.y = n.fy; n.vx = n.vy = 0; continue; }
        n.vx *= .6; n.vy *= .6; n.x += n.vx; n.y += n.vy;
      }
      alpha += (0 - alpha) * .0228;
    }

    /* ---------- dibujo ---------- */
    // Liga con punta de flecha en el destino (origen → destino = quién abre la conexión → quién la atiende)
    function flecha(l, w) {
      const dx = l.t.x - l.s.x, dy = l.t.y - l.s.y, d = Math.hypot(dx, dy) || 1, ux = dx / d, uy = dy / d;
      const tam = Math.max(5, 3 + w * 2) / Math.max(.6, vista.k), x2 = l.t.x - ux * (l.t.r + 1.5 / vista.k), y2 = l.t.y - uy * (l.t.r + 1.5 / vista.k);
      ctx.lineWidth = w / vista.k; ctx.beginPath(); ctx.moveTo(l.s.x + ux * l.s.r, l.s.y + uy * l.s.r); ctx.lineTo(x2 - ux * tam * .8, y2 - uy * tam * .8); ctx.stroke();
      ctx.beginPath(); ctx.moveTo(x2, y2); ctx.lineTo(x2 - ux * tam - uy * tam * .45, y2 - uy * tam + ux * tam * .45); ctx.lineTo(x2 - ux * tam + uy * tam * .45, y2 - uy * tam - ux * tam * .45); ctx.closePath(); ctx.fill();
    }
    const aPantalla = n => [n.x * vista.k + vista.x, n.y * vista.k + vista.y];
    function dibujar() {
      const ahora = performance.now();
      ctx.setTransform(dpr, 0, 0, dpr, 0, 0); ctx.clearRect(0, 0, W, H);
      if (futuro) fondo(ahora);
      ctx.translate(vista.x, vista.y); ctx.scale(vista.k, vista.k);
      const foco = fijo || hover, cerca = foco ? vec.get(foco) : null, enc = busca;
      const tenue = n => traza ? !traza.alcanza.has(n) : (foco && n !== foco && !cerca.has(n)) || (enc && !enc.has(n));
      ctx.lineWidth = 1 / vista.k;
      ctx.strokeStyle = colores.liga; ctx.fillStyle = colores.liga; ctx.globalAlpha = traza ? .08 : foco || enc ? .12 : (dirigido ? .6 : .45);
      if (futuro) { const a0 = ctx.globalAlpha; ctx.globalCompositeOperation = 'lighter'; for (const l of L) { if (foco && !traza && (l.s === foco || l.t === foco)) continue; neon(l, a0); } ctx.globalCompositeOperation = 'source-over'; }
      else if (!dirigido) { ctx.beginPath(); for (const l of L) { if (foco && (l.s === foco || l.t === foco)) continue; ctx.moveTo(l.s.x, l.s.y); ctx.lineTo(l.t.x, l.t.y); } ctx.stroke(); }
      else for (const l of L) { if (foco && (l.s === foco || l.t === foco)) continue; flecha(l, grosor(l)); }
      if (foco && !traza) { ctx.globalAlpha = .9; ctx.strokeStyle = color(foco); ctx.fillStyle = color(foco); ctx.lineWidth = 1.6 / vista.k;
        if (futuro) { ctx.globalCompositeOperation = 'lighter'; for (const l of L) if (l.s === foco || l.t === foco) neon(l, 1, 1.8); ctx.globalCompositeOperation = 'source-over'; }
        else if (!dirigido) { ctx.beginPath(); for (const m of cerca) { ctx.moveTo(foco.x, foco.y); ctx.lineTo(m.x, m.y); } ctx.stroke(); }
        else for (const l of L) if (l.s === foco || l.t === foco) flecha(l, grosor(l) + .6); }
      if (traza) dibujarTraza(ahora);
      else if (particulas && dirigido) {
        if (futuro) { ctx.globalCompositeOperation = 'lighter'; for (const l of L) { const v = !(foco || enc) || (foco && (l.s === foco || l.t === foco)); cometas(l, ahora, v ? 1 : .15, color(l.s)); } ctx.globalCompositeOperation = 'source-over'; }
        else { ctx.fillStyle = colores.tinta2; for (const l of L) { const v = !(foco || enc) || (foco && (l.s === foco || l.t === foco)); ctx.globalAlpha = v ? .85 : .12; puntos(l, ahora, 1); } } }
      for (const n of N) {
        ctx.globalAlpha = tenue(n) || (traza && !traza.alcanza.has(n)) ? .15 : 1;
        if (futuro) { nodoNeon(n, n === foco, ahora); continue; }
        ctx.beginPath(); ctx.arc(n.x, n.y, n.r, 0, Math.PI * 2); ctx.fillStyle = color(n); ctx.fill();
        if (n.prod && n.t === 'srv' && n.r * vista.k >= 2.5) { ctx.lineWidth = Math.min(1.2, .25 * n.r * vista.k) / vista.k; ctx.strokeStyle = colores.tinta; ctx.stroke(); }
        if (n === foco) { ctx.lineWidth = 2 / vista.k; ctx.strokeStyle = colores.sup; ctx.stroke(); ctx.beginPath(); ctx.arc(n.x, n.y, n.r + 3 / vista.k, 0, Math.PI * 2); ctx.strokeStyle = color(n); ctx.stroke(); }
      }
      ctx.setTransform(dpr, 0, 0, dpr, 0, 0); ctx.font = futuro ? '600 10px ui-monospace, SFMono-Regular, Consolas, monospace' : '11px Inter, system-ui, sans-serif'; ctx.textAlign = 'center'; ctx.lineJoin = 'round';
      const puestos = [], porTam = foco ? [foco, ...orden.filter(n => n !== foco)] : orden;
      for (const n of porTam) {
        const ver = (traza && traza.alcanza.has(n) && traza.alcanza.size < 80) || n === foco || (cerca && cerca.has(n) && (cerca.size < 60 || n.t !== 'srv')) || (enc && enc.has(n) && enc.size < 80)
                 || (!foco && !enc && (n.t !== 'srv' ? (pocosHubs || n.k >= 8 || vista.k * n.r > 5) : vista.k > 2.2));
        if (!ver || (tenue(n) && n !== foco)) continue;
        const [x, y] = aPantalla(n), yy = y + n.r * vista.k + 12;
        if (x < -50 || x > W + 50 || y < -20 || y > H + 20) continue;
        const w = ctx.measureText(n.l).width / 2 + 2, caja = [x - w, yy - 11, x + w, yy + 3];
        if (n !== foco && puestos.some(p => p[0] < caja[2] && caja[0] < p[2] && p[1] < caja[3] && caja[1] < p[3])) continue;
        puestos.push(caja);
        ctx.globalAlpha = 1;
        if (futuro) { const tx = n.l.toUpperCase(); ctx.lineWidth = 3; ctx.strokeStyle = 'rgba(3,7,18,.85)'; ctx.strokeText(tx, x, yy);
          ctx.shadowColor = color(n); ctx.shadowBlur = n === foco ? 10 : 5; ctx.fillStyle = n === foco ? '#ffffff' : '#bae6fd'; ctx.fillText(tx, x, yy); ctx.shadowBlur = 0; continue; }
        ctx.lineWidth = 3; ctx.strokeStyle = colores.sup; ctx.strokeText(n.l, x, yy);
        ctx.fillStyle = n.t === 'srv' ? colores.tinta2 : colores.tinta; ctx.fillText(n.l, x, yy);
      }
      ctx.globalAlpha = 1;
    }

    /* ---------- estilo futuro ---------- */
    const hexA = (hex, a) => { const h = hex.replace('#', ''), n = parseInt(h.length === 3 ? h.replace(/./g, c => c + c) : h, 16); return `rgba(${n >> 16 & 255},${n >> 8 & 255},${n & 255},${a})`; };
    const aHex = c => c.startsWith('#') ? c : (c.startsWith('rgb') ? '#' + c.match(/\d+/g).slice(0, 3).map(x => (+x).toString(16).padStart(2, '0')).join('') : '#38bdf8');
    function fondo(ahora) {
      const g = ctx.createRadialGradient(W * .5, H * .45, 0, W * .5, H * .5, Math.max(W, H) * .75);
      g.addColorStop(0, '#0b1a33'); g.addColorStop(.55, '#060d1d'); g.addColorStop(1, '#02050c');
      ctx.fillStyle = g; ctx.fillRect(0, 0, W, H);
      // rejilla de puntos que se mueve con el paneo (paralaje)
      const s = 28, ox = ((vista.x * .5) % s + s) % s, oy = ((vista.y * .5) % s + s) % s;
      ctx.fillStyle = 'rgba(56,189,248,.13)';
      ctx.beginPath(); for (let x = ox; x < W; x += s) for (let y = oy; y < H; y += s) { ctx.moveTo(x + .9, y); ctx.arc(x, y, .9, 0, Math.PI * 2); } ctx.fill();
      // anillos de radar desde el centro
      ctx.strokeStyle = 'rgba(56,189,248,.05)'; ctx.lineWidth = 1;
      for (let r = 120; r < Math.max(W, H); r += 120) { ctx.beginPath(); ctx.arc(W / 2, H / 2, r, 0, Math.PI * 2); ctx.stroke(); }
      // línea de escaneo que baja cada 7 s
      if (!quieto) { const y = (ahora / 7000 % 1) * (H + 120) - 60, b = ctx.createLinearGradient(0, y - 60, 0, y + 4);
        b.addColorStop(0, 'rgba(56,189,248,0)'); b.addColorStop(1, 'rgba(56,189,248,.09)'); ctx.fillStyle = b; ctx.fillRect(0, y - 60, W, 64);
        ctx.fillStyle = 'rgba(125,211,252,.25)'; ctx.fillRect(0, y + 3, W, 1); }
    }
    // Liga de luz: halo ancho tenue + hilo brillante, con degradado del color del origen al del destino
    function neon(l, alfa = 1, extra = 1) {
      const c1 = aHex(color(l.s)), c2 = aHex(color(l.t)), w = grosor(l) * extra;
      if (muchas && extra === 1) {
        ctx.globalAlpha = 1; ctx.strokeStyle = hexA(c1, .35 * alfa); ctx.fillStyle = hexA(c2, .5 * alfa);
        if (dirigido) flecha(l, Math.max(.6, w * .55)); else { ctx.lineWidth = Math.max(.6, w * .6) / vista.k; ctx.beginPath(); ctx.moveTo(l.s.x, l.s.y); ctx.lineTo(l.t.x, l.t.y); ctx.stroke(); }
        return;
      }
      const g = ctx.createLinearGradient(l.s.x, l.s.y, l.t.x, l.t.y);
      g.addColorStop(0, hexA(c1, .9 * alfa)); g.addColorStop(1, hexA(c2, .9 * alfa));
      const gh = ctx.createLinearGradient(l.s.x, l.s.y, l.t.x, l.t.y);
      gh.addColorStop(0, hexA(c1, .10 * alfa)); gh.addColorStop(1, hexA(c2, .10 * alfa));
      ctx.globalAlpha = 1;
      ctx.strokeStyle = gh; ctx.fillStyle = gh; ctx.lineWidth = (w + 5) / vista.k;
      ctx.beginPath(); ctx.moveTo(l.s.x, l.s.y); ctx.lineTo(l.t.x, l.t.y); ctx.stroke();
      ctx.strokeStyle = g; ctx.fillStyle = hexA(c2, .9 * alfa);
      if (dirigido) flecha(l, Math.max(.6, w * .55)); else { ctx.lineWidth = Math.max(.6, w * .55) / vista.k; ctx.beginPath(); ctx.moveTo(l.s.x, l.s.y); ctx.lineTo(l.t.x, l.t.y); ctx.stroke(); }
    }
    // Cometas: cabeza brillante y estela que se desvanece, en el sentido de la comunicación
    function cometas(l, ahora, alfa, col, escala = 1) {
      const dx = l.t.x - l.s.x, dy = l.t.y - l.s.y, d = Math.hypot(dx, dy) || 1, ux = dx / d, uy = dy / d;
      const a = l.s.r, largo = Math.max(1, d - l.t.r - a), f = (l.m?.v || 1) / vMax;
      const n = Math.max(1, Math.min(5, Math.round(largo / 90 * (.6 + f)))), vel = 45 + 80 * f, cola = Math.min(largo * .35, 26 / Math.sqrt(vista.k));
      const r = Math.max(1.3 / vista.k, (1.1 + grosor(l) * .4) * escala / Math.max(.8, Math.sqrt(vista.k))), c = aHex(col);
      for (let i = 0; i < n; i++) {
        const q = ((ahora / 1000 * vel / largo) + i / n + l.off) % 1, p = a + q * largo;
        const hx = l.s.x + ux * p, hy = l.s.y + uy * p, tx = l.s.x + ux * Math.max(a, p - cola), ty = l.s.y + uy * Math.max(a, p - cola);
        const g = ctx.createLinearGradient(tx, ty, hx, hy); g.addColorStop(0, hexA(c, 0)); g.addColorStop(1, hexA(c, .85 * alfa));
        ctx.globalAlpha = 1; ctx.strokeStyle = g; ctx.lineWidth = r * 1.6; ctx.lineCap = 'round';
        ctx.beginPath(); ctx.moveTo(tx, ty); ctx.lineTo(hx, hy); ctx.stroke();
        ctx.fillStyle = hexA('#ffffff', .95 * alfa); ctx.beginPath(); ctx.arc(hx, hy, r * .75, 0, Math.PI * 2); ctx.fill();
      }
      ctx.lineCap = 'butt';
    }
    // Nodo de neón: halo, núcleo, punto blanco y, en los importantes, anillo de radar que gira
    const halos = new Map();
    const halo = c => {
      if (halos.has(c)) return halos.get(c);
      const S = 128, o = document.createElement('canvas'); o.width = o.height = S; const x = o.getContext('2d');
      const g = x.createRadialGradient(S / 2, S / 2, S * .05, S / 2, S / 2, S / 2);
      g.addColorStop(0, hexA(c, .55)); g.addColorStop(.4, hexA(c, .16)); g.addColorStop(1, hexA(c, 0));
      x.fillStyle = g; x.fillRect(0, 0, S, S); halos.set(c, o); return o;
    };
    const muchas = L.length > 220;   // con muchas ligas: sin degradados por liga (rendimiento)
    function nodoNeon(n, esFoco, ahora) {
      const c = aHex(color(n)), a = ctx.globalAlpha, R = n.r * (esFoco ? 3.6 : 2.8);
      if (!(N.length > 400 && n.t === 'srv' && !esFoco)) { ctx.globalCompositeOperation = 'lighter'; ctx.drawImage(halo(c), n.x - R, n.y - R, R * 2, R * 2); }
      ctx.globalCompositeOperation = 'source-over'; ctx.globalAlpha = 1;
      ctx.fillStyle = hexA(c, .95 * a); ctx.beginPath(); ctx.arc(n.x, n.y, n.r, 0, Math.PI * 2); ctx.fill();
      ctx.fillStyle = hexA('#ffffff', .85 * a); ctx.beginPath(); ctx.arc(n.x, n.y, Math.max(.8 / vista.k, n.r * .35), 0, Math.PI * 2); ctx.fill();
      if (n.prod && n.t === 'srv') { ctx.strokeStyle = hexA('#ffffff', .85 * a); ctx.lineWidth = 1.1 / vista.k; ctx.setLineDash([2 / vista.k, 1.5 / vista.k]); ctx.beginPath(); ctx.arc(n.x, n.y, n.r + 2 / vista.k, 0, Math.PI * 2); ctx.stroke(); ctx.setLineDash([]); }
      if ((n.k >= 4 || esFoco) && a > .5) {
        const giro = quieto ? 0 : ahora / (esFoco ? 600 : 1400) * (n.k % 2 ? 1 : -1);
        ctx.strokeStyle = hexA(c, esFoco ? .95 : .6); ctx.lineWidth = (esFoco ? 1.6 : 1) / vista.k;
        for (let i = 0; i < 3; i++) { const a0 = giro + i * Math.PI * 2 / 3; ctx.beginPath(); ctx.arc(n.x, n.y, n.r + 5 / vista.k, a0, a0 + Math.PI * .45); ctx.stroke(); }
      }
      ctx.globalAlpha = a;
    }
    // Puntitos sobre una liga: velocidad y cantidad según cuántas veces se vio (más tráfico = más puntitos y más rápidos)
    function puntos(l, ahora, escala, desde = 0, hasta = 1) {
      const dx = l.t.x - l.s.x, dy = l.t.y - l.s.y, d = Math.hypot(dx, dy) || 1, ux = dx / d, uy = dy / d;
      const a = l.s.r, b = d - l.t.r - 2 / vista.k, largo = Math.max(1, b - a);
      const f = (l.m?.v || 1) / vMax, n = Math.max(1, Math.min(6, Math.round(largo / 70 * (.6 + f)))), vel = 40 + 70 * f;   // unidades de mundo por segundo
      const r = Math.max(1.4 / vista.k, (1.3 + grosor(l) * .45) * escala / Math.max(.8, Math.sqrt(vista.k)));
      ctx.beginPath();
      for (let i = 0; i < n; i++) {
        const q = ((ahora / 1000 * vel / largo) + i / n + l.off) % 1;
        if (q < desde || q > hasta) continue;
        const x = l.s.x + ux * (a + q * largo), y = l.s.y + uy * (a + q * largo);
        ctx.moveTo(x + r, y); ctx.arc(x, y, r, 0, Math.PI * 2);
      }
      ctx.fill();
    }
    // «Seguir el flujo»: cada salto se llena como barra de progreso y luego corren los puntitos; el nodo alcanzado hace un pulso
    function dibujarTraza(ahora) {
      const acento = futuro ? '#ff3df0' : (resolver('var(--sg-2)') || '#f47230'), t = ahora - traza.t0;
      if (futuro) ctx.globalCompositeOperation = 'lighter';
      for (const [l, nv] of traza.nivel) {
        const p = Math.max(0, Math.min(1, (t - nv * PASO) / PASO)); if (!p) continue;
        const [s, e] = traza.dir === 'sale' ? [l.s, l.t] : [l.t, l.s];   // el «llenado» avanza en el sentido del recorrido
        const dx = e.x - s.x, dy = e.y - s.y, d = Math.hypot(dx, dy) || 1, ux = dx / d, uy = dy / d, a = s.r, b = d - e.r;
        ctx.globalAlpha = .25; ctx.strokeStyle = acento; ctx.fillStyle = acento; flecha(l, grosor(l) + 1.5);
        ctx.globalAlpha = 1; ctx.lineWidth = (grosor(l) + 1.8) / vista.k; ctx.lineCap = 'round';
        ctx.beginPath(); ctx.moveTo(s.x + ux * a, s.y + uy * a); ctx.lineTo(s.x + ux * (a + (b - a) * p), s.y + uy * (a + (b - a) * p)); ctx.stroke(); ctx.lineCap = 'butt';
        if (p >= 1) { if (futuro) cometas(l, ahora, 1, '#ff9ff8', 1.3); else { ctx.fillStyle = colores.sup; ctx.globalAlpha = .95; puntos(l, ahora, 1.15); } ctx.globalAlpha = 1; ctx.fillStyle = acento; ctx.strokeStyle = acento; flecha(l, grosor(l) + 1.5); }
      }
      for (const [n, nv] of traza.alcanza) {   // pulso cuando llega
        const q = (t - nv * PASO) / 700; if (q < 0 || q > 1) continue;
        ctx.globalAlpha = 1 - q; ctx.strokeStyle = acento; ctx.lineWidth = 2.5 / vista.k;
        ctx.beginPath(); ctx.arc(n.x, n.y, n.r + (4 + 14 * q) / vista.k, 0, Math.PI * 2); ctx.stroke();
      }
      ctx.globalAlpha = 1; ctx.globalCompositeOperation = 'source-over';
    }
    function armarTraza(n, dir, saltos = 6) {
      const nivel = new Map(), alcanza = new Map([[n, 0]]);
      let frente = [n];
      for (let s = 0; s < saltos && frente.length; s++) {
        const sig = [];
        for (const x of frente) for (const l of L) {
          const [de, a] = dir === 'sale' ? [l.s, l.t] : [l.t, l.s];
          if (de !== x || nivel.has(l)) continue;
          nivel.set(l, s);
          if (!alcanza.has(a)) { alcanza.set(a, s + 1); sig.push(a); }
        }
        frente = sig;
      }
      return {origen: n, dir, t0: performance.now(), nivel, alcanza, max: Math.max(0, ...alcanza.values())};
    }
    let corriendo = false;
    function ciclo() {
      if (!pausa && alpha > .004) { paso(); if (!pausa && alpha > .02) paso(); }
      if (autoAjuste && alpha < .03) { autoAjuste = false; ajustar(); }
      dibujar();
      if ((alpha > .004 && !pausa) || arr || ((particulas || traza || (futuro && !quieto)) && !document.hidden)) requestAnimationFrame(ciclo); else corriendo = false;
    }
    document.addEventListener('visibilitychange', () => { if (!document.hidden) animar(); });
    const animar = (a) => { if (a != null && !pausa) alpha = Math.max(alpha, a); if (!corriendo) { corriendo = true; requestAnimationFrame(ciclo); } };

    function medir() {
      dpr = devicePixelRatio || 1; W = box.clientWidth; H = box.clientHeight;
      cv.width = W * dpr; cv.height = H * dpr; cv.style.width = W + 'px'; cv.style.height = H + 'px';
      animar();
    }
    function ajustar() {
      if (!N.length) return;
      let x0 = Infinity, y0 = Infinity, x1 = -Infinity, y1 = -Infinity;
      for (const n of N) { x0 = Math.min(x0, n.x - n.r); y0 = Math.min(y0, n.y - n.r); x1 = Math.max(x1, n.x + n.r); y1 = Math.max(y1, n.y + n.r); }
      const k = Math.min(4, .9 * Math.min(W / (x1 - x0 || 1), H / (y1 - y0 || 1)));
      vista = {k, x: W / 2 - (x0 + x1) / 2 * k, y: H / 2 - (y0 + y1) / 2 * k}; animar();
    }

    /* ---------- interacción ---------- */
    const enMundo = ev => { const r = cv.getBoundingClientRect(); return [(ev.clientX - r.left - vista.x) / vista.k, (ev.clientY - r.top - vista.y) / vista.k]; };
    function pegado(ev) {
      const [x, y] = enMundo(ev); let mejor = null, md = Infinity;
      for (const n of N) { const d = Math.hypot(n.x - x, n.y - y); if (d < n.r + 4 / vista.k && d < md) { md = d; mejor = n; } }
      return mejor;
    }
    let tip;
    const verTip = (ev, n) => {
      if (!tip) { tip = document.createElement('div'); tip.className = 'sg-tip'; tip.setAttribute('role', 'status'); document.body.appendChild(tip); }
      if (!n) { tip.style.display = 'none'; return; }
      tip.innerHTML = `<div class="sg-tip-t">${esc(n.l)}</div><div class="sg-tip-f"><i style="background:${color(n)}"></i><span>${esc((tipos[n.t] || ['?'])[0])}${n.prod ? ' · PROD' : ''}</span><b>${vec.get(n).size} relación(es)</b></div>`
        + (n.d ? `<div class="sg-tip-n">${esc(n.d)}</div>` : '') + (n.so ? `<div class="sg-tip-n">${esc(n.so)}</div>` : '')
        + (modo !== 'tipo' && n.t === 'srv' ? `<div class="sg-tip-n">${esc(est[modo][n[modo] ?? '_']?.[0] ?? '')}</div>` : '');
      tip.style.display = 'block'; const r = tip.getBoundingClientRect();
      tip.style.left = (ev.clientX + 14 + r.width > innerWidth ? ev.clientX - r.width - 14 : ev.clientX + 14) + 'px';
      tip.style.top = (ev.clientY + 14 + r.height > innerHeight ? ev.clientY - r.height - 14 : ev.clientY + 14) + 'px';
    };
    let movio = false;
    cv.addEventListener('pointerdown', ev => {
      cv.setPointerCapture(ev.pointerId); movio = false;
      const n = pegado(ev);
      autoAjuste = false; arr = n ? {n} : {pan: true, x: ev.clientX - vista.x, y: ev.clientY - vista.y};
      if (n) { n.fx = n.x; n.fy = n.y; } animar();
    });
    cv.addEventListener('pointermove', ev => {
      if (arr) {
        movio = true; verTip(ev, null);
        if (arr.n) { const [x, y] = enMundo(ev); arr.n.fx = x; arr.n.fy = y; animar(.3); }
        else { vista.x = ev.clientX - arr.x; vista.y = ev.clientY - arr.y; animar(); }
        return;
      }
      const n = pegado(ev); if (n !== hover) { hover = n; cv.style.cursor = n ? 'pointer' : 'grab'; animar(); }
      verTip(ev, n);
    });
    cv.addEventListener('pointerup', ev => {
      if (arr?.n) { if (!ev.shiftKey) { arr.n.fx = arr.n.fy = null; } }
      if (!movio) { const n = pegado(ev); fijo = n && n !== fijo ? n : null; opc.alElegir?.(fijo, fijo ? [...vec.get(fijo)] : [], fijo ? L.filter(l => l.s === fijo || l.t === fijo) : []); }
      arr = null; animar();
    });
    cv.addEventListener('pointerleave', () => { hover = null; verTip(null, null); animar(); });
    cv.addEventListener('dblclick', ev => { const n = pegado(ev); if (n?.h) location = n.h; });
    cv.addEventListener('wheel', ev => {
      ev.preventDefault(); autoAjuste = false; const r = cv.getBoundingClientRect(), mx = ev.clientX - r.left, my = ev.clientY - r.top;
      const k = Math.max(.05, Math.min(12, vista.k * Math.exp(-ev.deltaY * .0015)));
      vista.x = mx - (mx - vista.x) * k / vista.k; vista.y = my - (my - vista.y) * k / vista.k; vista.k = k; animar();
    }, {passive: false});

    new ResizeObserver(medir).observe(box);
    new MutationObserver(() => { leerColores(); animar(); }).observe(document.documentElement, {attributes: true, attributeFilter: ['data-bs-theme']});
    leerColores(); medir();
    for (let i = 0; i < 200; i++) paso();   // arranque: que no se vea la explosión inicial
    ajustar();

    return {
      ajustar, animar: () => { pausa = false; animar(.5); },
      pausar: p => { pausa = p; animar(); },
      modo: m => { modo = m; animar(); },
      particulas: on => { particulas = !!on; animar(); return particulas; },
      futuro: on => { futuro = !!on; animar(); return futuro; },
      quieto,
      /** Seguir el flujo desde un punto: dir 'sale' (lo que consume, y lo que eso consume…) o 'entra' (de dónde le llega). Regresa los saltos para el panel. */
      trazar: (id, dir) => {
        if (!id) { traza = null; animar(); return null; }
        const n = N[idx.get(id)]; if (!n) return null;
        traza = armarTraza(n, dir); fijo = n; animar();
        const porSalto = []; for (const [x, s] of traza.alcanza) if (s) (porSalto[s - 1] ??= []).push(x);
        return {saltos: porSalto, ligas: [...traza.nivel.keys()], paso: PASO};
      },
      repetir: () => { if (traza) { traza.t0 = performance.now(); animar(); } },
      buscar: t => {
        t = (t || '').trim().toLowerCase();
        busca = t ? new Set(N.filter(n => n.l.toLowerCase().includes(t))) : null;
        if (busca && busca.size) { const v = [...busca], cx = v.reduce((a, n) => a + n.x, 0) / v.length, cy = v.reduce((a, n) => a + n.y, 0) / v.length;
          if (busca.size === 1) { fijo = v[0]; opc.alElegir?.(fijo, [...vec.get(fijo)], L.filter(l => l.s === fijo || l.t === fijo)); }
          vista.x = W / 2 - cx * vista.k; vista.y = H / 2 - cy * vista.k; }
        animar(); return busca ? busca.size : null;
      },
      elegir: id => { const n = N[idx.get(id)]; if (!n) return; fijo = n; vista.x = W / 2 - n.x * vista.k; vista.y = H / 2 - n.y * vista.k; opc.alElegir?.(n, [...vec.get(n)], L.filter(l => l.s === n || l.t === n)); animar(); },
    };
  }
  window.ShikataMapa = {montar};
})();
