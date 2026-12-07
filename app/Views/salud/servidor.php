<?php
use App\Services\Salud;
$tab = 'servidor'; $repQs = '&id=' . (int) $s['id']; require __DIR__ . '/_tabs.php';
$grupos = []; foreach ($r as $x) $grupos[$x['grupo']][] = $x;
$orden = array_keys(Salud::GRUPOS);
uksort($grupos, fn($a, $b) => (array_search($a, $orden) === false ? 99 : array_search($a, $orden)) <=> (array_search($b, $orden) === false ? 99 : array_search($b, $orden)));
?>
<div class="atl-card p-3 mb-3">
  <div class="d-flex flex-wrap align-items-center gap-3">
    <div><h5 class="mb-0"><i class="bi bi-heart-pulse me-2"></i><?= e($s['hostname']) ?><?= !empty($amb['prod']) ? ' <span class="badge text-bg-danger fs-6 align-middle">PROD</span>' : '' ?>
        <?= $e ? ' ' . ($e['estado'] === 'ok' ? $bEst($e['peor'] === 'INFO' ? 'OK' : $e['peor']) : $bEst('ERROR')) : '' ?></h5>
      <small class="text-body-secondary"><code><?= e((string) $s['ip_acceso']) ?></code><?= $amb ? ' · ' . e($amb['sitio']) : '' ?><?= $e && $e['so'] ? ' · ' . e($e['so']) . ' · kernel ' . e((string) $e['kernel']) : '' ?>
        <?= $e && $e['estado'] === 'ok' ? ' · ' . ($e['root'] ? 'revisado con sudo' : 'revisado sin sudo') . ' · ' . e(Salud::MODOS[$e['modo']] ?? $e['modo']) : '' ?></small></div>
    <?php if ($hist): ?>
    <form class="ms-auto d-flex align-items-center gap-2" method="get" action="/salud/servidor"><input type="hidden" name="id" value="<?= (int) $s['id'] ?>">
      <label class="small text-body-secondary" for="selE">Healthcheck</label>
      <select class="form-select form-select-sm" id="selE" name="e" onchange="this.form.submit()" style="width:auto">
        <?php foreach ($hist as $h): ?><option value="<?= (int) $h['id'] ?>" <?= $e && (int) $h['id'] === (int) $e['id'] ? 'selected' : '' ?>><?= e(substr($h['fecha'], 0, 16)) ?> · <?= $h['estado'] === 'ok' ? Salud::est($h['peor'])[0] . ($h['modo'] === 'cluster' ? ' (cluster)' : '') : 'sin respuesta' ?></option><?php endforeach ?>
      </select></form>
    <?php endif ?>
    <?php if (puede('operador')): ?><button type="button" class="btn btn-sm btn-primary" id="btnUno"><i class="bi bi-heart-pulse me-1"></i>Revisar ahora</button><?php endif ?>
  </div>
</div>

<?php if (!$e): ?>
  <div class="alert alert-info">Este servidor no tiene healthcheck todavía. Dale <b>Revisar ahora</b>.</div>
<?php elseif ($e['estado'] !== 'ok'): ?>
  <div class="alert alert-danger"><i class="bi bi-plug me-1"></i>El healthcheck del <?= fecha($e['fecha'], true) ?> no pudo entrar: <?= e((string) $e['error']) ?></div>
<?php else: ?>
<div class="row g-3">
<?php foreach ($grupos as $g => $l): usort($l, fn($a, $b) => Salud::peso($b['estado']) <=> Salud::peso($a['estado'])); ?>
  <div class="col-xl-6"><div class="atl-card h-100">
    <div class="card-header d-flex"><span><i class="bi bi-<?= Salud::GRUPOS[$g] ?? 'circle' ?> me-2"></i><?= e($g) ?></span>
      <span class="ms-auto"><?php $pg = 'OK'; foreach ($l as $x) if ($x['estado'] !== 'NA') $pg = Salud::peor($pg, $x['estado']); echo $bEst($pg === 'INFO' ? 'OK' : $pg) ?></span></div>
    <table class="table table-sm mb-0 small align-middle"><tbody>
    <?php foreach ($l as $x): $ant = $antes[$x['clave']] ?? null; ?>
      <tr><td class="fw-semibold" style="width:34%"><?= e($x['revision']) ?>
          <?php if ($prev && $ant !== null && $ant !== $x['estado'] && Salud::peso($x['estado']) > Salud::peso($ant)): ?><span class="badge text-bg-danger-subtle text-danger-emphasis fw-normal ms-1" title="Antes: <?= e(Salud::est($ant)[0]) ?>">empeoró</span>
          <?php elseif ($prev && $ant !== null && $ant !== $x['estado'] && Salud::peso($x['estado']) < Salud::peso($ant)): ?><span class="badge text-bg-success-subtle text-success-emphasis fw-normal ms-1" title="Antes: <?= e(Salud::est($ant)[0]) ?>">mejoró</span>
          <?php elseif ($prev && $ant === null && in_array($x['estado'], ['CRIT', 'WARN'], true)): ?><span class="badge text-bg-danger-subtle text-danger-emphasis fw-normal ms-1">nuevo</span><?php endif ?></td>
        <td style="width:24%"><?= $bEst($x['estado'], $x['valor'] !== null && $x['valor'] !== '' ? mb_strimwidth((string) $x['valor'], 0, 34, '…') : null) ?></td>
        <td class="text-body-secondary" style="white-space:normal;word-break:break-word"><?= e((string) $x['detalle']) ?></td></tr>
    <?php endforeach ?>
    </tbody></table>
  </div></div>
<?php endforeach ?>
</div>
<?php if ($prev): ?><div class="small text-body-secondary mt-2"><i class="bi bi-arrow-left-right me-1"></i>«nuevo», «empeoró» y «mejoró» comparan contra el healthcheck del <?= fecha($prev['fecha'], true) ?>.</div><?php endif ?>
<?php endif ?>

<?php if (puede('operador')): $modoDef = 'todo'; $creds = \App\Core\Database::all('SELECT id, nombre, usuario, auth, become FROM credenciales WHERE cuenta_id = ? AND activo = 1 ORDER BY prioridad, nombre', [(int) $s['cuenta_id']]); require __DIR__ . '/_lanzar.php'; ?>
<?php ob_start() ?>
<script>document.getElementById('btnUno').addEventListener('click', () => salLanzar([{id: <?= (int) $s['id'] ?>, nombre: <?= json_encode($s['hostname']) ?>, prod: <?= !empty($amb['prod']) ? 1 : 0 ?>}]));</script>
<?php $scripts = ($scripts ?? '') . ob_get_clean(); endif ?>
