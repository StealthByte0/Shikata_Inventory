<?php
use App\Services\Mapa;
/** @var string $vista @var array $f @var array $g */
$estados = [
  'cve' => ['crit' => ['Con avisos críticos', 'var(--sg-crit)'], 'imp' => ['Con importantes', 'var(--sg-serio)'], 'mod' => ['Solo moderados o bajos', 'var(--sg-warn)'],
            'ok' => ['Sin avisos pendientes', 'var(--sg-ok)'], '_' => ['Sin escanear', 'var(--sg-neutro)']],
  'sal' => ['CRIT' => ['Crítico', 'var(--sg-crit)'], 'WARN' => ['Advertencia', 'var(--sg-warn)'], 'OK' => ['Sano', 'var(--sg-ok)'],
            'ERROR' => ['Sin healthcheck o no se pudo revisar', 'var(--sg-neutro)'], '_' => ['Sin healthcheck o no se pudo revisar', 'var(--sg-neutro)']],
];
$cuenta = array_count_values(array_column($g['nodos'], 't'));
$q = fn(array $c) => '/mapa?' . http_build_query(array_filter(array_merge(['vista' => $vista, 'sitio' => $f['sitio'], 'cat' => $f['cat']], $c), fn($v) => $v !== ''));
$hubs = array_filter($g['nodos'], fn($n) => $n['t'] !== 'srv'); usort($hubs, fn($a, $b) => $b['k'] <=> $a['k']);
?>
<div class="d-flex flex-wrap align-items-center gap-2 mb-3">
  <ul class="nav nav-pills small">
    <?php foreach (Mapa::VISTAS as $k => [$t, $i]): ?>
      <li class="nav-item"><a class="nav-link py-1 <?= $k === $vista ? 'active' : '' ?>" href="<?= e($q(['vista' => $k, 'cat' => ''])) ?>"><i class="bi bi-<?= $i ?> me-1"></i><?= e($t) ?></a></li>
    <?php endforeach ?>
  </ul>
  <form class="d-flex flex-wrap gap-2 ms-auto" method="get" action="/mapa">
    <input type="hidden" name="vista" value="<?= e($vista) ?>">
    <select name="sitio" class="form-select form-select-sm w-auto" onchange="this.form.submit()" aria-label="Sitio">
      <option value="">Todos los sitios</option>
      <?php foreach ($g['sitios'] as $s): ?><option <?= $s === $f['sitio'] ? 'selected' : '' ?>><?= e($s) ?></option><?php endforeach ?>
    </select>
    <?php if ($vista === 'software'): ?>
      <select name="cat" class="form-select form-select-sm w-auto" onchange="this.form.submit()" aria-label="Tipo de software">
        <option value="">Todo, sin agentes</option>
        <?php foreach ($g['cats'] as $c): ?><option <?= $c === $f['cat'] ? 'selected' : '' ?>><?= e($c) ?></option><?php endforeach ?>
      </select>
    <?php endif ?>
  </form>
</div>

