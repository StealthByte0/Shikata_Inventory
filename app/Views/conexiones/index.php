<?php $sec = fn($ok) => $ok ? '<i class="bi bi-lock-fill text-success" title="Guardado cifrado"></i>' : '<i class="bi bi-dash text-body-secondary"></i>'; ?>
<div class="alert alert-info small"><i class="bi bi-shield-lock me-2"></i>Contraseñas, llaves y passphrases se guardan <b>cifradas</b> (libsodium) con una llave que vive fuera de la base. Nunca se vuelven a mostrar. La recolección es de <b>solo lectura</b> y no deja archivos en los servidores.</div>

<div class="atl-card mb-3">
  <div class="card-header d-flex align-items-center"><span><i class="bi bi-hdd-network me-2"></i>vCenters</span>
    <a class="btn btn-primary btn-sm ms-auto" href="/conexiones/editar?tipo=vcenter"><i class="bi bi-plus-lg me-1"></i>Agregar vCenter</a></div>
  <div class="table-responsive"><table class="table align-middle mb-0">
    <thead><tr><th>Nombre</th><th>Host</th><th>Usuario</th><th>Pass</th><th>Bastión</th><th>Versión / estado</th><th class="text-end"></th></tr></thead><tbody>
    <?php foreach ($vcenters as $v): ?>
      <tr><td><b><?= e($v['nombre']) ?></b><?= $v['activo'] ? '' : ' <span class="badge text-bg-secondary">inactivo</span>' ?></td><td><code><?= e($v['host']) ?>:<?= (int) $v['puerto'] ?></code></td><td><?= e($v['usuario']) ?></td><td><?= $sec(!empty($v['secreto'])) ?></td>
        <td><?= e($v['bastion'] ?? 'directo') ?></td>
        <td class="small" id="vc<?= $v['id'] ?>"><?= $v['ultimo_error'] ? '<span class="text-danger" title="Detalle técnico: ' . e($v['ultimo_error']) . '">' . e(mb_strimwidth(error_humano($v['ultimo_error']), 0, 160, '…')) . '</span>' : e($v['version'] ?? 'sin probar') ?>
          <?php $px = json_decode((string) ($v['permisos_extra'] ?? ''), true); if ($v['permisos_en'] ?? null): ?><div><?= $px
            ? '<span class="badge text-bg-warning" title="' . e(implode(', ', $px)) . '"><i class="bi bi-person-exclamation me-1"></i>' . count($px) . ' privilegios de escritura</span> <span class="text-body-secondary">usa una cuenta con rol «Read-only»</span>'
            : '<span class="badge text-bg-success"><i class="bi bi-shield-check me-1"></i>solo lectura</span>' ?></div><?php endif ?></td>
        <td class="text-end text-nowrap">
          <button class="btn btn-sm btn-outline-success atl-probar" data-id="<?= $v['id'] ?>"><i class="bi bi-plug"></i> Probar</button>
          <a class="btn btn-sm btn-outline-primary" href="/conexiones/editar?tipo=vcenter&id=<?= $v['id'] ?>"><i class="bi bi-pencil"></i></a>
          <form method="post" action="/conexiones/borrar" class="d-inline" onsubmit="return confirm('¿Borrar el vCenter y todas sus VMs del inventario?')"><?= csrf_field() ?><input type="hidden" name="tipo" value="vcenter"><input type="hidden" name="id" value="<?= $v['id'] ?>"><button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button></form>
        </td></tr>
    <?php endforeach ?>
    <?php if (!$vcenters): ?><tr><td colspan="7" class="text-body-secondary">Agrega el vCenter de donde sale la lista de VMs.</td></tr><?php endif ?>
  </tbody></table></div>
</div>

