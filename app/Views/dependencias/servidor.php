<?php
/** @var array $s @var bool $gest @var array $imp @var array $g @var ?array $ult @var int $fotos @var array $hist */
$tab = ''; require __DIR__ . '/_tabs.php';
$nodo = fn($id, $nom) => str_starts_with($id, 's') ? '<a class="fw-semibold text-decoration-none" href="/dependencias/servidor?id=' . (int) substr($id, 1) . '">' . e($nom) . '</a>' : '<code>' . e($nom) . '</code> <span class="badge text-bg-light border fw-normal">fuera del inventario</span>';
$tabla = function (array $ls, string $lado) use ($nodo) {
  if (!$ls) return '<div class="p-3 text-body-secondary small">Nada visto.</div>';
  $h = '<table class="table table-sm mb-0 small align-middle"><thead class="table-light"><tr><th>' . ($lado === 'd' ? 'Destino' : 'Origen') . '</th><th>Puerto</th><th>Servicio</th><th>Proceso</th><th>Fotos</th><th>Última vez</th></tr></thead><tbody>';
  foreach ($ls as $x) $h .= '<tr><td>' . $nodo($x[$lado], $x[$lado . '_nombre']) . '</td><td><code>' . $x['puerto'] . '</code></td><td>' . e($x['servicio']) . '</td><td class="text-body-secondary">'
      . e(implode(' → ', array_filter([$x['proc_cli'], $x['proc_srv']]))) . '</td><td>' . $x['vistas'] . '</td><td>' . fecha($x['ultima'], true) . '</td></tr>';
  return $h . '</tbody></table>';
};
$srvDep = count(array_unique(array_column($imp['dependen'], 'o')));
?>
<div class="atl-card p-3 mb-3 d-flex flex-wrap align-items-center gap-3">
  <div><h5 class="mb-0"><i class="bi bi-bullseye text-primary me-2"></i><?= e($s['hostname']) ?></h5>
    <small class="text-body-secondary"><?= e((string) $s['ip_acceso']) ?> · <?= $fotos ?> foto(s) tomadas<?= $ult ? ' · última corrida ' . fecha($ult['fecha'], true) . ($ult['estado'] !== 'ok' ? ' (error)' : '') : ' · aún sin fotos de este servidor (solo se ve lo que vieron los demás)' ?></small></div>
  <div class="ms-auto d-flex gap-2 flex-wrap">
    <a class="btn btn-sm btn-outline-primary" href="/dependencias?srv=<?= (int) $s['id'] ?>&saltos=2"><i class="bi bi-diagram-2 me-1"></i>Ver a 2 saltos</a>
    <a class="btn btn-sm btn-outline-secondary" href="/dependencias/servidor?id=<?= (int) $s['id'] ?><?= $gest ? '' : '&gestion=1' ?>"><?= $gest ? 'Ocultar' : 'Incluir' ?> SSH, monitoreo y agentes</a>
  </div>
</div>

<div class="alert <?= $srvDep ? 'alert-warning' : 'alert-light border' ?> small">
  <i class="bi bi-exclamation-triangle me-1"></i><b>Si este servidor se cae o se reinicia:</b>
  <?= $srvDep ? "le pega a <b>$srvDep</b> origen(es) que lo consumen (" . e(implode(', ', array_slice(array_unique(array_column($imp['dependen'], 'o_nombre')), 0, 10))) . ')' : 'no se vio a nadie consumiéndolo' ?>.
  Él depende de <b><?= count(array_unique(array_column($imp['depende'], 'd'))) ?></b> destino(s). Lo que no se vio en las fotos (un batch semanal, por ejemplo) no aparece: programa varias corridas para cubrirlo.
</div>

<div class="row g-3 mb-3">
  <div class="col-xl-6"><div class="atl-card h-100"><div class="card-header"><i class="bi bi-box-arrow-in-left me-2"></i>Quién depende de él <small class="text-body-secondary">(se conectan a sus servicios)</small></div><?= $tabla($imp['dependen'], 'o') ?></div></div>
  <div class="col-xl-6"><div class="atl-card h-100"><div class="card-header"><i class="bi bi-box-arrow-right me-2"></i>De qué depende <small class="text-body-secondary">(él se conecta a…)</small></div><?= $tabla($imp['depende'], 'd') ?></div></div>
</div>

<?php $alto = '520px'; $tituloGrafo = 'Comunicación directa'; $vacioGrafo = 'No hay flujos de este servidor todavía.'; require __DIR__ . '/_grafo.php'; ?>
