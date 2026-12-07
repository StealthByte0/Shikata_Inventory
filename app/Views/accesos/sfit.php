<?php
use App\Services\Accesos;
$tab = 'sfit'; $repTipo = 'sfit'; require __DIR__ . '/_tabs.php';
$ord = ['no_cumple' => 0, 'warnings' => 1, 'error' => 2, 'no_corrido' => 3, 'cumple' => 4];
$l = array_values($ult); usort($l, fn($a, $b) => [$ord[$a['sfit_estado'] ?: 'no_corrido'], -(int) $a['sfit_error'], strtolower($a['host'])] <=> [$ord[$b['sfit_estado'] ?: 'no_corrido'], -(int) $b['sfit_error'], strtolower($b['host'])]);
$cnt = array_count_values(array_map(fn($e) => $e['sfit_estado'] ?: 'no_corrido', $ult));
?>
<div class="row g-3 mb-3">
  <?php foreach (['cumple', 'warnings', 'no_cumple', 'error'] as $k): [$t, $c, $ic] = Accesos::SFIT[$k]; $n = ($cnt[$k] ?? 0) + ($k === 'error' ? ($cnt['no_corrido'] ?? 0) : 0); ?>
    <div class="col-6 col-md-3"><div class="sg-kpi"><i class="bi bi-<?= $ic ?> ico" style="background:var(--bs-<?= $c ?>-bg-subtle);color:var(--bs-<?= $c ?>)"></i><div><div class="v"><?= (int) $n ?></div><div class="t"><?= $k === 'error' ? 'Sin SFIT o no se pudo correr' : e($t) ?></div></div></div></div>
  <?php endforeach ?>
</div>
<div class="row g-3">
  <div class="col-xl-7"><div class="atl-card h-100">
    <div class="card-header"><i class="bi bi-hdd-stack me-2"></i>Veredicto por servidor</div>
    <div class="px-3 py-2 small text-body-secondary border-bottom">SFIT es el que dice si sudo cumple los lineamientos: cuentan los errores y warnings que quedan después del filtro global. Las entradas del cliente (CUST) se ven aparte.</div>
    <table class="table table-sm table-hover mb-0 small align-middle atl-dt atl-izq" data-pagina="50">
      <thead class="table-light"><tr><th>Servidor</th><th>SFIT</th><th>Errores</th><th>Warnings</th><th>Cliente / atención</th><th>Plantillas</th></tr></thead>
      <tbody><?php foreach ($l as $e): $st = $e['sfit_estado'] ?: 'no_corrido'; [$t, $c, $ic] = Accesos::SFIT[$st]; $i = json_decode((string) $e['info'], true) ?: []; $m = $map[$e['servidor_id']] ?? []; ?>
        <tr><td><a class="fw-semibold text-decoration-none" href="/accesos/servidor?id=<?= (int) $e['servidor_id'] ?>"><?= e($e['host']) ?></a><?= !empty($m['prod']) ? ' <span class="badge text-bg-danger">PROD</span>' : '' ?><div class="text-body-secondary"><?= e($m['sitio'] ?? '') ?></div></td>
          <td data-order="<?= $ord[$st] ?>"><span class="badge text-bg-<?= $c ?><?= $c === 'light' ? ' border' : '' ?>"><i class="bi bi-<?= $ic ?> me-1"></i><?= e($t) ?></span><?= $e['sfit_detalle'] ? '<div class="text-body-secondary" style="max-width:240px;white-space:normal">' . e($e['sfit_detalle']) . '</div>' : '' ?></td>
          <td><?= $e['sfit_error'] ?? '' ?></td><td><?= $e['sfit_warning'] ?? '' ?></td><td><?= $e['sfit_attention'] ?? '' ?></td>
          <td style="white-space:normal;max-width:320px" class="text-body-secondary"><?= e(trim((string) ($i['plantillas'] ?? ''))) ?><?= ($i['epm'] ?? '') === 'si' ? ' <span class="badge text-bg-info">EPM</span>' : '' ?></td></tr>
      <?php endforeach ?></tbody>
    </table></div></div>
  <div class="col-xl-5"><div class="atl-card h-100">
    <div class="card-header"><i class="bi bi-list-ol me-2"></i>Hallazgos más comunes</div>
    <table class="table table-sm mb-0 small align-middle">
      <thead class="table-light"><tr><th>Código</th><th>Severidad</th><th>Mensaje</th><th>Servidores</th></tr></thead>
      <tbody><?php foreach ($codigos as $k): ?>
        <tr><td><code><?= e($k['codigo']) ?></code></td><td><span class="badge text-bg-<?= ['ERROR' => 'danger', 'WARNING' => 'warning', 'ATTENTION' => 'info'][$k['severidad']] ?? 'secondary' ?>"><?= e($k['severidad'] === 'CUST' ? 'CLIENTE' : $k['severidad']) ?></span></td>
          <td style="white-space:normal"><?= e(mb_strimwidth((string) $k['mensaje'], 0, 160, '…')) ?></td><td><b><?= (int) $k['servidores'] ?></b></td></tr>
      <?php endforeach ?><?php if (!$codigos): ?><tr><td colspan="4" class="text-body-secondary">Sin hallazgos.</td></tr><?php endif ?></tbody>
    </table></div></div>
</div>
