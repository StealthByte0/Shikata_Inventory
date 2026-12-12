<?php
/** @var array $f @var array $g @var array $kpi @var array $sitios @var ?array $srvF @var array $pan @var int $activos */
// Mismo acomodo que el Mapa de relaciones: pestañas a la izquierda y filtros a la derecha en una línea; mapa grande; a la derecha «Qué estás viendo» y «Detalle»
ob_start(); ?>
<form class="d-flex flex-wrap align-items-center gap-2 ms-auto" method="get" action="/dependencias">
  <?php if ($srvF): ?><input type="hidden" name="srv" value="<?= (int) $srvF['id'] ?>">
    <span class="badge text-bg-primary fw-normal py-2">Alrededor de <b><?= e($srvF['hostname']) ?></b> <a class="text-white ms-1" href="/dependencias" title="Quitar" aria-label="Quitar filtro de servidor"><i class="bi bi-x-circle"></i></a></span>
    <select name="saltos" class="form-select form-select-sm w-auto" onchange="this.form.submit()" aria-label="Saltos">
      <?php foreach ([1 => 'Directos', 2 => 'A 2 saltos', 3 => 'A 3 saltos'] as $k => $t): ?><option value="<?= $k ?>" <?= $f['saltos'] === $k ? 'selected' : '' ?>><?= $t ?></option><?php endforeach ?></select>
  <?php endif ?>
  <div class="form-check form-switch mb-0 me-1"><input class="form-check-input" type="checkbox" name="gestion" value="1" id="fGest" <?= $f['gestion'] ? 'checked' : '' ?> onchange="this.form.submit()">
    <label class="form-check-label small" for="fGest">SSH, monitoreo y agentes</label></div>
  <select name="min" class="form-select form-select-sm w-auto" onchange="this.form.submit()" aria-label="Fotos mínimas">
    <?php foreach ([1 => 'Todo lo visto', 2 => 'Visto en 2+ fotos', 5 => 'Visto en 5+ fotos', 20 => 'Visto en 20+ fotos'] as $k => $t): ?><option value="<?= $k ?>" <?= $f['min'] === $k ? 'selected' : '' ?>><?= $t ?></option><?php endforeach ?></select>
  <select name="sitio" class="form-select form-select-sm w-auto" onchange="this.form.submit()" aria-label="Sitio">
    <option value="">Todos los sitios</option><?php foreach ($sitios as $s): ?><option <?= $s === $f['sitio'] ? 'selected' : '' ?>><?= e($s) ?></option><?php endforeach ?></select>
