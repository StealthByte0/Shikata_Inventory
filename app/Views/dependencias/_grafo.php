<?php
/* Mapa de comunicación (lo usan el mapa general y el de un servidor). Antes del require: $g (grafo), $alto (CSS) */
// Color de cada servidor = su función (lo que corre según Software descubierto). Categóricos en orden fijo; lo de fuera del inventario en gris
$tiposDep = ['abap' => ['SAP ABAP', 'var(--sg-1)'], 'java' => ['SAP Java', 'var(--sg-2)'], 'bd' => ['Base de datos', 'var(--sg-3)'], 'web' => ['Web y aplicaciones', 'var(--sg-4)'],
             'arch' => ['Archivos (NFS / SMB)', 'var(--sg-5)'], 'otro' => ['Otro o sin descubrir', 'var(--sg-tinta2)'], 'srv' => ['Servidor', 'var(--sg-1)'], 'ext' => ['Fuera del inventario', 'var(--sg-neutro)']];
$estDep = [
  'cve' => ['crit' => ['Con avisos críticos', 'var(--sg-crit)'], 'imp' => ['Con importantes', 'var(--sg-serio)'], 'mod' => ['Solo moderados o bajos', 'var(--sg-warn)'],
            'ok' => ['Sin avisos pendientes', 'var(--sg-ok)'], '_' => ['Sin escanear', 'var(--sg-neutro)']],
  'sal' => ['CRIT' => ['Crítico', 'var(--sg-crit)'], 'WARN' => ['Advertencia', 'var(--sg-warn)'], 'OK' => ['Sano', 'var(--sg-ok)'],
            'ERROR' => ['Sin healthcheck', 'var(--sg-neutro)'], '_' => ['Sin healthcheck', 'var(--sg-neutro)']],
];
?>
<?php
$nomN = array_column($g['nodos'], 'l', 'id');
$filasT = array_map(fn($l) => [$nomN[$l[0]] ?? $l[0], $nomN[$l[1]] ?? $l[1], implode(' | ', $l[2]['p']), $l[2]['v']], $g['ligas']);
usort($filasT, fn($a, $b) => $b[3] <=> $a[3]);
?>
<div class="row g-3 sg-pantalla" id="dZona">
  <div class="col-xl-9">
    <div class="atl-card">
      <div class="card-header d-flex flex-wrap align-items-center gap-2">
        <span><i class="bi bi-diagram-2 me-2"></i><?= e($tituloGrafo ?? 'Comunicación') ?></span>
        <small class="text-body-secondary" title="<?= number_format($g['flujos']) ?> flujos"><?= number_format(count($g['nodos'])) ?> puntos · <?= number_format(count($g['ligas'])) ?> flechas</small>
        <div class="ms-auto d-flex flex-wrap gap-2">
          <div class="input-group input-group-sm" style="width:190px"><span class="input-group-text"><i class="bi bi-search"></i></span>
            <input id="dBuscar" class="form-control" placeholder="Buscar servidor o IP…" aria-label="Buscar en el mapa"></div>
          <select id="dModo" class="form-select form-select-sm w-auto" aria-label="Color de los servidores">
            <option value="tipo">Color: por función</option><option value="cve">Color: vulnerabilidades</option><option value="sal">Color: healthcheck</option></select>
          <button class="btn btn-sm btn-outline-primary" id="dEstilo" title="Cambiar entre estilo futuro y clásico" aria-pressed="false"></button>
          <button class="btn btn-sm btn-outline-primary" id="dFlujo" title="Ver cómo fluyen las conexiones" aria-pressed="false"><i class="bi bi-wind me-1"></i>Flujo</button>
          <button class="btn btn-sm btn-outline-secondary" id="dAjustar" title="Ajustar: ver todo el diagrama"><i class="bi bi-aspect-ratio"></i></button>
          <button class="btn btn-sm btn-outline-secondary" id="dPausa" title="Pausar o reanudar el movimiento"><i class="bi bi-pause-fill"></i></button>
          <button class="btn btn-sm btn-outline-secondary" id="dTabla" title="Ver como tabla"><i class="bi bi-table"></i></button>
          <button class="btn btn-sm btn-outline-secondary" id="dPantalla" title="Pantalla completa" aria-pressed="false"><i class="bi bi-fullscreen"></i></button>
        </div>
      </div>
      <div id="dMapa" class="sg-pantalla-lienzo" style="height:<?= $alto ?? 'calc(100vh - 250px)' ?>;min-height:480px;cursor:grab;touch-action:none"></div>
      <div id="dMapaTabla" class="d-none p-3 sg-pantalla-tabla" style="max-height:<?= $alto ?? 'calc(100vh - 250px)' ?>;overflow:auto">
        <table class="table table-sm small"><thead><tr><th>Origen (cliente)</th><th>Destino (servicio)</th><th>Servicios · puerto · proceso</th><th class="text-end">Fotos</th></tr></thead><tbody>
          <?php foreach ($filasT as [$o, $d, $s, $v]): ?><tr><td><?= e($o) ?></td><td><?= e($d) ?></td><td class="text-body-secondary"><?= e($s) ?></td><td class="text-end"><?= (int) $v ?></td></tr><?php endforeach ?>
        </tbody></table>
      </div>
    </div>
  </div>
  <div class="col-xl-3">
    <div class="atl-card mb-3"><div class="card-header"><i class="bi bi-info-circle me-2"></i>Qué estás viendo</div>
      <div class="p-3 small">
        <p class="mb-2">Quién se conecta a quién, por qué puerto y con qué servicio. La flecha va de <b>quien abre la conexión</b> (el cliente) a <b>quien la atiende</b> (el servicio); los puntitos viajan en ese sentido. Más gruesa y más puntitos = se vio en más fotos.</p>
        <div id="dLey" class="sg-ley sg-ley-v mb-2"></div>
        <?= $infoGrafo ?? '' ?>
        <p class="text-body-secondary mb-0"><i class="bi bi-circle me-1" style="-webkit-text-stroke:1px"></i>Borde oscuro (en modo futuro, anillo blanco punteado) = producción. Rueda = zoom · arrastra el fondo para moverte · arrastra un punto para acomodarlo (con <kbd>Shift</kbd> se queda fijo) · clic = qué consume y quién lo consume, y <b>Seguir el flujo</b> · doble clic = análisis de impacto.</p>
      </div></div>
    <div class="atl-card"><div class="card-header"><i class="bi bi-cursor me-2"></i>Detalle</div>
      <div class="p-3 small" id="dDet"><span class="text-body-secondary">Haz clic en un punto para ver qué consume y quién lo consume, con puertos.</span></div></div>
  </div>
