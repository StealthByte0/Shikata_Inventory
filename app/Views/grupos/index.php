<?php
use App\Services\GruposApp;
$colorPct = fn($p) => $p === null ? 'secondary' : ($p >= 90 ? 'success' : ($p >= 80 ? 'warning' : 'danger'));
$nSrv = array_sum(array_column($grupos, 'n'));   // un servidor en dos grupos cuenta en ambos
$crit = array_sum(array_map(fn($g) => $g['res']['cve']['criticos'], $grupos));
$sinMedir = count(array_filter($grupos, fn($g) => $g['n'] && !$g['res']['csd']));
?>
<div class="d-flex flex-wrap align-items-center gap-2 mb-3">
  <p class="text-body-secondary small mb-0 me-auto" style="max-width:760px">Junta los servidores que forman un mismo aplicativo (web, aplicación, base de datos…) para ver y reportar su
    cumplimiento (CSD / CIS), vulnerabilidades y software <b>como uno solo</b>. Un servidor puede estar en varios grupos.</p>
  <?php if (puede('operador')): ?>
    <?php if ($conAplicativo): ?>
    <form method="post" action="/grupos/aplicativo" onsubmit="return confirm('Se crea un grupo por cada valor de la columna «Aplicativo» del inventario (<?= (int) $conAplicativo ?>) y se meten ahí sus servidores. Los grupos que ya existan solo reciben los servidores que les falten. ¿Continuar?')">
      <?= csrf_field() ?><button class="btn btn-outline-secondary btn-sm"><i class="bi bi-magic me-1"></i>Crear desde «Aplicativo» (<?= (int) $conAplicativo ?>)</button></form>
    <?php endif ?>
    <button class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#mGrupo"><i class="bi bi-plus-lg me-1"></i>Nuevo grupo</button>
  <?php endif ?>
</div>

<?php if ($grupos): ?>
<div class="row g-3 mb-3">
  <?php foreach ([['grid-1x2', count($grupos), 'Grupos de aplicación', 'primary'], ['hdd-stack', $nSrv, 'Servidores en grupos', 'info'],
                 ['bug', $crit, 'Hallazgos críticos (CVE) en los grupos', $crit ? 'danger' : 'success'], ['shield-exclamation', $sinMedir, 'Grupos sin medición de cumplimiento', $sinMedir ? 'warning' : 'success']] as [$i, $n, $t, $c]): ?>
    <div class="col-6 col-lg-3"><div class="sg-kpi"><i class="bi bi-<?= $i ?> ico" style="background:var(--bs-<?= $c ?>-bg-subtle);color:var(--bs-<?= $c ?>)"></i><div><div class="v"><?= number_format($n) ?></div><div class="t"><?= $t ?></div></div></div></div>
  <?php endforeach ?>
</div>

<div class="row g-3">
  <?php foreach ($grupos as $g): $r = $g['res']; ?>
  <div class="col-md-6 col-xl-4">
    <a href="/grupos/ver?id=<?= (int) $g['id'] ?>" class="text-decoration-none text-reset">
    <div class="atl-card p-3 h-100">
      <div class="d-flex align-items-start gap-2 mb-1">
        <h6 class="mb-0 me-auto"><i class="bi bi-grid-1x2 me-2 text-primary"></i><?= e($g['nombre']) ?></h6>
        <?php if ($g['criticidad']): ?><span class="badge text-bg-<?= GruposApp::CRITICIDAD[$g['criticidad']] ?>">criticidad <?= e($g['criticidad']) ?></span><?php endif ?>
      </div>
      <div class="small text-body-secondary mb-2"><?= (int) $g['n'] ?> servidor(es)<?= $g['responsable'] ? ' · ' . e($g['responsable']) : '' ?></div>
      <?php if ($g['descripcion']): ?><div class="small mb-2 text-truncate" title="<?= e($g['descripcion']) ?>"><?= e($g['descripcion']) ?></div><?php endif ?>
      <div class="d-flex flex-wrap gap-1 small">
        <?php foreach ($r['csd'] as $e => $c): ?>
          <span class="badge text-bg-<?= $colorPct($c['prom']) ?>" title="<?= $c['medidos'] ?> de <?= $r['n'] ?> medidos · mínimo <?= $c['min'] ?> %"><?= e($estandares[$e]['nombre'] ?? "Estándar $e") ?> <?= $c['prom'] ?> %</span>
        <?php endforeach ?>
        <?php if (!$r['csd']): ?><span class="badge text-bg-light border fw-normal">Sin medición de cumplimiento</span><?php endif ?>
        <?php if ($r['cve']['escaneados']): ?>
          <span class="badge text-bg-<?= $r['cve']['criticos'] ? 'danger' : ($r['cve']['importantes'] ? 'warning' : 'success') ?>" title="Avisos en <?= $r['cve']['escaneados'] ?> servidor(es) escaneados"><i class="bi bi-bug me-1"></i><?= $r['cve']['criticos'] ?> críticos · <?= $r['cve']['importantes'] ?> importantes</span>
        <?php else: ?><span class="badge text-bg-light border fw-normal">Sin escaneo de CVE</span><?php endif ?>
        <?php if ($r['dsc']): ?><span class="badge text-bg-light border fw-normal"><i class="bi bi-radar me-1"></i>software en <?= $r['dsc'] ?></span><?php endif ?>
      </div>
    </div></a>
  </div>
  <?php endforeach ?>
</div>
<?php else: ?>
<div class="atl-card p-4 text-center">
  <i class="bi bi-grid-1x2 display-6 text-primary"></i>
  <h5 class="mt-2">Aún no hay grupos de aplicación</h5>
  <p class="text-body-secondary small mx-auto" style="max-width:620px">Ejemplo: el grupo «Portal de clientes» con sus 2 servidores web, 3 de aplicación y 2 de base de datos.
    Al juntarlos ves en un solo lugar su cumplimiento CSD / CIS Nivel 1 y 2, sus vulnerabilidades, qué software traen y sacas un Excel del aplicativo completo.</p>
  <?php if (puede('operador')): ?><button class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#mGrupo"><i class="bi bi-plus-lg me-1"></i>Crear el primero</button><?php endif ?>
</div>
<?php endif ?>

<?php $g = null; require __DIR__ . '/_form.php'; ?>
