<?php /* Pestañas del Healthcheck. Antes del require: $tab = general | clusters | servidor; opcional $repQs. Define $bEst(estado, texto?) */
use App\Services\Salud;
$repQs = $repQs ?? '';
$bEst = function (?string $e, ?string $txt = null): string {
    [$t, $c, $i] = Salud::est($e);
    return '<span class="badge text-bg-' . $c . ($c === 'warning' ? ' text-dark' : '') . ' fw-semibold"><i class="bi bi-' . $i . ' me-1"></i>' . e($txt ?? $t) . '</span>';
}; ?>
<div class="d-flex flex-wrap align-items-center gap-2 mb-3">
<ul class="nav nav-pills gap-1 mb-0">
  <li class="nav-item"><a class="nav-link py-1 <?= $tab === 'general' ? 'active' : '' ?>" href="/salud"><i class="bi bi-heart-pulse me-1"></i>Servidores</a></li>
  <li class="nav-item"><a class="nav-link py-1 <?= $tab === 'clusters' ? 'active' : '' ?>" href="/salud/clusters"><i class="bi bi-diagram-3 me-1"></i>Clusters</a></li>
</ul>
<div class="dropdown ms-auto">
  <button class="btn btn-sm btn-outline-primary dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false"><i class="bi bi-file-earmark-arrow-down me-1"></i>Reporte</button>
  <ul class="dropdown-menu dropdown-menu-end small">
    <?php foreach (($tab === 'clusters' ? ['clusters' => 'Healthcheck de clusters', 'general' => 'Healthcheck de servidores'] : ['general' => 'Healthcheck de servidores' . ($repQs ? ' (este servidor)' : ''), 'clusters' => 'Healthcheck de clusters']) as $t => $tt): ?>
      <li class="px-3 py-1"><div class="fw-semibold"><?= e($tt) ?></div>
        <div class="mt-1 d-flex gap-1">
          <a class="btn btn-sm btn-outline-success py-0" href="/salud/reporte?tipo=<?= $t ?>&f=xlsx<?= $t === 'general' ? e($repQs) : '' ?>"><i class="bi bi-file-earmark-excel me-1"></i>Excel</a>
          <a class="btn btn-sm btn-outline-danger py-0" href="/salud/reporte?tipo=<?= $t ?>&f=pdf<?= $t === 'general' ? e($repQs) : '' ?>"><i class="bi bi-file-earmark-pdf me-1"></i>PDF</a></div></li>
    <?php endforeach ?>
  </ul>
</div>
</div>
