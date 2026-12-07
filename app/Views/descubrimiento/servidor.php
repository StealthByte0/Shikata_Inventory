<?php
use App\Services\Descubrimiento;
$tab = 'servidor'; $repQs = '&id=' . (int) $s['id']; require __DIR__ . '/_tabs.php'; require __DIR__ . '/_comp.php';
$grupos = []; foreach ($c as $x) $grupos[$x['categoria']][] = $x;
?>
<div class="atl-card p-3 mb-3">
  <div class="d-flex flex-wrap align-items-center gap-3">
    <div><h5 class="mb-0"><i class="bi bi-hdd me-2"></i><?= e($s['hostname']) ?><?= !empty($amb['prod']) ? ' <span class="badge text-bg-danger fs-6 align-middle">PROD</span>' : '' ?></h5>
      <small class="text-body-secondary"><code><?= e((string) $s['ip_acceso']) ?></code><?= $amb ? ' · ' . e($amb['sitio']) : '' ?><?= $e && $e['so'] ? ' · ' . e($e['so']) . ' · kernel ' . e((string) $e['kernel']) : '' ?></small></div>
    <?php if ($hist): ?>
    <form class="ms-auto d-flex align-items-center gap-2" method="get" action="/descubrimiento/servidor"><input type="hidden" name="id" value="<?= (int) $s['id'] ?>">
      <label class="small text-body-secondary" for="selE">Descubrimiento</label>
      <select class="form-select form-select-sm" id="selE" name="e" onchange="this.form.submit()" style="width:auto">
        <?php foreach ($hist as $h): ?><option value="<?= (int) $h['id'] ?>" <?= $e && (int) $h['id'] === (int) $e['id'] ? 'selected' : '' ?>><?= e(substr($h['fecha'], 0, 16)) ?> · <?= $h['estado'] === 'ok' ? (int) $h['componentes'] . ' comp.' : 'error' ?></option><?php endforeach ?>
      </select></form>
    <?php endif ?>
  </div>
</div>

<?php if (!$e): ?>
  <div class="alert alert-info">Este servidor no tiene descubrimientos. Márcalo en <a href="/descubrimiento">Software descubierto</a> y dale <b>Descubrir software</b>.</div>
<?php elseif ($e['estado'] !== 'ok'): ?>
  <div class="alert alert-danger"><i class="bi bi-x-circle me-1"></i>El descubrimiento del <?= fecha($e['fecha'], true) ?> falló: <?= e((string) $e['error']) ?></div>
<?php else: ?>

<?php if ($prev && ($cambios['nuevo'] || $cambios['quitado'])): ?>
<div class="atl-card mb-3"><div class="card-header"><i class="bi bi-arrow-left-right me-2"></i>Cambios contra el descubrimiento del <?= fecha($prev['fecha'], true) ?></div>
  <div class="p-3 small">
    <?php foreach ($cambios['nuevo'] as $x): ?><div class="text-success"><i class="bi bi-plus-circle me-1"></i><b><?= e($x['producto']) ?></b> <?= e(trim($x['version'] . ' ' . $x['instancia'])) ?> <span class="text-body-secondary">(<?= e($x['categoria']) ?>)</span></div><?php endforeach ?>
    <?php foreach ($cambios['quitado'] as $x): ?><div class="text-danger"><i class="bi bi-dash-circle me-1"></i><b><?= e($x['producto']) ?></b> <?= e(trim($x['version'] . ' ' . $x['instancia'])) ?> <span class="text-body-secondary">(<?= e($x['categoria']) ?>) ya no está</span></div><?php endforeach ?>
  </div></div>
<?php endif ?>

<?php foreach (Descubrimiento::CATEGORIAS as $cat => $_): if (empty($grupos[$cat])) continue; $l = $grupos[$cat]; $otros = $cat === 'Sin clasificar'; ?>
<div class="atl-card mb-3">
  <div class="card-header d-flex"><span><?= $badgeCat($cat) ?></span><small class="ms-auto text-body-secondary"><?= count($l) ?></small></div>
  <?php if ($otros): ?><div class="px-3 py-2 small text-body-secondary border-bottom">Procesos que corren y que Shikata no reconoce. Si alguno es importante, dile a quien mantenga Shikata para agregarlo al descubridor.</div><?php endif ?>
  <table class="table table-sm mb-0 small align-middle atl-izq">
    <thead class="table-light"><tr><th><?= $otros ? 'Proceso' : 'Producto' ?></th><?php if (!$otros): ?><th>Versión</th><th>Instancia</th><?php endif ?><th>Usuario</th><th>Ruta</th><?php if (!$otros): ?><th>Puertos</th><th>Estado</th><?php endif ?><th>Detalle</th></tr></thead>
    <tbody><?php foreach ($l as $x): ?>
      <tr><td class="fw-semibold"><?= e($x['producto']) ?><?= $x['procesos'] > 1 ? ' <span class="text-body-secondary fw-normal" title="procesos">×' . (int) $x['procesos'] . '</span>' : '' ?></td>
        <?php if (!$otros): ?><td><?= e((string) $x['version']) ?></td><td><?= e((string) $x['instancia']) ?></td><?php endif ?>
        <td><?= e((string) $x['usuario']) ?></td><td><?= $x['ruta'] ? '<code class="small" style="word-break:break-all">' . e($x['ruta']) . '</code>' : '' ?></td>
        <?php if (!$otros): ?><td><?= e((string) $x['puertos']) ?></td><td><?= $badgeEst($x['estado']) ?></td><?php endif ?>
        <td class="text-body-secondary" style="max-width:420px;white-space:normal;word-break:break-word"><?= e((string) $x['detalle']) ?></td></tr>
    <?php endforeach ?></tbody>
  </table>
</div>
<?php endforeach ?>

<div class="atl-card"><div class="card-header"><i class="bi bi-ethernet me-2"></i>Puertos TCP en escucha</div>
  <div class="p-3 small"><?php foreach (array_filter(explode(',', (string) $e['puertos'])) as $p): ?><span class="badge text-bg-light border fw-normal me-1 mb-1"><?= e($p) ?></span><?php endforeach ?>
    <div class="text-body-secondary mt-1">Sin sudo no se sabe qué proceso abrió cada puerto; los puertos de cada producto salen de su configuración cuando se pudo leer.</div></div></div>
<?php endif ?>
