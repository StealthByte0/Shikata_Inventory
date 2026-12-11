<?php
/** @var array $f @var array $g @var array $kpi @var array $sitios @var ?array $srvF */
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
ob_start(); ?>
<div class="row g-2 mb-3 text-center">
  <?php foreach ([[$kpi['escaneados'], 'servidores con fotos'], [$kpi['fotos'], 'fotos tomadas'], [$kpi['flujos'], 'flujos registrados'], [$kpi['desde'] ? fecha($kpi['desde']) : '—', 'observando desde']] as [$n, $t]): ?>
    <div class="col-6"><div class="border rounded py-2"><div class="fw-bold fs-6"><?= is_int($n) ? number_format($n) : e($n) ?></div><div class="text-body-secondary" style="font-size:.7rem"><?= $t ?></div></div></div>
  <?php endforeach ?>
</div>
<?php $infoGrafo = ob_get_clean();
require __DIR__ . '/_grafo.php';
