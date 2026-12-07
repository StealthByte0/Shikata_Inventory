<?php
use App\Services\CisAplicar;
$tab = 'perfiles'; require __DIR__ . '/_tabs.php';
?>
<div class="d-flex flex-wrap gap-2 mb-3">
  <a class="btn btn-sm btn-primary" href="/cis/perfil?base=l1"><i class="bi bi-plus-lg me-1"></i>Nuevo perfil desde CIS Nivel 1</a>
  <a class="btn btn-sm btn-outline-primary" href="/cis/perfil?base=l2"><i class="bi bi-plus-lg me-1"></i>Nuevo perfil desde CIS Nivel 2</a>
</div>
<div class="atl-card">
  <table class="table table-sm align-middle mb-0 small">
    <thead class="table-light"><tr><th>Perfil</th><th>Base</th><th class="text-end">Reglas que aplica</th><th class="text-end">Excluidas</th><th>Actualizado</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($perfiles as $p): ?>
      <tr>
        <td><a href="/cis/perfil?c=<?= e($p['clave']) ?>"><b><?= e($p['nombre']) ?></b></a><?= $p['id'] ? '' : ' <span class="badge text-bg-secondary">incluido</span>' ?>
          <?php if ($p['notas']): ?><div class="text-body-secondary"><?= e(mb_strimwidth((string) $p['notas'], 0, 140, '…')) ?></div><?php endif ?></td>
        <td><?= e(CisAplicar::BASES[$p['base']]['nombre']) ?></td>
        <td class="text-end"><b><?= $p['aplica'] ?></b> <span class="text-body-secondary">de <?= $p['total'] ?></span></td>
        <td class="text-end"><?= count($p['excluidas']) ?></td>
        <td><?= !empty($p['actualizado_en']) ? fecha($p['actualizado_en'], true) : '—' ?></td>
        <td class="text-end text-nowrap">
          <a class="btn btn-sm btn-outline-secondary py-0" href="/cis/perfil?c=<?= e($p['clave']) ?>"><?= $p['id'] ? '<i class="bi bi-pencil"></i> Editar' : '<i class="bi bi-eye"></i> Ver / copiar' ?></a>
          <?php if ($p['id']): ?><button type="button" class="btn btn-sm btn-outline-danger py-0" data-bs-toggle="modal" data-bs-target="#mBorrar" data-id="<?= (int) $p['id'] ?>" data-nombre="<?= e($p['nombre']) ?>"><i class="bi bi-trash"></i></button><?php endif ?>
        </td>
      </tr>
    <?php endforeach ?>
    </tbody>
  </table>
  <p class="small text-body-secondary px-3 py-2 mb-0 border-top"><i class="bi bi-info-circle me-1"></i>Los perfiles incluidos son CIS Nivel 1 y Nivel 2 <b>sin las reglas de riesgo alto</b>. Para cambiar qué se aplica, crea un perfil propio: marcas o desmarcas cada regla y le das Guardar.
    Las reglas salen del scap-security-guide (SSG) de RHEL <?= e(implode(' y ', CisAplicar::versiones())) ?>.</p>
</div>

<div class="modal fade" id="mBorrar" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content">
<form method="post" action="/cis/perfil/borrar"><?= csrf_field() ?><input type="hidden" name="id" id="bId">
  <div class="modal-header"><h5 class="modal-title">Eliminar perfil</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body small">¿Eliminar el perfil <b id="bNom"></b>? El historial de simulaciones y aplicaciones se conserva.</div>
  <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-danger">Eliminar</button></div>
</form></div></div></div>
<?php ob_start() ?>
<script>
document.getElementById('mBorrar').addEventListener('show.bs.modal', e => { const b = e.relatedTarget;
  document.getElementById('bId').value = b.dataset.id; document.getElementById('bNom').textContent = b.dataset.nombre; });
</script>
<?php $scripts = ($scripts ?? '') . ob_get_clean() ?>
