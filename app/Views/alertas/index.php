<?php
use App\Services\{Alertas, Barrido};
?>
<div class="d-flex flex-wrap align-items-center gap-2 mb-3">
  <div class="text-body-secondary small"><i class="bi bi-info-circle me-1"></i>Al terminar cada barrido de VMware o GCP, Shikata avisa aquí los cambios que elijas (un mensaje por barrido).
    Las URL de los webhooks y las contraseñas SMTP se guardan cifradas.</div>
  <button class="btn btn-primary btn-sm ms-auto" onclick="canalEditar()"><i class="bi bi-plus-lg me-1"></i>Nuevo canal</button>
</div>

<div class="atl-card mb-3">
  <div class="card-header"><i class="bi bi-bell me-2"></i>Canales</div>
  <?php if (!$canales): ?>
    <div class="p-4 text-center text-body-secondary"><i class="bi bi-bell-slash fs-1 d-block mb-2"></i>Todavía no hay canales: los cambios solo se ven en la página <a href="/cambios">Cambios</a>.
      <div class="small mt-1">En Teams: en el canal, <b>Workflows → «Publicar en un canal cuando se reciba una solicitud de webhook»</b> y pega aquí la URL que te da.</div></div>
  <?php else: ?>
  <div class="table-responsive"><table class="table table-sm table-hover align-middle mb-0">
    <thead><tr><th>Nombre</th><th>Tipo</th><th>Avisa</th><th>Último envío</th><th class="text-end"></th></tr></thead><tbody>
    <?php foreach ($canales as $c): $tp = json_decode((string) $c['tipos'], true) ?: []; ?>
      <tr class="<?= $c['activo'] ? '' : 'opacity-50' ?>">
        <td class="fw-semibold"><?= e($c['nombre']) ?><?= $c['activo'] ? '' : ' <span class="badge text-bg-secondary fw-normal">en pausa</span>' ?>
          <?= $c['tipo'] === 'correo' ? '<div class="small text-body-secondary fw-normal">' . e($c['destino']) . '</div>' : '' ?></td>
        <td><i class="bi bi-<?= Alertas::CANALES[$c['tipo']][1] ?? 'bell' ?> me-1"></i><?= e(Alertas::CANALES[$c['tipo']][0] ?? $c['tipo']) ?></td>
        <td class="small"><?= implode(' ', array_map(fn($t) => cambio_badge($t), $tp)) ?><?= in_array('apagada', $tp, true) && $c['apagadas_solo_prod'] ? '<div class="text-body-secondary">apagadas: solo producción</div>' : '' ?></td>
        <td class="small"><?= $c['ultimo_envio'] ? fecha($c['ultimo_envio'], true) : '—' ?><?= $c['ultimo_error'] ? '<div class="text-danger">' . e($c['ultimo_error']) . '</div>' : '' ?></td>
        <td class="text-end text-nowrap">
          <form method="post" action="/admin/alertas/probar" class="d-inline"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $c['id'] ?>"><button class="btn btn-sm btn-outline-primary" title="Mandar prueba"><i class="bi bi-send"></i></button></form>
          <button class="btn btn-sm btn-outline-secondary" title="Editar" onclick='canalEditar(<?= e(json_encode(['id' => (int) $c['id'], 'nombre' => $c['nombre'], 'tipo' => $c['tipo'], 'destino' => $c['destino'], 'tipos' => $tp,
            'apagadas_solo_prod' => (int) $c['apagadas_solo_prod'], 'config' => json_decode((string) $c['config'], true) ?: new stdClass])) ?>)'><i class="bi bi-pencil"></i></button>
          <form method="post" action="/admin/alertas/activar" class="d-inline"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $c['id'] ?>"><button class="btn btn-sm btn-outline-<?= $c['activo'] ? 'warning' : 'success' ?>" title="<?= $c['activo'] ? 'Pausar' : 'Activar' ?>"><i class="bi bi-<?= $c['activo'] ? 'pause-fill' : 'play-circle' ?>"></i></button></form>
          <form method="post" action="/admin/alertas/borrar" class="d-inline" onsubmit="return confirm('¿Borrar el canal?')"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $c['id'] ?>"><button class="btn btn-sm btn-outline-danger" title="Borrar"><i class="bi bi-trash"></i></button></form>
        </td></tr>
    <?php endforeach ?>
  </tbody></table></div>
  <?php endif ?>
</div>

<?php if ($envios): ?>
<div class="atl-card">
  <div class="card-header"><i class="bi bi-clock-history me-2"></i>Últimos envíos</div>
  <div class="table-responsive"><table class="table table-sm align-middle mb-0 small"><thead><tr><th>Fecha</th><th>Canal</th><th>Barrido</th><th>Cambios</th><th>Resultado</th></tr></thead><tbody>
  <?php foreach ($envios as $x): ?>
    <tr><td><?= fecha($x['fecha'], true) ?></td><td><?= e($x['canal'] ?? '(borrado)') ?></td><td><?= $x['corrida_id'] ? '<a href="/corridas/ver?id=' . (int) $x['corrida_id'] . '">#' . (int) $x['corrida_id'] . '</a>' : '' ?></td>
      <td><?= (int) $x['n_cambios'] ?></td><td><?= $x['ok'] ? '<span class="text-success"><i class="bi bi-check-circle me-1"></i>enviado</span>' : '<span class="text-danger"><i class="bi bi-x-circle me-1"></i>' . e($x['error']) . '</span>' ?></td></tr>
  <?php endforeach ?>
  </tbody></table></div>
</div>
<?php endif ?>