<div class="atl-card mb-3">
  <div class="card-header d-flex align-items-center"><span><i class="bi bi-google me-2"></i>Google Cloud <small class="text-body-secondary fw-normal">· lista de VMs por Cloud Asset Inventory y escaneo de las Linux por IAP</small></span>
    <a class="btn btn-primary btn-sm ms-auto" href="/conexiones/gcp/editar"><i class="bi bi-plus-lg me-1"></i>Agregar GCP</a></div>
  <div class="table-responsive"><table class="table align-middle mb-0">
    <thead><tr><th>Nombre</th><th>Alcance</th><th>Identidad</th><th>Último barrido</th><th class="text-end"></th></tr></thead><tbody>
    <?php foreach ($gcps as $g): ?>
      <tr><td><b><?= e($g['nombre']) ?></b><?= $g['activo'] ? '' : ' <span class="badge text-bg-secondary">inactiva</span>' ?></td><td><code><?= e($g['alcance']) ?></code></td>
        <td class="small"><?= $g['auth'] === 'service_account' ? 'Service account ' . $sec(!empty($g['llave_sa'])) : 'Cuenta de Google <b>' . e($g['cuenta_google'] ?: '— sin capturar —') . '</b>' ?>
          <div><span data-gses="<?= (int) $g['id'] ?>"></span> <button type="button" class="gSesBtn btn btn-sm py-0 d-none" data-id="<?= (int) $g['id'] ?>" data-cuenta="<?= e($g['cuenta_google']) ?>"></button></div></td>
        <td class="small"><?= $g['ultimo_estado'] === 'error' ? '<span class="text-danger" title="Detalle técnico: ' . e((string) $g['ultimo_error']) . '">' . e(mb_strimwidth(error_humano($g['ultimo_error']), 0, 160, '…')) . '</span>' : ($g['ultimo_barrido'] ? '<b>' . (int) $g['vms'] . '</b> VMs · ' . fecha($g['ultimo_barrido'], true) . ' · <a href="/gcp">ver</a>' : 'sin barrer') ?></td>
        <td class="text-end text-nowrap">
          <form method="post" action="/corridas/lanzar" class="d-inline"><?= csrf_field() ?><input type="hidden" name="tipo" value="gcp"><input type="hidden" name="gcp_id" value="<?= (int) $g['id'] ?>"><button class="btn btn-sm btn-outline-success"><i class="bi bi-arrow-repeat"></i> Barrer ahora</button></form>
          <button type="button" class="gPrbBtn btn btn-sm btn-outline-info" data-id="<?= (int) $g['id'] ?>" data-nombre="<?= e($g['nombre']) ?>" title="Revisa gcloud, identidad, permisos y túnel IAP sin cambiar nada"><i class="bi bi-plug"></i> Probar</button>
          <a class="btn btn-sm btn-outline-primary" href="/conexiones/gcp/editar?id=<?= (int) $g['id'] ?>"><i class="bi bi-pencil"></i></a>
          <form method="post" action="/conexiones/gcp/borrar" class="d-inline" onsubmit="return confirm('¿Borrar la conexión y todas sus VMs de GCP del inventario?')"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $g['id'] ?>"><button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button></form>
        </td></tr>
    <?php endforeach ?>
    <?php if (!$gcps): ?><tr><td colspan="5" class="text-body-secondary">Agrega la organización (o carpeta/proyecto) de Google Cloud para traer sus VMs en una sola consulta.</td></tr><?php endif ?>
  </tbody></table></div>
</div>

<div class="atl-card mb-3" data-tour="cadena">
  <div class="card-header d-flex align-items-center"><span><i class="bi bi-people me-2"></i>Usuarios SSH <small class="text-body-secondary fw-normal">· orden en que se prueban en cada VM</small></span>
    <a class="btn btn-primary btn-sm ms-auto" href="/conexiones/editar?tipo=credencial"><i class="bi bi-person-plus me-1"></i>Agregar usuario</a></div>
  <div class="p-3">
    <div class="atl-cadena">
    <?php foreach ($creds as $n => $c): ?>
      <div class="atl-cred <?= $c['activo'] ? '' : 'inactiva' ?>">
        <div class="d-flex align-items-start">
          <span class="atl-cred-n"><?= $n + 1 ?></span>
          <div class="ms-2 flex-grow-1 text-truncate"><b><?= e($c['nombre']) ?></b><div><code><?= e($c['usuario']) ?></code></div></div>
          <div class="d-flex flex-column">
            <?php foreach (['arriba' => 'up', 'abajo' => 'down'] as $dir => $ico): $off = ($dir === 'arriba' && $n === 0) || ($dir === 'abajo' && $n === count($creds) - 1); ?>
              <form method="post" action="/conexiones/mover" class="m-0"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $c['id'] ?>"><input type="hidden" name="dir" value="<?= $dir ?>">
                <button class="btn btn-link btn-sm p-0 px-1 lh-1" <?= $off ? 'disabled' : '' ?> title="<?= $dir === 'arriba' ? 'Probar antes' : 'Probar después' ?>"><i class="bi bi-chevron-<?= $ico ?>"></i></button></form>
            <?php endforeach ?>
          </div>
        </div>
        <div class="small mt-2 d-flex flex-wrap gap-1">
          <span class="badge text-bg-light border"><?= $c['auth'] === 'llave' ? '<i class="bi bi-key-fill"></i> llave' . ($c['passphrase'] ? ' + passphrase' : '') : '<i class="bi bi-asterisk"></i> contraseña' ?> <?= $sec(!empty($c['secreto']) || !empty($c['llave'])) ?></span>
          <span class="badge text-bg-light border"><?= e($c['become']) ?></span>
          <span class="badge text-bg-light border"><i class="bi bi-signpost"></i> <?= e($c['bastion'] ?? 'directo') ?></span>
          <?php if (!$c['activo']): ?><span class="badge text-bg-secondary">inactivo</span><?php endif ?>
        </div>
        <div class="small mt-2"><b><?= (int) $c['usos'] ?></b> servidores entraron con este usuario<?php if ($c['rechazos']): ?> · <span class="text-danger"><?= (int) $c['rechazos'] ?> rechazos en 24 h</span><?php endif ?></div>
        <div class="mt-2 d-flex gap-1">
          <button type="button" class="btn btn-sm btn-outline-success atl-probar-cred" data-id="<?= $c['id'] ?>" data-nombre="<?= e($c['nombre']) ?>"><i class="bi bi-play-circle"></i> Probar</button>
          <a class="btn btn-sm btn-outline-primary" href="/conexiones/editar?tipo=credencial&id=<?= $c['id'] ?>"><i class="bi bi-pencil"></i></a>
          <form method="post" action="/conexiones/borrar" class="d-inline" onsubmit="return confirm('¿Borrar este usuario?')"><?= csrf_field() ?><input type="hidden" name="tipo" value="credencial"><input type="hidden" name="id" value="<?= $c['id'] ?>"><button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button></form>
        </div>
      </div>
      <div class="atl-cadena-flecha"><i class="bi bi-arrow-right"></i><small><?= $n < count($creds) - 1 ? 'si no entra' : '' ?></small></div>
    <?php endforeach ?>
      <a class="atl-cred atl-cred-nueva" href="/conexiones/editar?tipo=credencial"><i class="bi bi-person-plus fs-3"></i><span><?= $creds ? 'Agregar otro usuario' : 'Agregar el primer usuario' ?></span><small>contraseña o llave</small></a>
    </div>
    <p class="small text-body-secondary mb-0 mt-3"><i class="bi bi-info-circle me-1"></i>En cada VM se prueba el usuario 1 en todas sus IPs; si no entra, el 2, y así. Cada usuario se prueba primero en 3 VMs: si las 3 lo rechazan, no se usa en las demás (para no bloquear la cuenta por faillock).</p>
  </div>