</div>
<?php ob_start() ?>
<script src="/assets/shikata-mapa.js?v=<?= @filemtime(BASE_PATH . '/public/assets/shikata-mapa.js') ?>"></script>
<script src="/assets/shikata-hud.js?v=<?= @filemtime(BASE_PATH . '/public/assets/shikata-hud.js') ?>"></script>
<script>
(() => {
  const datos = <?= json_encode(['nodos' => $g['nodos'], 'ligas' => $g['ligas']], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
  const tipos = <?= json_encode($tiposDep, JSON_UNESCAPED_UNICODE) ?>, estados = <?= json_encode($estDep, JSON_UNESCAPED_UNICODE) ?>;
  const $ = id => document.getElementById(id), esc = t => String(t ?? '').replace(/[&<>"]/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;'}[c]));
  const box = $('dMapa');
  if (!datos.nodos.length) {
    box.style.height = 'auto';
    box.innerHTML = '<div class="sg-vacio"><i class="bi bi-diagram-2"></i><div><?= e($vacioGrafo ?? 'Todavía no hay flujos. En «Servidores y corridas» marca servidores y dale «Tomar fotos de las conexiones».') ?></div></div>';
    return;
  }
  const ley = modo => {
    const c = {}; datos.nodos.forEach(n => { const k = modo !== 'tipo' && n.t === 'srv' ? estados[modo][n[modo] ?? '_'] : tipos[n.c && tipos[n.c] ? n.c : n.t]; const l = (modo !== 'tipo' && n.t === 'srv' ? 'Servidor: ' : '') + k[0]; c[l] = c[l] || [k[1], 0]; c[l][1]++; });
    const orden = l => { const i = Object.values(tipos).findIndex(v => l.endsWith(v[0])); return i < 0 ? 99 : i; };
    $('dLey').innerHTML = Object.entries(c).sort((x, y) => orden(x[0]) - orden(y[0])).map(([l, [col, v]]) => `<span><i style="background:${col}"></i>${esc(l)} <b>${v.toLocaleString('es-MX')}</b></span>`).join('');
  };
  const lista = (titulo, ico, ls, otro) => !ls.length ? '' : `<div class="fw-semibold mt-2"><i class="bi bi-${ico} me-1"></i>${titulo} <span class="badge text-bg-light border">${ls.length}</span></div><ul class="list-unstyled mb-0">`
    + ls.map(l => `<li class="mt-1"><a href="#" data-id="${esc(otro(l).id)}" class="text-decoration-none fw-semibold">${esc(otro(l).l)}</a>`
      + l.m.p.map(p => `<div class="text-body-secondary ms-2">${esc(p)}</div>`).join('') + '</li>').join('') + '</ul>';
  let enTraza = false;
  const m = ShikataMapa.montar(box, datos, {tipos, estados, dirigido: true, alElegir: (n, vec, ls) => {
    if (enTraza) { enTraza = false; m.trazar(null); }
    if (!n) { $('dDet').innerHTML = '<span class="text-body-secondary">Haz clic en un punto para ver qué consume y quién lo consume, con puertos.</span>'; return; }
    const sale = ls.filter(l => l.s === n), entra = ls.filter(l => l.t === n);
    $('dDet').innerHTML = `<div class="fw-semibold fs-6 text-body">${esc(n.l)}</div><div class="mb-1">${esc(tipos[n.c && tipos[n.c] ? n.c : n.t][0])}${n.prod ? ' · <span class="badge text-bg-danger">PROD</span>' : ''}${n.d ? '<br>' + esc(n.d) : ''}</div>`
      + `<div class="d-flex flex-wrap gap-1 my-1">`
      + (sale.length ? `<button class="btn btn-sm btn-primary" data-traza="sale" data-id="${esc(n.id)}"><i class="bi bi-play-fill me-1"></i>Seguir el flujo</button>` : '')
      + (entra.length ? `<button class="btn btn-sm btn-outline-primary" data-traza="entra" data-id="${esc(n.id)}"><i class="bi bi-skip-backward-fill me-1"></i>¿De dónde le llega?</button>` : '')
      + (n.h ? `<a class="btn btn-sm btn-outline-secondary" href="${esc(n.h)}"><i class="bi bi-bullseye me-1"></i>Impacto</a>` : '') + '</div>'
      + `<div style="max-height:46vh;overflow:auto">` + lista('Consume (sale)', 'box-arrow-right', sale, l => l.t) + lista('Lo consumen (entra)', 'box-arrow-in-left', entra, l => l.s) + '</div>';
  }});
  // «Seguir el flujo»: se llena salto por salto; el panel narra el recorrido
  const narrar = (id, dir) => {
    const r = m.trazar(id, dir); if (!r) return;
    enTraza = true;
    const nom = datos.nodos.find(x => x.id === id)?.l || id;
    const det = l => (l.m?.p || []).join(' · ');
    const lvl = new Map([[id, 0]]); r.saltos.forEach((ns, i) => ns.forEach(x => lvl.set(x.id, i + 1)));
    const porLiga = new Map(); r.ligas.forEach(l => { const [de, a] = dir === 'sale' ? [l.s.id, l.t.id] : [l.t.id, l.s.id];
      if (lvl.get(de) + 1 === lvl.get(a)) (porLiga.get(a) || porLiga.set(a, []).get(a)).push(l); });
    $('dDet').innerHTML = `<div class="fw-semibold fs-6 text-body">${esc(nom)}</div><div class="mb-2">${dir === 'sale' ? 'Lo que consume, y lo que eso consume…' : 'De dónde le llegan las conexiones, y de dónde les llegan a esos…'}</div>`
      + `<div class="d-flex gap-1 mb-2"><button class="btn btn-sm btn-outline-primary" data-rep="1"><i class="bi bi-arrow-repeat me-1"></i>Repetir</button>`
      + `<button class="btn btn-sm btn-outline-secondary" data-fin="1"><i class="bi bi-x-lg me-1"></i>Terminar</button></div>`
      + (r.saltos.length ? '' : '<div>No hay flujos en ese sentido.</div>')
      + `<div style="max-height:44vh;overflow:auto">` + r.saltos.map((ns, i) => `<div class="dSalto mt-2" style="opacity:0;transition:opacity .4s" data-s="${i}"><div class="fw-semibold text-body"><span class="badge rounded-pill me-1" style="background:var(--sg-2)">${i + 1}</span>${i ? 'Salto ' + (i + 1) : 'Directo'}</div>`
        + ns.map(x => `<div class="ms-3 mt-1"><a href="#" data-id="${esc(x.id)}" class="text-decoration-none">${esc(x.l)}</a>`
          + (porLiga.get(x.id) || []).map(l => `<div class="ms-2 small">${dir === 'sale' ? 'desde ' + esc(l.s.l) : 'hacia ' + esc(l.t.l)}: ${esc(det(l))}</div>`).join('') + '</div>').join('') + '</div>').join('') + '</div>';
    // los saltos aparecen en el panel al mismo ritmo que en el mapa
    $('dDet').querySelectorAll('.dSalto').forEach(el => setTimeout(() => el.style.opacity = 1, (Number(el.dataset.s) + 1) * r.paso));
    if (!m.quieto) { /* sin nada más: el mapa ya anima */ }
  };
  $('dDet').addEventListener('click', ev => {
    const b = ev.target.closest('[data-traza]'); if (b) { narrar(b.dataset.id, b.dataset.traza); return; }
    if (ev.target.closest('[data-rep]')) { m.repetir(); $('dDet').querySelectorAll('.dSalto').forEach(el => { el.style.opacity = 0; setTimeout(() => el.style.opacity = 1, (Number(el.dataset.s) + 1) * 900); }); return; }
    if (ev.target.closest('[data-fin]')) { enTraza = false; m.trazar(null); $('dDet').innerHTML = '<span class="text-body-secondary">Haz clic en un punto para ver qué consume y quién lo consume, con puertos.</span>'; return; }
    const a = ev.target.closest('a[data-id]'); if (a) { ev.preventDefault(); m.elegir(a.dataset.id); }
  });
  const flujo = on => { m.particulas(on); $('dFlujo').classList.toggle('active', on); $('dFlujo').setAttribute('aria-pressed', on); };
  $('dFlujo').addEventListener('click', () => flujo(!$('dFlujo').classList.contains('active')));
  flujo(!m.quieto);
  ShikataHud(box, m, {boton: 'dEstilo', titulo: 'NET//FLOW', nodos: datos.nodos.length, ligas: datos.ligas.length, pie: 'cliente ▸ servicio · tráfico observado'});
  ley('tipo');
  $('dModo').addEventListener('change', ev => { m.modo(ev.target.value); ley(ev.target.value); });
  $('dAjustar').addEventListener('click', () => m.ajustar());
  ShikataPantalla($('dZona'), 'dPantalla', () => m.ajustar());
  $('dTabla').addEventListener('click', () => { box.classList.toggle('d-none'); $('dMapaTabla').classList.toggle('d-none'); if (!box.classList.contains('d-none')) m.ajustar(); });
  let p = false; $('dPausa').addEventListener('click', ev => { p = !p; m.pausar(p); ev.currentTarget.innerHTML = `<i class="bi bi-${p ? 'play' : 'pause'}-fill"></i>`; if (!p) m.animar(); });
  let tb; $('dBuscar').addEventListener('input', ev => { clearTimeout(tb); tb = setTimeout(() => m.buscar(ev.target.value), 200); });
})();
</script>
<?php $scripts = ($scripts ?? '') . ob_get_clean() ?>
