<?php
use App\Services\Csd;
$tab = 'cobertura'; require __DIR__ . '/_tabs.php';
$cv = $cob['ver'][$ver] ?? null;
$COB = ['auto' => ['Automático', 'success', 'El playbook lo revisa y toma el valor del catálogo'], 'na' => ['N/A del cliente', 'info', 'El cliente lo marcó como no requerido en «Agreed to Value»'],
        'manual' => ['N/A (sin revisión)', 'secondary', 'Ninguna tarea del playbook lo revisa: sale como N/A en los resultados (igual que v5). Se puede automatizar en el playbook']];
$esAdmin = puede('admin');
?>
<?php if ($cob['error']): ?><div class="alert alert-danger"><?= e($cob['error']) ?></div><?php endif ?>
<div class="row g-3 mb-3">
  <?php foreach ($cob['ver'] as $v => $x): ?>
  <div class="col-md-4"><a class="text-decoration-none" href="/csd/cobertura?ver=<?= $v ?>"><div class="atl-card p-3 h-100 <?= $v === $ver ? 'border border-primary border-2' : '' ?>">
    <div class="d-flex align-items-center mb-2"><b class="fs-5 text-body">RHEL <?= $v ?></b>
      <span class="ms-auto small text-body-secondary"><?= e(array_column($catalogo, 'version', 'os')["RHEL$v"] ?? '') ?></span></div>
    <div class="progress mb-2" style="height:14px">
      <?php foreach (['auto', 'na', 'manual'] as $k): ?><div class="progress-bar bg-<?= $COB[$k][1] ?>" style="width:<?= round($x[$k] * 100 / max(1, $x['total']), 1) ?>%" title="<?= $COB[$k][0] ?>: <?= $x[$k] ?>"></div><?php endforeach ?>
    </div>
    <div class="small text-body d-flex flex-wrap gap-2"><span><b><?= $x['total'] ?></b> controles S</span>
      <?php foreach (['auto', 'na', 'manual'] as $k): ?><span class="text-<?= $COB[$k][1] === 'secondary' ? 'body-secondary' : $COB[$k][1] ?>"><b><?= $x[$k] ?></b> <?= mb_strtolower($COB[$k][0]) ?></span><?php endforeach ?></div>
    <?php if ($x['recorridos']): ?><div class="small text-warning-emphasis mt-1"><i class="bi bi-exclamation-triangle me-1"></i><?= $x['recorridos'] ?> con «Agreed» recorrido en el Excel (se usa «Recommended»)</div><?php endif ?>
  </div></a></div>
  <?php endforeach ?>
</div>
<div class="alert alert-light border small"><i class="bi bi-info-circle me-1"></i><b>RHEL 10</b> se evalúa con su propio CSD (RHEL10_v5.0_20260224). Los «Agreed to Value» se definieron el 2026-12-03: igual que RHEL 9 donde el control es equivalente (incluidas las decisiones N/A del cliente) y CIS RHEL 10 Level 1 Server donde no. Las revisiones que solo existen en RHEL 10 están en <code>tasks/rhel10.yml</code>.
  <b>Cuando importes un Excel nuevo</b>, esta pantalla se actualiza sola: los controles nuevos que ninguna tarea revisa aparecen como <b>N/A (sin revisión)</b>.</div>

<div class="atl-card mb-3">
  <div class="card-header d-flex flex-wrap gap-2 align-items-center"><span><i class="bi bi-sliders me-2"></i>Umbrales que usa el playbook</span>
    <span class="small text-body-secondary">Salen del «Agreed to Value» del control indicado; se recalculan al importar el Excel</span>
    <?php if ($esAdmin): ?><form method="post" action="/admin/csd/sincronizar" class="ms-auto"><?= csrf_field() ?><button class="btn btn-sm btn-outline-primary"><i class="bi bi-arrow-repeat me-1"></i>Recalcular con el catálogo</button></form><?php endif ?></div>
  <table class="table table-sm small align-middle mb-0">
    <thead class="table-light"><tr><th>RHEL</th><th>Umbral</th><th>Valor</th><th>De dónde sale</th><th>Texto acordado</th><?= $esAdmin ? '<th></th>' : '' ?></tr></thead><tbody>
    <?php foreach ($params as $p): $val = json_decode($p['valor'], true); ?>
      <tr><td><?= (int) $p['ver'] ?></td><td><?= e(Csd::PARAMS[$p['clave']][0] ?? $p['clave']) ?> <code class="small text-body-secondary"><?= e($p['clave']) ?></code></td>
        <td><b><?= e(is_array($val) ? implode(', ', $val) : $val) ?></b></td>
        <td><?php if ($p['origen'] === 'manual'): ?><span class="badge text-bg-warning" title="por <?= e($p['actualizado_por']) ?> · <?= e($p['actualizado_en']) ?>">Fijado a mano</span>
          <?php elseif ($p['origen'] === 'catalogo'): ?><span class="badge text-bg-success">Catálogo</span> <code class="small"><?= e($p['section_id']) ?></code>
          <?php else: ?><span class="badge text-bg-secondary" title="El Excel no tiene un control con este valor: se usa el de ReporteCsd v5">Valor de v5</span><?= $p['section_id'] ? ' <code class="small">' . e($p['section_id']) . '</code>' : '' ?><?php endif ?></td>
        <td class="text-body-secondary" style="max-width:380px"><?= e(mb_strimwidth((string) $p['texto'], 0, 160, '…')) ?></td>
        <?php if ($esAdmin): ?><td><button type="button" class="btn btn-sm btn-link py-0 pEdit" data-ver="<?= (int) $p['ver'] ?>" data-clave="<?= e($p['clave']) ?>" data-nombre="<?= e(Csd::PARAMS[$p['clave']][0] ?? $p['clave']) ?>"
          data-valor="<?= e(is_array($val) ? implode(', ', $val) : $val) ?>" data-tipo="<?= Csd::PARAMS[$p['clave']][1] ?? 'num' ?>" data-manual="<?= $p['origen'] === 'manual' ? 1 : 0 ?>"><i class="bi bi-pencil"></i></button></td><?php endif ?></tr>
    <?php endforeach ?>
  </tbody></table>