</form>
<?php $extraTabs = ob_get_clean();
$tab = 'mapa'; require __DIR__ . '/_tabs.php';
use App\Core\I18n;
use App\Services\Dependencias as Dep;
/* ---------- Pulso: seis mosaicos con lo importante ---------- */
$nFl = count($g['fl']); $cob = $activos ? round($kpi['escaneados'] / $activos * 100) : 0;
$s0 = $pan['servTop'][0] ?? null; $nCru = count($pan['cruces']);
$pulsoDep = [
  'kCob' => ['titulo' => 'Cobertura', 'icono' => 'camera', 'valor' => $cob, 'suf' => ' %', 'anillo' => $cob, 'href' => '/dependencias/servidores',
    'estado' => $cob >= 90 ? 'ok' : ($cob >= 50 ? 'warn' : 'serio'), 'estadoTxt' => 'Servidores con fotos de sus conexiones',
    'sub' => number_format($kpi['escaneados']) . ' / ' . number_format($activos) . ' ' . I18n::t('servidores con fotos')],
  'kFlu' => ['titulo' => 'Dependencias', 'icono' => 'arrow-left-right', 'valor' => $nFl, 'estado' => 'info', 'serie' => $pan['nuevas'], 'href' => '/dependencias/flujos',
    'sub' => I18n::t('descubiertas por día · 30 días'), 'delta' => ['v' => array_sum(array_slice($pan['nuevas'], -7)), 'texto' => 'nuevas en 7 días', 'bueno' => 'neutro']],
  'kSer' => ['titulo' => 'Servicios en uso', 'icono' => 'hdd-network', 'valor' => $pan['servicios'], 'estado' => 'info',
    'sub' => ($s0 ? I18n::t('el más usado:') . ' ' . $s0['label'] . ' · ' . $s0['value'] . ' ' . I18n::t('clientes') : '') . ($pan['sinNombre'] ? ' · +' . number_format($pan['sinNombre']) . ' ' . I18n::t('puertos sin identificar') : '')],
  'kExt' => ['titulo' => 'Fuera del inventario', 'icono' => 'question-diamond', 'valor' => $pan['ext'], 'anillo' => $nFl ? round($pan['conExt'] / $nFl * 100) : 0,
    'estado' => $pan['ext'] ? 'warn' : 'ok', 'estadoTxt' => $pan['ext'] ? 'Revisa si deben darse de alta en el inventario' : 'Todo está en el inventario',
    'sub' => 'IP · ' . $pan['redes'] . ' ' . I18n::t('redes') . ' · ' . ($nFl ? round($pan['conExt'] / $nFl * 100) : 0) . ' % ' . I18n::t('de los flujos')],
  'kCru' => ['titulo' => 'PROD ↔ no PROD', 'icono' => 'sign-intersection', 'valor' => $nCru, 'estado' => $nCru ? 'crit' : 'ok',
    'estadoTxt' => $nCru ? 'Hay conexiones entre producción y no producción' : 'Sin conexiones entre producción y no producción',
    'sub' => I18n::t($nCru ? 'conexiones que cruzan producción y no producción' : 'nada cruza entre producción y no producción'), 'href' => '#dCruces'],
  'kMas' => ['titulo' => 'De quién más se depende', 'icono' => 'bullseye', 'valor' => $pan['masDep']['n'] ?? null, 'estado' => 'info',
    'sub' => $pan['masDep'] ? $pan['masDep']['l'] . ' · ' . I18n::t('clientes distintos') : '', 'href' => $pan['masDep'] && str_starts_with($pan['masDep']['id'], 's') ? '/dependencias/servidor?id=' . (int) substr($pan['masDep']['id'], 1) : null],
];
foreach ($pulsoDep as $k => &$d) { foreach (['titulo', 'estadoTxt'] as $c) if (!empty($d[$c])) $d[$c] = I18n::t($d[$c]); if (!empty($d['delta']['texto'])) $d['delta']['texto'] = I18n::t($d['delta']['texto']); } unset($d);
$leyCad = []; foreach (Dep::TIPOS as [$nomT, $colT]) foreach ($pan['cadena']['nodos'] as $n) if ($n['col'] === 0 && $n['l'] === $nomT) $leyCad[] = ['nombre' => I18n::t($nomT), 'color' => $colT];
foreach ($pan['cadena']['nodos'] as &$n) $n['l'] = I18n::t($n['l']); unset($n);
$chDep = [
  'kCad' => ['sankey', $pan['cadena'] + ['cols' => [I18n::t('Quién consume (función)'), I18n::t('Qué servicio'), I18n::t('Quién lo atiende')], 'unidad' => I18n::t('flujos'), 'leyenda' => $leyCad, 'titulo' => I18n::t('Cadena de consumo')]],
  'kSrvTop' => ['barrasH', ['items' => array_map(fn($x) => $x + ['color' => 'var(--sg-1)'], $pan['servTop']), 'serie' => I18n::t('Clientes distintos'), 'titulo' => I18n::t('Servicios más consumidos')]],
  'kMasTop' => ['barrasH', ['items' => array_map(fn($x) => ['label' => $x['label'], 'value' => $x['value'], 'color' => Dep::TIPOS[$x['c']][1], 'href' => $x['h'], 'badge' => $x['c'] === 'ext' ? I18n::t('fuera') : null, 'nota' => I18n::t(Dep::TIPOS[$x['c']][0])], $pan['srvTop']),
    'serie' => I18n::t('Clientes distintos'), 'titulo' => I18n::t('De quién más se depende')]],
];
foreach ($pulsoDep as $k => $d) $chDep[$k] = ['mosaico', $d];
$cardD = fn($id, $ico, $tit, $sub = '') => '<div class="card-header d-flex align-items-center"><span><i class="bi bi-' . $ico . ' me-2"></i>' . $tit
  . ($sub ? ' <small class="text-body-secondary fw-normal ms-1">' . $sub . '</small>' : '') . '</span>'
  . '<button type="button" class="sg-btn-tabla ms-auto" data-sg-tabla="' . $id . '" title="Ver como tabla" aria-label="Ver como tabla"><i class="bi bi-table"></i></button></div>';