<div class="modal fade" id="mCanal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable"><div class="modal-content">
<form method="post" action="/admin/alertas/guardar"><?= csrf_field() ?><input type="hidden" name="id" id="aId">
  <div class="modal-header"><h5 class="modal-title"><i class="bi bi-bell text-primary me-2"></i><span id="aTit">Nuevo canal</span></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body"><div class="row g-3">
    <div class="col-md-6"><label class="form-label small">Nombre</label><input class="form-control" name="nombre" id="aNom" maxlength="80" placeholder="p. ej. Canal de infraestructura"></div>
    <div class="col-md-6"><label class="form-label small">Tipo</label><select class="form-select" name="tipo" id="aTipo" onchange="canalTipo()">
      <?php foreach (Alertas::CANALES as $k => [$n]): ?><option value="<?= $k ?>"><?= e($n) ?></option><?php endforeach ?></select></div>
    <div class="col-12 a-web"><label class="form-label small">URL del webhook</label><input class="form-control font-monospace" name="secreto" id="aUrl" autocomplete="off" placeholder="https://…">
      <div class="form-text" id="aUrlAyuda">Se guarda cifrada. Al editar, déjala vacía para conservar la actual.</div></div>
    <div class="col-12 a-web"><label class="form-label small">Proxy de salida (opcional)</label><input class="form-control" name="proxy" id="aProxy" placeholder="http://proxy:3128"></div>
    <div class="col-12 a-mail"><label class="form-label small">Destinatarios (separados por coma)</label><input class="form-control" name="destino" id="aDest"></div>
    <div class="col-md-6 a-mail"><label class="form-label small">Servidor SMTP</label><input class="form-control" name="smtp_host" id="aHost"></div>
    <div class="col-md-2 a-mail"><label class="form-label small">Puerto</label><input class="form-control" name="smtp_puerto" id="aPuerto" value="587"></div>
    <div class="col-md-4 a-mail"><label class="form-label small">Cifrado</label><select class="form-select" name="smtp_tls" id="aTls"><option value="starttls">STARTTLS (587)</option><option value="ssl">TLS directo (465)</option><option value="ninguno">Ninguno (relevo interno, 25)</option></select></div>
    <div class="col-md-6 a-mail"><label class="form-label small">Remitente</label><input class="form-control" name="remitente" id="aDe" placeholder="shikata@…"></div>
    <div class="col-md-6 a-mail"><label class="form-label small">Usuario SMTP (vacío = sin autenticación)</label><input class="form-control" name="smtp_usuario" id="aUsr" autocomplete="off"></div>
    <div class="col-md-6 a-mail"><label class="form-label small">Contraseña SMTP</label><input class="form-control" type="password" name="secreto" id="aPass" autocomplete="new-password" disabled><div class="form-text">Al editar, vacía = se conserva.</div></div>
    <div class="col-md-6 a-mail d-flex align-items-end"><div class="form-check"><input class="form-check-input" type="checkbox" name="smtp_sin_verificar" value="1" id="aNoVer"><label class="form-check-label small" for="aNoVer">No verificar el certificado TLS</label></div></div>
    <div class="col-12"><label class="form-label small">Avisar estos cambios</label><div class="d-flex flex-wrap gap-2">
      <?php foreach (Barrido::TIPOS as $k => [$n, $ic, $col]): ?>
        <div class="form-check form-check-inline me-2"><input class="form-check-input a-tipo" type="checkbox" name="tipos[]" value="<?= $k ?>" id="aT<?= $k ?>"><label class="form-check-label small" for="aT<?= $k ?>"><i class="bi bi-<?= $ic ?> text-<?= $col ?> me-1"></i><?= e($n) ?></label></div>
      <?php endforeach ?></div></div>
    <div class="col-12"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="apagadas_solo_prod" value="1" id="aProd" checked><label class="form-check-label small" for="aProd">«Se apagó» solo si la VM es de <b>producción</b> (según Ambientes)</label></div></div>
  </div></div>
  <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-primary"><i class="bi bi-check-lg me-1"></i>Guardar</button></div>
</form></div></div></div>

<?php ob_start() ?>
<script>
(() => {
  const el = id => document.getElementById(id), DEF = <?= json_encode(Alertas::DEFECTO) ?>;
  window.canalTipo = () => {
    const m = el('aTipo').value === 'correo';
    document.querySelectorAll('.a-web').forEach(x => x.classList.toggle('d-none', m));
    document.querySelectorAll('.a-mail').forEach(x => x.classList.toggle('d-none', !m));
    el('aUrl').disabled = m; el('aPass').disabled = !m;
  };
  window.canalEditar = (c) => {
    const k = c?.config || {};
    el('aTit').textContent = c ? 'Editar canal' : 'Nuevo canal';
    el('aId').value = c?.id ?? ''; el('aNom').value = c?.nombre ?? ''; el('aTipo').value = c?.tipo ?? 'teams';
    el('aUrl').value = ''; el('aPass').value = ''; el('aUrl').placeholder = c ? '(se conserva la actual)' : 'https://…';
    el('aProxy').value = k.proxy ?? ''; el('aDest').value = c?.destino ?? ''; el('aHost').value = k.smtp_host ?? ''; el('aPuerto').value = k.smtp_puerto ?? 587;
    el('aTls').value = k.smtp_tls ?? 'starttls'; el('aDe').value = k.remitente ?? ''; el('aUsr').value = k.smtp_usuario ?? ''; el('aNoVer').checked = !!k.smtp_sin_verificar;
    const t = c?.tipos ?? DEF; document.querySelectorAll('.a-tipo').forEach(x => x.checked = t.includes(x.value));
    el('aProd').checked = c ? !!c.apagadas_solo_prod : true;
    canalTipo(); bootstrap.Modal.getOrCreateInstance(el('mCanal')).show();
  };
})();
</script>
<?php $scripts = ($scripts ?? '') . ob_get_clean(); ?>