<div class="row g-3 sg-pantalla" id="mZona">
  <div class="col-xl-9">
    <div class="atl-card">
      <div class="card-header d-flex flex-wrap align-items-center gap-2">
        <span><i class="bi bi-share me-2"></i><?= e(Mapa::VISTAS[$vista][0]) ?></span>
        <small class="text-body-secondary"><?= number_format(count($g['nodos'])) ?> puntos · <?= number_format(count($g['ligas'])) ?> relaciones</small>
        <div class="ms-auto d-flex flex-wrap gap-2">
          <div class="input-group input-group-sm" style="width:220px"><span class="input-group-text"><i class="bi bi-search"></i></span>
            <input id="mBuscar" class="form-control" placeholder="Buscar servidor, host…" aria-label="Buscar en el mapa"></div>
          <select id="mModo" class="form-select form-select-sm w-auto" aria-label="Color de los servidores">
            <option value="tipo">Color: por tipo</option><option value="cve">Color: vulnerabilidades</option><option value="sal">Color: healthcheck</option>
          </select>
          <button class="btn btn-sm btn-outline-primary" id="mEstilo" title="Cambiar entre estilo futuro y clásico" aria-pressed="false"></button>
          <button class="btn btn-sm btn-outline-secondary" id="mAjustar" title="Ajustar: ver todo el diagrama"><i class="bi bi-aspect-ratio"></i></button>
          <button class="btn btn-sm btn-outline-secondary" id="mPausa" title="Pausar o reanudar el movimiento"><i class="bi bi-pause-fill"></i></button>
          <button class="btn btn-sm btn-outline-secondary" id="mTabla" title="Ver como tabla"><i class="bi bi-table"></i></button>
          <button class="btn btn-sm btn-outline-secondary" id="mPantalla" title="Pantalla completa" aria-pressed="false"><i class="bi bi-fullscreen"></i></button>
        </div>
      </div>
      <div id="mapa" class="sg-pantalla-lienzo" style="height:calc(100vh - 250px);min-height:480px;cursor:grab;touch-action:none"></div>
      <div id="mapaTabla" class="d-none p-3 sg-pantalla-tabla" style="max-height:calc(100vh - 250px);overflow:auto">
        <table class="table table-sm small"><thead><tr><th>Punto</th><th>Tipo</th><th class="text-end">Relaciones</th><th>Detalle</th></tr></thead><tbody>
          <?php foreach ($hubs as $n): ?><tr><td><?= !empty($n['h']) ? '<a href="' . e($n['h']) . '">' . e($n['l']) . '</a>' : e($n['l']) ?></td><td><?= e(Mapa::TIPOS[$n['t']][0]) ?></td><td class="text-end"><?= $n['k'] ?></td><td class="text-body-secondary"><?= e($n['d'] ?? '') ?></td></tr><?php endforeach ?>
        </tbody></table>
      </div>
    </div>
  </div>
  <div class="col-xl-3">
    <div class="atl-card mb-3"><div class="card-header"><i class="bi bi-info-circle me-2"></i>Qué estás viendo</div>
      <div class="p-3 small">
        <p class="mb-2"><?= e(Mapa::VISTAS[$vista][2]) ?></p>
        <div id="mLeyenda" class="sg-ley sg-ley-v mb-2"></div>
        <p class="text-body-secondary mb-0"><i class="bi bi-circle me-1" style="-webkit-text-stroke:1px"></i>Borde oscuro = producción. Rueda = zoom · arrastra el fondo para moverte · arrastra un punto para acomodarlo (con <kbd>Shift</kbd> se queda fijo) · clic = ver sus relaciones · doble clic = abrirlo.</p>
      </div></div>
    <div class="atl-card"><div class="card-header"><i class="bi bi-cursor me-2"></i>Detalle</div>
      <div class="p-3 small" id="mDetalle"><span class="text-body-secondary">Haz clic en un punto para ver con qué se relaciona.</span></div></div>
  </div>
</div>

