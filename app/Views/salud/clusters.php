<?php
use App\Services\{Clusters, Salud};
$tab = 'clusters'; require __DIR__ . '/_tabs.php';
$vivos = array_values(array_filter($cl, fn($c) => $c['estado'] !== 'aislado'));
$aislados = array_values(array_filter($cl, fn($c) => $c['estado'] === 'aislado'));
$cnt = ['CRIT' => 0, 'WARN' => 0, 'OK' => 0, 'NA' => 0];
foreach ($vivos as $c) { $k = match ($c['salud']) { 'CRIT', 'ERROR' => 'CRIT', 'WARN' => 'WARN', 'OK', 'INFO' => 'OK', default => 'NA' }; $cnt[$k]++; }
$nodosDe = fn($c) => array_values(array_filter(array_map(fn($n) => $n['servidor_id'] && isset($revisables[$n['servidor_id']]) && !$revisables[$n['servidor_id']]['motivo']
    ? ['id' => (int) $n['servidor_id'], 'nombre' => $n['hostname'] ?: $n['nodo'], 'prod' => $revisables[$n['servidor_id']]['prod'] ? 1 : 0] : null, $c['nodos'])));
$todos = []; foreach ($vivos as $c) foreach ($nodosDe($c) as $x) $todos[$x['id']] = $x;
?>
<?php if ($enCurso): ?>
<div class="alert alert-primary d-flex align-items-center gap-2"><span class="spinner-border spinner-border-sm"></span>
  <div>Hay un healthcheck en curso (#<?= (int) $enCurso['id'] ?>).</div><a class="btn btn-sm btn-primary ms-auto" href="/salud/corrida?id=<?= (int) $enCurso['id'] ?>">Ver avance</a></div>
<?php endif ?>

<?php if (!$cl): ?>
  <div class="alert alert-info"><i class="bi bi-info-circle me-1"></i>No hay clusters detectados. Shikata los encuentra en la <b>recolección del SO</b> (Pacemaker/Corosync, Oracle RAC y Veritas VCS):
    corre una en <a href="/corridas">Barridos y recolección</a> y regresa aquí.</div>
<?php else: ?>

<div class="row g-3 mb-3">
  <div class="col-lg-4"><div class="atl-card h-100"><div class="card-header"><i class="bi bi-pie-chart me-2"></i>Salud de los clusters</div><div class="p-3"><div id="gCl"></div></div></div></div>
  <div class="col-lg-8"><div class="atl-card h-100 p-3 small">
    <div class="d-flex align-items-start gap-2">
      <div><div class="fw-semibold mb-1"><i class="bi bi-diagram-3 me-1"></i><?= count($vivos) ?> cluster(s) · <?= count($todos) ?> nodo(s) que Shikata puede revisar</div>
        <div class="text-body-secondary">Por cada nodo se revisa: servicios del cluster, quórum, nodos en línea / fuera / standby, recursos arriba, fallidos y detenidos, acciones fallidas,
          fencing (STONITH), modo mantenimiento, restricciones que dejó un <code>move/ban</code> y enlaces de corosync; en Oracle RAC el clusterware, los nodos y los recursos.
          Entre nodos se compara que todos vean lo mismo (si no, hay partición). Para ver el estado completo hace falta <b>sudo</b>.</div></div>
      <?php if (puede('operador') && $todos): ?><button type="button" class="btn btn-primary btn-sm ms-auto text-nowrap" id="btnTodos"><i class="bi bi-heart-pulse me-1"></i>Revisar todos los clusters</button><?php endif ?>
    </div></div></div>
</div>

<?php foreach ($vivos as $c): [$tt, $ti] = Clusters::TIPOS[$c['tipo']] ?? [$c['tipo'], 'diagram-3']; $nodos = $c['nodos']; $ns = $nodosDe($c);
  $claves = array_keys($c['revs']); ?>
<div class="atl-card mb-3">
  <div class="card-header d-flex flex-wrap align-items-center gap-2">
    <span class="fw-semibold"><i class="bi bi-<?= $ti ?> me-2"></i><?= e($c['nombre'] ?: $c['clave']) ?></span>
    <span class="badge text-bg-light border fw-normal"><?= e($tt) ?></span><?= $c['prod'] ? '<span class="badge text-bg-danger">PROD</span>' : '' ?>
    <span class="text-body-secondary small"><?= e($c['sitio']) ?></span>
    <?= $c['salud'] ? $bEst($c['salud']) : '<span class="badge text-bg-light border fw-normal">sin healthcheck</span>' ?>
    <?php if ($c['vips_l']): ?><span class="small text-body-secondary">VIP: <?= e(implode(', ', array_slice(array_map(fn($v) => is_array($v) ? ($v['ip'] ?? reset($v)) : $v, $c['vips_l']), 0, 4))) ?></span><?php endif ?>
    <span class="ms-auto small text-body-secondary"><?= $c['fecha'] ? 'revisado ' . fecha($c['fecha'], true) : '' ?></span>
    <?php if (puede('operador') && $ns): ?><button type="button" class="btn btn-sm btn-outline-primary btnCl" data-nodos='<?= e(json_encode($ns)) ?>'><i class="bi bi-heart-pulse me-1"></i>Revisar</button><?php endif ?>
  </div>
  <?php foreach ($c['avisos'] as [$ae, $at]): ?><div class="alert alert-<?= Salud::est($ae)[1] ?> small m-3 mb-0 py-2"><i class="bi bi-<?= Salud::est($ae)[2] ?> me-1"></i><?= e($at) ?></div><?php endforeach ?>
  <div class="table-responsive"><table class="table table-sm mb-0 small align-middle">
    <thead class="table-light"><tr><th style="min-width:200px">Revisión</th>
      <?php foreach ($nodos as $nd): ?><th><a href="<?= $nd['servidor_id'] ? '/salud/servidor?id=' . (int) $nd['servidor_id'] : '#' ?>" class="text-decoration-none"><?= e($nd['hostname'] ?: $nd['nodo']) ?></a>
        <div class="fw-normal text-body-secondary text-lowercase"><?= e((string) $nd['funcion']) ?></div></th><?php endforeach ?></tr></thead>
    <tbody>
      <tr><td class="text-body-secondary">Último healthcheck</td>
        <?php foreach ($nodos as $nd): $e = $nd['esc']; ?><td><?= !$nd['servidor_id'] ? '<span class="text-body-tertiary">no está en el inventario</span>' : (!$e ? '<span class="text-body-tertiary">sin revisar</span>'
          : ($e['estado'] !== 'ok' ? $bEst('ERROR') . ' <span class="text-body-secondary">' . e(mb_strimwidth((string) $e['error'], 0, 80, '…')) . '</span>' : fecha($e['fecha'], true) . ($e['root'] ? '' : ' <i class="bi bi-person text-body-secondary" title="sin sudo"></i>'))) ?></td><?php endforeach ?></tr>
      <?php foreach ($claves as $k): $rv = $c['revs'][$k]; ?>
      <tr><td class="fw-semibold"><?= e($rv['revision']) ?></td>
        <?php foreach ($nodos as $nd): $x = $rv['estados'][$nd['nodo']] ?? null; ?>
          <td style="max-width:360px;white-space:normal"><?php if ($x): ?><?= $bEst($x['estado'], $x['valor'] !== null && $x['valor'] !== '' ? mb_strimwidth((string) $x['valor'], 0, 40, '…') : null) ?>
            <?php if ($x['detalle'] && $x['estado'] !== 'OK'): ?><div class="text-body-secondary mt-1"><?= e(mb_strimwidth((string) $x['detalle'], 0, 240, '…')) ?></div><?php endif ?><?php endif ?></td>
        <?php endforeach ?></tr>
      <?php endforeach ?>
      <?php if (!$claves): ?><tr><td colspan="<?= count($nodos) + 1 ?>" class="text-body-secondary">Aún sin healthcheck de cluster. Dale <b>Revisar</b>.
        <?php if ($c['alertas_rec']): ?><div class="mt-1">La recolección ya avisó: <?= e(implode(' · ', array_map(fn($a) => is_array($a) ? implode(' ', $a) : $a, $c['alertas_rec']))) ?></div><?php endif ?></td></tr><?php endif ?>
    </tbody></table></div>
</div>
<?php endforeach ?>

<?php if ($aislados): ?>
<details class="atl-card p-3 small"><summary class="fw-semibold"><i class="bi bi-box-arrow-in-down-right me-1"></i><?= count($aislados) ?> copia(s) aislada(s) de clusters (clones de VM con pacemaker que solo se ven a sí mismos)</summary>
  <div class="mt-2"><?php foreach ($aislados as $c): ?><div><?= e($c['nombre'] ?: $c['clave']) ?>: <?= e(implode(', ', array_map(fn($n) => $n['hostname'] ?: $n['nodo'], $c['nodos']))) ?></div><?php endforeach ?></div>
  <div class="text-body-secondary mt-2">No se revisan como cluster: si alguna arranca pacemaker con la red del original puede pelear por las VIPs. Conviene apagar pacemaker en las copias.</div></details>
<?php endif ?>
<?php endif ?>

<?php $modoDef = 'cluster'; require __DIR__ . '/_lanzar.php'; ?>
<?php ob_start() ?>
<script>
(() => {
  const el = id => document.getElementById(id);
  if (el('gCl')) SG.montar(el('gCl'), 'dona', {titulo: 'Clusters por salud', centro: {valor: <?= count($vivos) ?>, texto: 'clusters'}, items: [
    {label: 'Crítico', value: <?= $cnt['CRIT'] ?>, color: 'var(--sg-crit)'}, {label: 'Advertencia', value: <?= $cnt['WARN'] ?>, color: 'var(--sg-warn)'},
    {label: 'Bien', value: <?= $cnt['OK'] ?>, color: 'var(--sg-ok)'}, {label: 'Sin healthcheck', value: <?= $cnt['NA'] ?>, color: 'var(--sg-neutro)'}]});
  document.querySelectorAll('.btnCl').forEach(b => b.addEventListener('click', () => salLanzar(JSON.parse(b.dataset.nodos), 'cluster')));
  el('btnTodos')?.addEventListener('click', () => salLanzar(<?= json_encode(array_values($todos)) ?>, 'cluster'));
})();
</script>
<?php $scripts = ($scripts ?? '') . ob_get_clean() ?>
