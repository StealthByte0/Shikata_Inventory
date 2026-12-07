<?php
use App\Services\CatalogoCsd;
[$tt, $tc, $tx] = CatalogoCsd::TIPOS[$c['tipo']] ?? [$c['tipo'] ?: '—', 'light', ''];
$conValor = fn(?string $v) => $v !== null && $v !== '' && !in_array(strtolower($v), ['no value to be set', 'none'], true);
$bloque = function (string $titulo, ?string $txt, string $ico) {
    if (trim((string) $txt) === '' || strtolower(trim((string) $txt)) === 'none') return;
    echo '<div class="atl-card mb-3"><div class="card-header"><i class="bi bi-' . $ico . ' me-2"></i>' . e($titulo) . '</div><div class="card-body small">' . md($txt) . '</div></div>';
};
?>
<div class="d-flex flex-wrap gap-2 align-items-center mb-3">
  <a class="btn btn-sm btn-outline-secondary" href="/csd/catalogo?os=<?= e(urlencode($c['os'])) ?>"><i class="bi bi-arrow-left me-1"></i>Catálogo <?= e($c['os']) ?></a>
  <?php if ($vecinos['ant']): ?><a class="btn btn-sm btn-outline-secondary" href="/csd/catalogo/control?id=<?= (int) $vecinos['ant'] ?>" title="Control anterior"><i class="bi bi-chevron-left"></i></a><?php endif ?>
  <?php if ($vecinos['sig']): ?><a class="btn btn-sm btn-outline-secondary" href="/csd/catalogo/control?id=<?= (int) $vecinos['sig'] ?>" title="Control siguiente"><i class="bi bi-chevron-right"></i></a><?php endif ?>
</div>

<div class="atl-card mb-3">
  <div class="card-header d-flex flex-wrap gap-2 align-items-center">
    <code class="fs-6"><?= e($c['section_id']) ?></code>
    <span class="badge text-bg-<?= $tc ?>" title="<?= e($tx) ?>"><?= e($tt) ?></span>
    <span class="badge text-bg-secondary"><?= e($c['os']) ?></span>
    <?php if ($c['cis_id']): ?><span class="badge text-bg-light border">CIS <?= e($c['cis_id']) ?></span><?php endif ?>
    <small class="ms-auto text-body-secondary"><?= e($c['version']) ?> · cargado <?= e($c['cargado_en']) ?></small>
  </div>
  <div class="card-body">
    <div class="small text-body-secondary mb-1"><?= e($c['heading']) ?></div>
    <h5 class="mb-3"><?= e($c['parametro']) ?></h5>
    <div class="row g-3">
      <div class="col-md-6"><div class="p-2 rounded border h-100"><div class="small text-body-secondary mb-1"><i class="bi bi-bookmark-star me-1"></i>Recomendado</div><?= md($c['recomendado']) ?></div></div>
      <div class="col-md-6"><div class="p-2 rounded border h-100 <?= $conValor($c['acordado']) && trim((string) $c['acordado']) !== trim((string) $c['recomendado']) ? 'border-warning' : '' ?>">
        <div class="small text-body-secondary mb-1"><i class="bi bi-check2-square me-1"></i>Agreed to Value</div>
        <?= $conValor($c['acordado']) ? md($c['acordado']) : '<span class="text-body-secondary">Sin valor acordado</span>' ?></div></div>
    </div>
  </div>
</div>

<?php
$bloque('Descripción', $c['descripcion'], 'card-text');
$bloque('Justificación (rationale)', $c['rationale'], 'lightbulb');
$bloque('Cómo validar', $c['validar'], 'search');
$bloque('Cómo configurar', $c['configurar'], 'wrench-adjustable');
$bloque('Notas', $c['notas'], 'sticky');
