<?php use App\Services\Cadena; ?>
<div class="atl-card mb-3"><div class="p-3">
  <p class="mb-2">Cada registro de la <b>bitácora</b>, de los <b>cambios de VMware y GCP</b> y de los <b>eventos del vCenter</b> lleva un sello
    (HMAC-SHA256) que depende del registro anterior y de una llave que vive fuera de la base (<code>storage/llaves/maestra.key</code>).
    Si alguien edita o borra un registro directamente en la base, la cadena se rompe en ese punto y aquí se ve cuál.</p>
  <ul class="small text-body-secondary mb-3">
    <li>Shikata la verifica sola una vez al día (programador) y, si algo no cuadra, lo deja en la bitácora y avisa por los canales de <a href="/admin/alertas">Alertas</a>.</li>
    <li>Borrar un vCenter o una conexión de GCP borra también sus cambios: eso aparecerá aquí como registros faltantes.</li>
    <li>Un «hueco de numeración» es un id que se gastó sin guardar nada (por ejemplo, un evento del vCenter que ya estaba guardado). No es un borrado: si alguien borrara registros sellados, el siguiente dejaría de cuadrar con su sello.</li>
    <li>Límite: quien tenga la llave maestra y acceso a la base podría rehacer toda la cadena. Para que ni así se pueda, conviene mandar las alertas a otro sistema (Teams, correo o SIEM).</li>
  </ul>
  <form method="post" class="d-flex align-items-center gap-3"><?= csrf_field() ?><button class="btn btn-primary"><i class="bi bi-patch-check me-1"></i>Verificar ahora</button>
    <?php if ($ultima): ?><span class="small text-body-secondary">Última verificación: <?= fecha($ultima['fecha'], true) ?> · <?= e($ultima['detalle']) ?></span><?php endif ?></form>
</div></div>
<?php if ($res): ?>
<div class="atl-card"><div class="table-responsive"><table class="table table-sm align-middle mb-0">
  <thead><tr><th>Registro</th><th>Resultado</th><th class="text-end">Sellados</th><th>Detalle</th></tr></thead><tbody>
  <?php foreach ($res as $r): ?>
    <tr><td class="fw-semibold"><?= e($r['nombre']) ?></td>
      <td><?= $r['ok'] ? '<span class="badge text-bg-success"><i class="bi bi-check-circle me-1"></i>Íntegro</span>' : '<span class="badge text-bg-danger"><i class="bi bi-exclamation-octagon me-1"></i>Alterado</span>' ?></td>
      <td class="text-end"><?= number_format($r['sellados']) ?><?= $r['ultimo'] ? '<div class="small text-body-secondary">hasta #' . (int) $r['ultimo'] . '</div>' : '' ?></td>
      <td class="small"><?php
        $d = [];
        if ($r['n_alterados']) $d[] = '<span class="text-danger">' . $r['n_alterados'] . ' registro(s) editados: #' . implode(', #', $r['alterados']) . '</span>';
        if ($r['faltan']) $d[] = '<span class="text-danger">Faltan (borrados): ' . e(implode(', ', $r['faltan'])) . '</span>';
        if ($r['sin_sello']) $d[] = $r['sin_sello'] . ' sin sellar todavía';
        if (!empty($r['huecos'])) $d[] = '<span class="text-body-secondary">' . number_format($r['huecos']) . ' número(s) de id sin usar: huecos de numeración, no registros borrados.</span>';
        echo $d ? implode('<br>', $d) : '<span class="text-body-secondary">Sin diferencias.</span>';
      ?></td></tr>
  <?php endforeach ?>
</tbody></table></div></div>
<?php endif ?>
