<?php $tab = 'playbook'; require __DIR__ . '/_tabs.php'; $esAdmin = puede('admin'); ?>
<div class="alert alert-light border small"><i class="bi bi-info-circle me-1"></i>Es <b>ReporteCsd v5</b> completo. Los <b>valores</b> (qué controles existen, valor acordado, N/A del cliente y umbrales) no se editan aquí: salen del <a href="/csd/catalogo">catálogo importado</a> en cada medición.
  Edita el playbook solo para cambiar <b>cómo</b> se revisa algo o para automatizar un control que hoy sale N/A porque nadie lo revisa (ver <a href="/csd/cobertura">Cobertura</a>).
  Cada guardado pasa una revisión de sintaxis y queda como versión nueva; se puede regresar a cualquiera. <?= $esAdmin ? '' : '<b>Solo un administrador puede editar.</b>' ?></div>
<div class="row g-3">
  <div class="col-lg-8"><div class="atl-card">
    <div class="card-header"><i class="bi bi-file-earmark-code me-2"></i>Archivos · versión vigente del playbook: <b>v<?= (int) $version ?></b></div>
    <table class="table table-sm table-hover small align-middle mb-0"><thead class="table-light"><tr><th>Archivo</th><th>Qué hace</th><th>Versiones</th><th>Último cambio</th><th class="text-end">Líneas</th></tr></thead><tbody>
    <?php $que = ['site.yml' => 'Playbook principal: orden de tareas, umbrales por defecto y armado del reporte', 'files/csd_normalize.py' => 'Asigna a cada revisión su ID del CSD y calcula el %',
                  'files/csd_report_xlsx.py' => 'Excel del reporte de v5', 'templates/report.html.j2' => 'Reporte HTML de v5'];
    foreach ($vig as $a => $f): ?>
      <tr><td><a href="/csd/playbook/archivo?a=<?= e(urlencode($a)) ?>"><code><?= e($a) ?></code></a></td>
        <td class="text-body-secondary"><?= e($que[$a] ?? (str_starts_with($a, 'tasks/') ? 'Revisiones de ' . basename($a, '.yml') : '')) ?></td>
        <td><?= (int) ($cnt[$a] ?? 1) ?><?= ($cnt[$a] ?? 1) > 1 ? ' <span class="badge text-bg-warning">editado</span>' : '' ?></td>
        <td><?= $f['autor'] === 'v5' ? '<span class="text-body-secondary">original v5</span>' : e($f['autor']) . ' · ' . fecha($f['creado_en'], true) ?></td>
        <td class="text-end"><?= substr_count($f['contenido'], "\n") + 1 ?></td></tr>
    <?php endforeach ?>
    </tbody></table></div></div>
  <div class="col-lg-4"><div class="atl-card">
    <div class="card-header"><i class="bi bi-clock-history me-2"></i>Cambios recientes</div>
    <?php if (!$recientes): ?><div class="p-3 small text-body-secondary">Todavía no se ha editado: es el v5 original.</div><?php endif ?>
    <div class="list-group list-group-flush small">
    <?php foreach ($recientes as $r): ?><a class="list-group-item list-group-item-action" href="/csd/playbook/archivo?<?= e(http_build_query(['a' => $r['archivo'], 'v' => $r['id']])) ?>">
      <div class="d-flex"><code><?= e($r['archivo']) ?></code><span class="ms-auto text-body-secondary">v<?= (int) $r['id'] ?></span></div>
      <div><?= e($r['nota'] ?: 'sin nota') ?></div><div class="text-body-secondary"><?= e($r['autor']) ?> · <?= fecha($r['creado_en'], true) ?></div></a><?php endforeach ?>
    </div></div></div>
</div>