<?php ob_start() ?>
<script src="/assets/shikata-mapa.js<?= '?v=' . @filemtime(BASE_PATH . '/public/assets/shikata-mapa.js') ?>"></script>
<script src="/assets/shikata-hud.js<?= '?v=' . @filemtime(BASE_PATH . '/public/assets/shikata-hud.js') ?>"></script>
<script>
(() => {
  const datos = <?= json_encode(['nodos' => $g['nodos'], 'ligas' => $g['ligas']], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
  const tipos = <?= json_encode(Mapa::TIPOS, JSON_UNESCAPED_UNICODE) ?>, estados = <?= json_encode($estados, JSON_UNESCAPED_UNICODE) ?>;
  const cuenta = <?= json_encode($cuenta) ?>;
  const esc = t => String(t ?? '').replace(/[&<>"]/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;'}[c]));
  const box = document.getElementById('mapa'), ley = document.getElementById('mLeyenda'), det = document.getElementById('mDetalle');
  if (!datos.nodos.length) {
    box.style.height = 'auto';
    box.innerHTML = '<div class="sg-vacio"><i class="bi bi-share"></i><div>' + <?= json_encode($vista === 'aplicativo' ? 'Todavía no hay aplicativos: crea grupos en Grupos de aplicación o captura el aplicativo en cada servidor.' : ($vista === 'clusters' ? 'No hay clusters: aparecen solos con la recolección del SO (Pacemaker, Oracle RAC…).' : 'Sin datos para este filtro.'), JSON_UNESCAPED_UNICODE) ?> + '</div></div>';
    return;
  }
  const pintarLeyenda = modo => {
    const it = []; const visto = new Set();
    for (const t in tipos) if (cuenta[t] && !(modo !== 'tipo' && t === 'srv')) { const k = tipos[t][0]; if (!visto.has(k)) { visto.add(k); it.push([tipos[t][1], k, Object.keys(tipos).filter(x => tipos[x][0] === k).reduce((a, x) => a + (cuenta[x] || 0), 0)]); } }
    if (modo !== 'tipo') { const c = {}; datos.nodos.forEach(n => { if (n.t === 'srv') { const l = estados[modo][n[modo] ?? '_'][0]; c[l] = (c[l] || 0) + 1; } });
      for (const k in estados[modo]) { const [l, col] = estados[modo][k]; if (!visto.has(l) && c[l]) { visto.add(l); it.push([col, 'Servidor: ' + l, c[l]]); } } }
    ley.innerHTML = it.map(([c, n, v]) => `<span><i style="background:${c}"></i>${esc(n)} <b>${v.toLocaleString('es-MX')}</b></span>`).join('');
  };
  const m = ShikataMapa.montar(box, datos, {tipos, estados, alElegir: (n, vec) => {
    if (!n) { det.innerHTML = '<span class="text-body-secondary">Haz clic en un punto para ver con qué se relaciona.</span>'; return; }
    vec.sort((a, b) => (a.t === b.t ? 0 : a.t === 'srv' ? 1 : -1) || a.l.localeCompare(b.l));
    det.innerHTML = `<div class="fw-semibold fs-6">${esc(n.l)}</div><div class="text-body-secondary mb-2">${esc(tipos[n.t][0])}${n.prod ? ' · <span class="badge text-bg-danger">PROD</span>' : ''}${n.d ? ' · ' + esc(n.d) : ''}${n.so ? '<br>' + esc(n.so) : ''}</div>`
      + (n.h ? `<a class="btn btn-sm btn-outline-primary mb-2" href="${esc(n.h)}"><i class="bi bi-box-arrow-up-right me-1"></i>Abrir</a>` : '')
      + `<div class="fw-semibold mb-1">${vec.length} relación(es)</div><div style="max-height:40vh;overflow:auto"><ul class="list-unstyled mb-0">`
      + vec.map(v => `<li><a href="#" data-id="${esc(v.id)}" class="text-decoration-none"><i class="bi bi-circle-fill me-1" style="font-size:.55rem;color:${tipos[v.t][1]}"></i>${esc(v.l)}</a> <small class="text-body-secondary">${esc(tipos[v.t][0])}</small></li>`).join('') + '</ul></div>';
  }});
  ShikataHud(box, m, {boton: 'mEstilo', titulo: 'NET//MAP', nodos: datos.nodos.length, ligas: datos.ligas.length, pie: <?= json_encode(mb_strtolower(Mapa::VISTAS[$vista][0]), JSON_UNESCAPED_UNICODE) ?>});
  det.addEventListener('click', ev => { const a = ev.target.closest('a[data-id]'); if (a) { ev.preventDefault(); m.elegir(a.dataset.id); } });
  pintarLeyenda('tipo');
  document.getElementById('mModo').addEventListener('change', ev => { m.modo(ev.target.value); pintarLeyenda(ev.target.value); });
  document.getElementById('mAjustar').addEventListener('click', () => m.ajustar());
  ShikataPantalla(document.getElementById('mZona'), 'mPantalla', () => m.ajustar());
  let pausado = false;
  document.getElementById('mPausa').addEventListener('click', ev => { pausado = !pausado; m.pausar(pausado); ev.currentTarget.innerHTML = `<i class="bi bi-${pausado ? 'play' : 'pause'}-fill"></i>`; if (!pausado) m.animar(); });
  let tb; document.getElementById('mBuscar').addEventListener('input', ev => { clearTimeout(tb); tb = setTimeout(() => m.buscar(ev.target.value), 200); });
  document.getElementById('mTabla').addEventListener('click', () => { box.classList.toggle('d-none'); document.getElementById('mapaTabla').classList.toggle('d-none'); if (!box.classList.contains('d-none')) m.ajustar(); });
})();
</script>
<?php $scripts = ob_get_clean() ?>