</div>

<div class="modal fade" id="mProbar" tabindex="-1"><div class="modal-dialog modal-dialog-centered"><div class="modal-content">
  <div class="modal-header"><h5 class="modal-title"><i class="bi bi-play-circle me-2"></i>Probar <span id="pNom"></span></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body">
    <label class="form-label">¿En qué VM?</label>
    <select class="form-select" id="pVm">
      <?php $grupo = null; foreach ($vmsPrueba as $v): if ($grupo !== $v['dentro']): if ($grupo !== null) echo '</optgroup>'; $grupo = $v['dentro']; ?><optgroup label="<?= $v['dentro'] ? 'Ya en el inventario' : 'Aún sin acceso' ?>"><?php endif ?>
        <option value="<?= $v['id'] ?>"><?= e($v['nombre']) ?> · <?= e($v['ip']) ?></option>
      <?php endforeach; if ($grupo !== null) echo '</optgroup>'; ?>
    </select>
    <div class="form-text">Entra a una sola VM, en solo lectura, por todas sus IPs. Si entra, la VM se agrega al inventario. Si la rechaza, se detiene en el primer intento.</div>
    <div id="pRes" class="mt-3"></div>
  </div>
  <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cerrar</button><button type="button" class="btn btn-success" id="pGo"><i class="bi bi-play-fill"></i> Probar</button></div>
</div></div></div>

<div class="atl-card">
  <div class="card-header d-flex align-items-center"><span><i class="bi bi-signpost me-2"></i>Bastiones (salto SSH, opcional)</span>
    <a class="btn btn-outline-primary btn-sm ms-auto" href="/conexiones/editar?tipo=bastion"><i class="bi bi-plus-lg me-1"></i>Agregar bastión</a></div>
  <div class="table-responsive"><table class="table align-middle mb-0">
    <thead><tr><th>Nombre</th><th>Modo</th><th>Destino</th><th>Autenticación</th><th></th></tr></thead><tbody>
    <?php foreach ($bastiones as $b): ?>
      <tr><td><b><?= e($b['nombre']) ?></b></td><td><?= $b['modo'] === 'alias' ? 'Alias de ~/.ssh/config' : 'Manual' ?></td>
        <td><code><?= e($b['modo'] === 'alias' ? $b['alias'] : "{$b['usuario']}@{$b['host']}:{$b['puerto']}") ?></code></td>
        <td><?= $b['modo'] === 'alias' ? 'la del alias' : e($b['auth']) . ' ' . $sec(!empty($b['secreto']) || !empty($b['llave'])) ?></td>
        <td class="text-end text-nowrap"><a class="btn btn-sm btn-outline-primary" href="/conexiones/editar?tipo=bastion&id=<?= $b['id'] ?>"><i class="bi bi-pencil"></i></a>
          <form method="post" action="/conexiones/borrar" class="d-inline" onsubmit="return confirm('¿Borrar el bastión?')"><?= csrf_field() ?><input type="hidden" name="tipo" value="bastion"><input type="hidden" name="id" value="<?= $b['id'] ?>"><button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button></form></td></tr>
    <?php endforeach ?>
    <?php if (!$bastiones): ?><tr><td colspan="5" class="text-body-secondary">Sin bastiones: Shikata se conecta directo. Agrega uno si el vCenter o los servidores solo se alcanzan por un jump.</td></tr><?php endif ?>
  </tbody></table></div>