?>
<div class="sg-tablero">
<div class="row g-3 mb-3">
  <?php foreach (array_keys($pulsoDep) as $k): ?><div class="col-6 col-md-4 col-xl-2"><div id="<?= $k ?>" class="h-100"></div></div><?php endforeach ?>
</div>
</div>
<?php
ob_start(); ?>
<div class="row g-2 mb-3 text-center">
  <?php foreach ([[$kpi['escaneados'], 'servidores con fotos'], [$kpi['fotos'], 'fotos tomadas'], [$kpi['flujos'], 'flujos registrados'], [$kpi['desde'] ? fecha($kpi['desde']) : '—', 'observando desde']] as [$n, $t]): ?>
    <div class="col-6"><div class="border rounded py-2"><div class="fw-bold fs-6"><?= is_int($n) ? number_format($n) : e($n) ?></div><div class="text-body-secondary" style="font-size:.7rem"><?= $t ?></div></div></div>
  <?php endforeach ?>
</div>
<?php $infoGrafo = ob_get_clean();
require __DIR__ . '/_grafo.php';
?>
<div class="sg-tablero mt-3">
<div class="row g-3">
  <div class="col-xl-8"><div class="atl-card h-100"><?= $cardD('kCad', 'bezier2', 'Cadena de consumo', 'quién consume, qué servicio y quién lo atiende · pasa el mouse para seguir una cadena') ?><div class="p-3"><div id="kCad"></div></div></div></div>
  <div class="col-xl-4 d-flex flex-column gap-3">
    <div class="atl-card"><?= $cardD('kSrvTop', 'hdd-network', 'Servicios más consumidos', 'clientes distintos') ?><div class="p-3"><div id="kSrvTop"></div></div></div>
    <div class="atl-card flex-grow-1"><?= $cardD('kMasTop', 'bullseye', 'De quién más se depende', 'si se cae, le pega a más') ?><div class="p-3"><div id="kMasTop"></div></div></div>
  </div>
</div>
<?php if ($pan['cruces']): ?>
<div class="atl-card mt-3 border-danger" id="dCruces"><div class="card-header text-danger"><i class="bi bi-sign-intersection me-2"></i>Conexiones entre producción y no producción <small class="text-body-secondary fw-normal ms-1"><?= count($pan['cruces']) ?></small></div>
  <table class="table table-sm small mb-0 align-middle"><thead class="table-light"><tr><th>Origen (cliente)</th><th></th><th>Destino (servicio)</th><th>Puerto</th><th>Servicio</th><th class="text-end">Fotos</th></tr></thead><tbody>
  <?php foreach (array_slice($pan['cruces'], 0, 50) as $x): ?><tr><td class="fw-semibold"><?= e($x['o_nombre']) ?></td><td><i class="bi bi-arrow-right"></i></td><td class="fw-semibold"><?= e($x['d_nombre']) ?></td><td><code><?= (int) $x['puerto'] ?></code></td><td><?= e($x['servicio']) ?></td><td class="text-end"><?= (int) $x['vistas'] ?></td></tr><?php endforeach ?>
  </tbody></table></div>
<?php endif ?>
</div>
<?php ob_start() ?>
<script>
(() => { const C = <?= json_encode($chDep, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
  for (const id in C) { const b = document.getElementById(id); if (b) SG.montar(b, C[id][0], C[id][1]); } })();
</script>
<?php $scripts = ($scripts ?? '') . ob_get_clean() ?>