</div>

<?php if ($cv): $lista = array_filter($cv['controles'], fn($c) => $filtro === '' || ($filtro === 'recorrido' ? $c['nota'] : $c['cobertura'] === $filtro)); ?>
<div class="atl-card">
  <div class="card-header d-flex flex-wrap gap-2 align-items-center"><span><i class="bi bi-list-check me-2"></i>Controles RHEL <?= $ver ?> (<?= count($lista) ?>)</span>
    <div class="ms-auto d-flex flex-wrap gap-1 small">
      <?php foreach (['' => 'Todos', 'auto' => 'Automáticos', 'manual' => 'N/A sin revisión', 'na' => 'N/A cliente', 'recorrido' => 'Agreed recorrido'] as $k => $t): ?>
        <a class="btn btn-sm py-0 <?= $filtro === $k ? 'btn-primary' : 'btn-outline-secondary' ?>" href="/csd/cobertura?<?= e(http_build_query(['ver' => $ver, 'c' => $k])) ?>"><?= $t ?></a><?php endforeach ?></div></div>
  <table class="table table-sm table-hover small align-middle mb-0 atl-dt" data-pagina="50">
    <thead class="table-light"><tr><th>Control</th><th>Cobertura</th><th>Parámetro</th><th>Valor acordado (lo que se evalúa)</th></tr></thead><tbody>
    <?php foreach ($lista as $c): [$t, $col, $exp] = $COB[$c['cobertura']]; ?>
      <tr><td class="text-nowrap"><code><?= e($c['id']) ?></code></td><td><span class="badge text-bg-<?= $col ?>" title="<?= e($exp) ?>"><?= $t ?></span></td>
        <td style="min-width:260px"><b><?= e($c['param']) ?></b><div class="text-body-secondary"><?= e($c['heading']) ?></div></td>
        <td style="max-width:420px"><?= e(mb_strimwidth($c['agreed'], 0, 220, '…')) ?><?= $c['nota'] ? '<div class="text-warning-emphasis"><i class="bi bi-exclamation-triangle me-1"></i>' . e($c['nota']) . '</div>' : '' ?></td></tr>
    <?php endforeach ?>
  </tbody></table>
</div>
<?php endif ?>

<?php if ($esAdmin): ?>
<div class="modal fade" id="mParam" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content">
<form method="post" action="/admin/csd/parametro"><?= csrf_field() ?><input type="hidden" name="ver" id="pVer"><input type="hidden" name="clave" id="pClave">
  <div class="modal-header"><h5 class="modal-title"><i class="bi bi-sliders text-primary me-2"></i><span id="pNom"></span> · RHEL <span id="pVer2"></span></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body">
    <label class="form-label" for="pVal">Valor</label><input class="form-control" name="valor" id="pVal" autocomplete="off">
    <div class="form-text" id="pAyuda"></div>
    <div class="alert alert-warning small mt-3 mb-0">Fijarlo a mano manda sobre el catálogo: importar un Excel nuevo <b>no</b> lo cambia. Déjalo vacío y guarda para que vuelva a salir del catálogo.</div>
  </div>
  <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-primary">Guardar</button></div>
</form></div></div></div>
<?php ob_start() ?>
<script>
(() => { const el = id => document.getElementById(id), m = new bootstrap.Modal(el('mParam'));
  document.querySelectorAll('.pEdit').forEach(b => b.addEventListener('click', () => { const d = b.dataset;
    el('pVer').value = d.ver; el('pVer2').textContent = d.ver; el('pClave').value = d.clave; el('pNom').textContent = d.nombre; el('pVal').value = d.manual === '1' ? d.valor : d.valor;
    el('pAyuda').textContent = d.tipo === 'num' ? 'Número entero.' : 'Lista separada por comas (p. ej. Enforcing, Permissive).'; m.show(); }));
})();
</script>
<?php $scripts = ($scripts ?? '') . ob_get_clean() ?>
<?php endif ?>