</div>
<?php ob_start() ?>
<script>
(() => {
  const el = document.getElementById('mProbar'); if (!el) return;
  const m = new bootstrap.Modal(el); let cred = null;
  const esc = t => { const d = document.createElement('div'); d.textContent = t ?? ''; return d.innerHTML; };
  const nom = {config: 'Falta configurar', ok: 'Entró', red: 'Sin red (no contesta el puerto 22)', auth: 'Credencial rechazada', error: 'Entró pero falló la lectura', fallo: 'Sin respuesta'};
  document.querySelectorAll('.atl-probar-cred').forEach(b => b.addEventListener('click', () => {
    cred = b.dataset.id; document.getElementById('pNom').textContent = '«' + b.dataset.nombre + '»'; document.getElementById('pRes').innerHTML = ''; m.show();
  }));
  document.getElementById('pGo').addEventListener('click', async () => {
    const go = document.getElementById('pGo'), res = document.getElementById('pRes');
    go.disabled = true; res.innerHTML = '<div class="d-flex align-items-center gap-2"><span class="spinner-border spinner-border-sm"></span> Conectando… (puede tardar hasta un minuto por el bastión)</div>';
    const fd = new FormData(); fd.append('id', cred); fd.append('vm_id', document.getElementById('pVm').value); fd.append('_csrf', <?= json_encode(csrf_token()) ?>);
    try {
      const r = await (await fetch('/conexiones/probar-credencial', {method: 'POST', body: fd})).json();
      let h = r.ok ? '<div class="alert alert-success mb-2"><i class="bi bi-check-circle-fill me-1"></i><b>¡Entró!</b> por ' + esc(r.ip) + '</div>'
                   : '<div class="alert alert-danger mb-2"><i class="bi bi-x-circle-fill me-1"></i><b>' + esc(nom[r.tipo] || 'No entró') + '</b><div class="small mt-1 font-monospace">' + esc(r.msg) + '</div></div>';
      if (r.servidor) h += '<table class="table table-sm small mb-2"><tr><th>Hostname</th><td>' + esc(r.servidor.hostname) + '</td></tr><tr><th>SO</th><td>' + esc(r.servidor.so) + '</td></tr><tr><th>Kernel</th><td>' + esc(r.servidor.kernel) + '</td></tr><tr><th>UUID</th><td><code>' + esc(r.servidor.uuid) + '</code> (' + (r.servidor.uuid_fuente === 'so' ? 'del SO' : 'de VMware: sudo no dejó leerlo') + ')</td></tr>'
        + (r.servidor.ultimo_error ? '<tr><th>Aviso</th><td class="text-warning">' + esc(r.servidor.ultimo_error) + '</td></tr>' : '') + '</table><a class="btn btn-sm btn-outline-primary" href="/servidores/ver?id=' + r.servidor.id + '">Ver servidor</a>';
      if ((r.intentos || []).length > 1) h += '<div class="small text-body-secondary mt-2">IPs probadas: ' + r.intentos.map(i => esc(i.ip) + ' → ' + esc(nom[i.resultado] || i.resultado)).join(' · ') + '</div>';
      res.innerHTML = h;
    } catch (e) { res.innerHTML = '<div class="alert alert-danger">Error: ' + esc(String(e)) + '</div>'; }
    go.disabled = false;
  });
})();

document.querySelectorAll('.atl-probar').forEach(b => b.addEventListener('click', async () => {
  const id = b.dataset.id, celda = document.getElementById('vc' + id);
  b.disabled = true; celda.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Probando…';
  const fd = new FormData(); fd.append('id', id); fd.append('_csrf', <?= json_encode(csrf_token()) ?>);
  try { const r = await (await fetch('/conexiones/probar', {method: 'POST', body: fd})).json();
        celda.innerHTML = ''; const s = document.createElement('span'); s.className = r.ok ? 'text-success' : 'text-danger'; s.textContent = r.mensaje || r.error; celda.appendChild(s); }
  catch (e) { celda.textContent = 'Error: ' + e; }
  b.disabled = false;
}));
</script>
<?php $scripts = ob_get_clean() ?>
<?php if ($gcps) { require __DIR__ . '/../gcp/_sesion.php'; $scripts .= $jsSesion; } ?>
