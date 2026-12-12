<?php
use App\Services\CentroReportes;
$colorCss = fn($c) => ['serio' => '#ea580c', 'dark' => 'var(--bs-emphasis-color)'][$c] ?? "var(--bs-$c)";
$q = array_filter(['plat' => $f['plat'], 'sitio' => $f['sitio'], 'amb' => $f['amb'], 'prod' => $f['prod'], 'grupo' => $f['grupo'] ?: null], fn($v) => $v !== '' && $v !== null);
$url = fn(array $x) => '/reportes/generar?' . http_build_query($q + $x);
$conDatos = array_filter($mods, fn($m) => !$m['vacio']);
?>
<style>
  .shr-hero { position: relative; overflow: hidden; border-radius: 1rem; padding: 1.6rem 1.8rem; margin-bottom: 1rem; color: #fff;
    background: radial-gradient(1200px 300px at 110% -40%, rgba(200,30,45,.55), transparent 60%), linear-gradient(120deg, #11131a 0%, #1b1f2a 55%, #2a1015 100%); }
  .shr-hero::after { content: ""; position: absolute; inset: 0; background: repeating-linear-gradient(115deg, rgba(255,255,255,.035) 0 22px, transparent 22px 60px); pointer-events: none; }
  .shr-hero h3 { font-weight: 800; letter-spacing: .2px; margin: 0; color: #fff !important; }
  .shr-hero .lead { color: #c9ced8; font-size: .98rem; max-width: 760px; }
  .shr-chip { display: inline-flex; align-items: center; gap: .35rem; padding: .28rem .7rem; border-radius: 99px; background: rgba(255,255,255,.09); border: 1px solid rgba(255,255,255,.14); font-size: .8rem; color: #e8ebf1; }
  .shr-chip b { color: #fff; }
  .shr-hero .btn-light { font-weight: 600; }
  .shr-hero .shr-ico-xl { width: 54px; height: 54px; border-radius: 14px; display: grid; place-items: center; font-size: 1.6rem; background: linear-gradient(135deg, #c81e2d, #7a0f19); box-shadow: 0 8px 24px rgba(200,30,45,.35); }
  .shr-mod { position: relative; height: 100%; display: flex; flex-direction: column; gap: .7rem; padding: 1rem 1.1rem; border-radius: .9rem; background: var(--bs-body-bg);
    border: 1px solid var(--bs-border-color); box-shadow: 0 1px 2px rgba(0,0,0,.04); transition: transform .15s, box-shadow .15s, border-color .15s; }
  .shr-mod::before { content: ""; position: absolute; left: 0; top: 14px; bottom: 14px; width: 4px; border-radius: 0 4px 4px 0; background: var(--c); }
  .shr-mod:hover { transform: translateY(-2px); box-shadow: 0 10px 28px rgba(0,0,0,.10); border-color: color-mix(in srgb, var(--c) 45%, var(--bs-border-color)); }
  .shr-mod.vacio { opacity: .72; }
  .shr-ico { flex: 0 0 auto; width: 40px; height: 40px; border-radius: 11px; display: grid; place-items: center; font-size: 1.15rem; color: var(--c); background: color-mix(in srgb, var(--c) 14%, transparent); }
  .shr-mod h6 { margin: 0; font-weight: 700; }
  .shr-mod .desc { font-size: .78rem; color: var(--bs-secondary-color); line-height: 1.3; }
  .shr-kpis { display: grid; grid-template-columns: repeat(3, 1fr); gap: .5rem; }
  .shr-kpi { padding: .45rem .55rem; border-radius: .6rem; background: var(--bs-tertiary-bg); min-width: 0; }
  .shr-kpi .v { font-weight: 800; font-size: 1.05rem; line-height: 1.15; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
  .shr-kpi .t { font-size: .68rem; color: var(--bs-secondary-color); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
  .shr-hall { font-size: .76rem; color: var(--bs-body-color); display: flex; gap: .4rem; align-items: baseline; min-height: 2.1em; }
  .shr-hall i { font-size: .55rem; position: relative; top: -1px; }
  .shr-hall span { display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
  .shr-acc { margin-top: auto; display: flex; gap: .4rem; flex-wrap: wrap; }
  .shr-gen { border-radius: 1rem; border: 1px solid var(--bs-border-color); background: var(--bs-body-bg); overflow: hidden; }
  .shr-gen .cab { padding: 1rem 1.1rem; background: linear-gradient(135deg, color-mix(in srgb, #c81e2d 12%, var(--bs-body-bg)), var(--bs-body-bg)); border-bottom: 1px solid var(--bs-border-color); }
  .shr-modsel { display: grid; grid-template-columns: 1fr 1fr; gap: .25rem .75rem; }
  .shr-modsel .form-check-label { font-size: .82rem; }
  .shr-nivel .btn { font-size: .8rem; }
  .shr-rec li { font-size: .78rem; padding: .35rem 0; border-bottom: 1px dashed var(--bs-border-color); }
  .shr-rec li:last-child { border-bottom: 0; }
  #shrGen { position: fixed; inset: 0; z-index: 2000; display: none; place-items: center; background: rgba(10,12,18,.55); backdrop-filter: blur(3px); }
  #shrGen.on { display: grid; }
  #shrGen .caja { background: var(--bs-body-bg); border-radius: 1rem; padding: 1.6rem 2rem; text-align: center; box-shadow: 0 20px 60px rgba(0,0,0,.35); min-width: 320px; }
  .shr-barra { height: 6px; border-radius: 6px; background: var(--bs-tertiary-bg); overflow: hidden; margin-top: 1rem; }
  .shr-barra i { display: block; height: 100%; width: 40%; background: linear-gradient(90deg, #c81e2d, #ff6b6b); border-radius: 6px; animation: shrMov 1.2s ease-in-out infinite; }
  @keyframes shrMov { 0% { transform: translateX(-110%); } 100% { transform: translateX(260%); } }
</style>

<div class="shr-hero">
  <div class="position-relative d-flex flex-wrap align-items-center gap-3" style="z-index:1">
    <div class="shr-ico-xl"><i class="bi bi-file-earmark-bar-graph"></i></div>
    <div class="me-auto">
      <h3>Centro de reportes</h3>
      <div class="lead">Reportes detallados de cada módulo y un reporte general que los junta, en Excel y en PDF con portada, índice, gráficas y hallazgos clave.</div>
      <div class="d-flex flex-wrap gap-2 mt-2">
        <span class="shr-chip"><i class="bi bi-bullseye"></i><?= e($alcance) ?></span>
        <span class="shr-chip"><i class="bi bi-hdd-stack"></i><span><?= number_format($nSrv) ?> servidores</span></span>
        <span class="shr-chip"><i class="bi bi-grid-3x3-gap"></i><b><?= count($conDatos) ?>/<?= count($mods) ?></b> <span>módulos con datos</span></span>
        <span class="shr-chip"><i class="bi bi-patch-check"></i>PDF firmados</span>
      </div>
    </div>
    <div class="d-flex flex-column gap-2">
      <a class="btn btn-light" href="<?= e($url(['que' => 'general', 'f' => 'pdf'])) ?>" data-gen><i class="bi bi-file-earmark-pdf text-danger me-1"></i>Reporte general PDF</a>
      <a class="btn btn-outline-light" href="<?= e($url(['que' => 'general', 'f' => 'xlsx'])) ?>" data-gen><i class="bi bi-file-earmark-excel me-1"></i>Reporte general Excel</a>
    </div>
  </div>
</div>

<form method="get" action="/reportes" class="atl-card p-3 mb-3" id="fFiltro">
  <div class="row g-2 align-items-end">
    <div class="col-6 col-md-2"><label class="form-label small mb-1" for="fPlat">Plataforma</label>
      <select class="form-select form-select-sm" name="plat" id="fPlat"><option value="">Todas</option>
        <?php foreach ($op['plat'] as $k => $n): ?><option value="<?= e($k) ?>" <?= $f['plat'] === $k ? 'selected' : '' ?>><?= e($k) ?> (<?= $n ?>)</option><?php endforeach ?></select></div>
    <div class="col-6 col-md-3"><label class="form-label small mb-1" for="fSitio">Datacenter / sitio</label>
      <select class="form-select form-select-sm" name="sitio" id="fSitio"><option value="">Todos</option>
        <?php foreach ($op['sitio'] as $p => $ss): foreach ($ss as $k => $n): ?><option value="<?= e($k) ?>" data-plat="<?= e($p) ?>" <?= $f['sitio'] === $k ? 'selected' : '' ?>><?= e($k) ?> · <?= e($p) ?> (<?= $n ?>)</option><?php endforeach; endforeach ?></select></div>
    <div class="col-6 col-md-2"><label class="form-label small mb-1" for="fAmb">Ambiente</label>
      <select class="form-select form-select-sm" name="amb" id="fAmb"><option value="">Todos</option>
        <?php foreach ($op['amb'] as $k => $n): ?><option value="<?= e($k) ?>" <?= $f['amb'] === $k ? 'selected' : '' ?>><?= e($k) ?> (<?= $n ?>)</option><?php endforeach ?></select></div>
    <div class="col-6 col-md-2"><label class="form-label small mb-1" for="fProd">Producción</label>
      <select class="form-select form-select-sm" name="prod" id="fProd"><option value="">Con y sin producción</option><option value="si" <?= $f['prod'] === 'si' ? 'selected' : '' ?>>Solo producción</option><option value="no" <?= $f['prod'] === 'no' ? 'selected' : '' ?>>Sin producción</option></select></div>
    <div class="col-8 col-md-2"><label class="form-label small mb-1" for="fGrupo">Grupo de aplicación</label>
      <select class="form-select form-select-sm" name="grupo" id="fGrupo"><option value="">Todos</option>
        <?php foreach ($op['grupos'] as $g): ?><option value="<?= (int) $g['id'] ?>" <?= $f['grupo'] === (int) $g['id'] ? 'selected' : '' ?>><?= e($g['nombre']) ?> (<?= (int) $g['n'] ?>)</option><?php endforeach ?></select></div>
    <div class="col-4 col-md-1 d-grid"><button class="btn btn-sm btn-primary"><i class="bi bi-funnel"></i> Aplicar</button></div>
  </div>
  <?php if ($q): ?><div class="small mt-2"><i class="bi bi-info-circle me-1 text-primary"></i>Todos los reportes y los indicadores de abajo usan este alcance. <a href="/reportes">Quitar filtros</a></div><?php endif ?>
</form>

<div class="row g-3">
  <div class="col-xl-4">
    <div class="shr-gen mb-3">
      <div class="cab"><div class="d-flex align-items-center gap-2"><i class="bi bi-journal-richtext fs-4" style="color:#c81e2d"></i><div><b>Reporte general</b><div class="small text-body-secondary">Elige qué módulos entran y el nivel de detalle del PDF.</div></div></div></div>
      <form class="p-3" id="fGeneral">
        <div class="d-flex justify-content-between align-items-center mb-1"><span class="small fw-semibold">Módulos</span>
          <span class="small"><a href="#" id="selTodo">todos</a> · <a href="#" id="selDatos">con datos</a></span></div>
        <div class="shr-modsel mb-3">
          <?php foreach ($mods as $k => $m): ?>
            <div class="form-check"><input class="form-check-input" type="checkbox" name="mods[]" value="<?= e($k) ?>" id="gm_<?= e($k) ?>" data-datos="<?= $m['vacio'] ? 0 : 1 ?>" <?= $m['vacio'] ? '' : 'checked' ?>>
              <label class="form-check-label" for="gm_<?= e($k) ?>"><i class="bi bi-<?= e($m['icono']) ?> me-1" style="color:<?= $colorCss($m['color']) ?>"></i><?= e($m['titulo']) ?></label></div>
          <?php endforeach ?>
        </div>
        <div class="small fw-semibold mb-1">Detalle del PDF</div>
        <div class="btn-group w-100 shr-nivel mb-3" role="group">
          <input type="radio" class="btn-check" name="nivel" value="ejecutivo" id="nvE" checked><label class="btn btn-outline-secondary" for="nvE"><i class="bi bi-briefcase me-1"></i>Ejecutivo</label>
          <input type="radio" class="btn-check" name="nivel" value="completo" id="nvC"><label class="btn btn-outline-secondary" for="nvC"><i class="bi bi-list-columns me-1"></i>Completo</label>
        </div>
        <div class="small text-body-secondary mb-3" id="nvTxt_ejecutivo">Portada, índice, resumen ejecutivo y por módulo: indicadores, gráficas, hallazgos y hasta 25 filas por tabla.</div>
        <div class="small text-body-secondary mb-3 d-none" id="nvTxt_completo">Lo mismo que el ejecutivo pero con todas las filas de cada tabla (puede tener cientos de páginas).</div>
        <div class="alert alert-warning small py-2 d-none" id="msgMod">Elige al menos un módulo.</div>
        <div class="d-grid gap-2">
          <button type="button" class="btn btn-danger" data-general="pdf"><i class="bi bi-file-earmark-pdf me-1"></i>Generar PDF</button>
          <button type="button" class="btn btn-success" data-general="xlsx"><i class="bi bi-file-earmark-excel me-1"></i>Generar Excel</button>
        </div>
        <div class="small text-body-secondary mt-2"><i class="bi bi-shield-lock me-1"></i>Sale de la última medición de cada servidor en Shikata: no entra a los servidores. El Excel lleva todo, con portada, índice con ligas y una hoja por tabla.</div>
      </form>
    </div>
    <div class="atl-card p-3">
      <div class="d-flex align-items-center mb-2"><b class="small"><i class="bi bi-clock-history me-1"></i>Descargados recientemente</b></div>
      <?php if ($recientes): ?><ul class="list-unstyled mb-0 shr-rec">
        <?php foreach ($recientes as $r): ?><li><div class="text-truncate" title="<?= e($r['detalle']) ?>"><?= e($r['detalle']) ?></div><div class="text-body-secondary"><?= e($r['usuario']) ?> · <?= e(fecha($r['fecha'], true)) ?></div></li><?php endforeach ?>
      </ul><?php else: ?><div class="small text-body-secondary">Todavía no se ha descargado ningún reporte.</div><?php endif ?>
    </div>
  </div>

  <div class="col-xl-8">
    <div class="row g-3">
      <?php foreach ($mods as $k => $m): $c = $colorCss($m['color']); $h = $m['hallazgos'][0] ?? null; ?>
      <div class="col-md-6">
        <div class="shr-mod <?= $m['vacio'] ? 'vacio' : '' ?>" style="--c: <?= $c ?>">
          <div class="d-flex gap-2 align-items-start">
            <span class="shr-ico"><i class="bi bi-<?= e($m['icono']) ?>"></i></span>
            <div class="me-auto"><h6><?= e($m['titulo']) ?></h6><div class="desc"><?= e($m['descripcion']) ?></div></div>
            <?php if ($m['vacio']): ?><span class="badge text-bg-secondary">Sin datos</span><?php endif ?>
          </div>
          <div class="shr-kpis">
            <?php foreach (array_slice($m['kpis'], 0, 3) as $kp): ?>
              <div class="shr-kpi" title="<?= e($kp[0]) ?>"><div class="v" style="color:<?= $colorCss($kp[2] ?? 'secondary') ?>"><?= e((string) $kp[1]) ?></div><div class="t"><?= e($kp[0]) ?></div></div>
            <?php endforeach ?>
          </div>
          <div class="shr-hall"><?php if ($h): ?><i class="bi bi-circle-fill" style="color:<?= $colorCss($h[1] ?? 'secondary') ?>"></i><span><?= e($h[0]) ?></span><?php endif ?></div>
          <div class="shr-acc">
            <a class="btn btn-sm btn-outline-success" href="<?= e($url(['que' => $k, 'f' => 'xlsx'])) ?>" data-gen><i class="bi bi-file-earmark-excel me-1"></i>Excel</a>
            <div class="btn-group">
              <a class="btn btn-sm btn-outline-danger" href="<?= e($url(['que' => $k, 'f' => 'pdf'])) ?>" data-gen><i class="bi bi-file-earmark-pdf me-1"></i>PDF</a>
              <button type="button" class="btn btn-sm btn-outline-danger dropdown-toggle dropdown-toggle-split" data-bs-toggle="dropdown" aria-expanded="false"><span class="visually-hidden">Más opciones de PDF</span></button>
              <ul class="dropdown-menu dropdown-menu-end">
                <li><a class="dropdown-item" href="<?= e($url(['que' => $k, 'f' => 'pdf'])) ?>" data-gen><i class="bi bi-briefcase me-2"></i>PDF ejecutivo</a></li>
                <li><a class="dropdown-item" href="<?= e($url(['que' => $k, 'f' => 'pdf', 'nivel' => 'completo'])) ?>" data-gen><i class="bi bi-list-columns me-2"></i>PDF completo (todas las filas)</a></li>
              </ul>
            </div>
            <span class="small text-body-secondary ms-auto align-self-center"><span><?= count($m['secciones']) ?> tabla(s)</span> · <span><?= count($m['graficas']) ?> gráfica(s)</span></span>
          </div>
        </div>
      </div>
      <?php endforeach ?>
    </div>
  </div>
</div>

<div id="shrGen" role="status" aria-live="polite"><div class="caja">
  <div class="spinner-border text-danger mb-2" role="status"></div>
  <div class="fw-semibold" id="shrGenTxt">Generando el reporte…</div>
  <div class="small text-body-secondary">Se descarga solo al terminar. Los PDF completos de toda la flota pueden tardar un poco.</div>
  <div class="shr-barra"><i></i></div>
</div></div>

<?php ob_start() ?>
<script>
(() => {
  const $ = id => document.getElementById(id);
  // sitios según la plataforma elegida
  const plat = $('fPlat'), sitio = $('fSitio');
  const filtrarSitios = () => { [...sitio.options].forEach(o => { if (o.value) o.hidden = !!plat.value && o.dataset.plat !== plat.value; }); if (sitio.selectedOptions[0]?.hidden) sitio.value = ''; };
  plat.addEventListener('change', filtrarSitios); filtrarSitios();

  // aviso «Generando…» hasta que el servidor responde con la cookie del token
  const gen = $('shrGen');
  const descargar = (url) => {
    const tk = Math.random().toString(36).slice(2) + Date.now().toString(36);
    gen.classList.add('on');
    window.location.href = url + (url.includes('?') ? '&' : '?') + 'tk=' + tk;
    const t0 = Date.now();
    const iv = setInterval(() => {
      if (document.cookie.split('; ').some(c => c === 'shk_dl=' + tk) || Date.now() - t0 > 600000) {
        clearInterval(iv); gen.classList.remove('on');
        document.cookie = 'shk_dl=; Max-Age=0; path=/';
      }
    }, 400);
  };
  document.querySelectorAll('a[data-gen]').forEach(a => a.addEventListener('click', ev => { ev.preventDefault(); descargar(a.getAttribute('href')); }));

  // reporte general
  const fg = $('fGeneral'), base = <?= json_encode('/reportes/generar?' . http_build_query($q + ['que' => 'general'])) ?>;
  fg.querySelectorAll('input[name=nivel]').forEach(r => r.addEventListener('change', () => ['ejecutivo', 'completo'].forEach(n => $('nvTxt_' + n).classList.toggle('d-none', n !== r.value))));
  $('selTodo').addEventListener('click', e => { e.preventDefault(); fg.querySelectorAll('input[name="mods[]"]').forEach(c => c.checked = true); });
  $('selDatos').addEventListener('click', e => { e.preventDefault(); fg.querySelectorAll('input[name="mods[]"]').forEach(c => c.checked = c.dataset.datos === '1'); });
  fg.querySelectorAll('[data-general]').forEach(b => b.addEventListener('click', () => {
    const mods = [...fg.querySelectorAll('input[name="mods[]"]:checked')].map(c => 'mods[]=' + encodeURIComponent(c.value));
    $('msgMod').classList.toggle('d-none', mods.length > 0);
    if (!mods.length) return;
    const nivel = fg.querySelector('input[name=nivel]:checked').value;
    descargar(base + '&f=' + b.dataset.general + '&nivel=' + nivel + '&' + mods.join('&'));
  }));
})();
</script>
<?php $scripts = ($scripts ?? '') . ob_get_clean() ?>
