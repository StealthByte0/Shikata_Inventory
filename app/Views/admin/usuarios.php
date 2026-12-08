<?php use App\Core\Auth; $ico = ['admin' => 'shield-fill-check', 'operador' => 'tools', 'consulta' => 'eye']; ?>
<?php if ($temporal): ?>
<div class="atl-temporal d-flex flex-wrap align-items-center gap-3">
  <i class="bi bi-key-fill fs-2" style="color:var(--accent)"></i>
  <div class="flex-grow-1">
    <b>Contraseña temporal de <?= e($temporal['usuario']) ?></b>
    <div class="small text-body-secondary">Cópiala y compártela por un canal seguro. <b>No se volverá a mostrar.</b> Al entrar, Shikata le pedirá cambiarla.</div>
  </div>
  <code id="tmpPass"><?= e($temporal['pass']) ?></code>
  <button class="btn btn-primary btn-sm" type="button" onclick="navigator.clipboard.writeText(document.getElementById('tmpPass').textContent);this.innerHTML='<i class=&quot;bi bi-check2&quot;></i> Copiada'"><i class="bi bi-clipboard"></i> Copiar</button>
</div>
<?php endif ?>

<div class="atl-roles">
  <?php foreach (Auth::ROLES as $k => [$nom, $desc]): ?>
    <div class="r"><i class="bi bi-<?= $ico[$k] ?>"></i><span class="atl-rol <?= $k ?>"><?= e($nom) ?></span><b class="mt-2"><?= (int) ($porRol[$k] ?? 0) ?></b><p><?= e($desc) ?></p></div>
  <?php endforeach ?>
</div>

<div class="atl-card">
  <div class="card-header d-flex align-items-center">
    <span><i class="bi bi-people me-2"></i>Usuarios de Shikata <small class="text-body-secondary fw-normal">(<?= count($filas) ?>)</small></span>
    <a class="btn btn-primary btn-sm ms-auto" href="/admin/usuarios/nuevo"><i class="bi bi-person-plus me-1"></i>Nuevo usuario</a>
  </div>
  <div class="table-responsive">
  <table class="table table-hover align-middle mb-0">
    <thead><tr><th>Usuario</th><th>Rol</th><th>Estado</th><th>Último acceso</th><th>Alta</th><th class="text-end">Acciones</th></tr></thead>
    <tbody>
    <?php foreach ($filas as $f):
      $bloq = $f['bloqueado_hasta'] && strtotime($f['bloqueado_hasta']) > time(); $soyYo = (int) $f['id'] === (int) $yo['id']; ?>
      <tr class="<?= $f['activo'] ? '' : 'opacity-50' ?>">
        <td><div class="d-flex align-items-center gap-2"><?= avatar($f) ?>
          <div class="lh-sm"><b><?= e($f['nombre']) ?></b><?= $soyYo ? ' <span class="badge text-bg-light border">tú</span>' : '' ?><?= ($f['origen'] ?? 'local') === 'sso' ? ' <span class="badge text-bg-info" title="Entra con inicio de sesión único">SSO</span>' : '' ?><br><small class="text-body-secondary"><?= e($f['usuario']) ?><?= $f['correo'] ? ' · ' . e($f['correo']) : '' ?></small></div></div></td>
        <td><span class="atl-rol <?= e($f['rol']) ?>"><i class="bi bi-<?= $ico[$f['rol']] ?>"></i><?= e(Auth::ROLES[$f['rol']][0]) ?></span></td>
        <td><?php if (!$f['activo']): ?><span class="badge text-bg-secondary">Inactivo</span>
            <?php elseif ($bloq): ?><span class="badge text-bg-danger" title="hasta <?= fecha($f['bloqueado_hasta'], true) ?>"><i class="bi bi-lock"></i> Bloqueado</span>
            <?php elseif ((int) $f['cambiar_pass']): ?><span class="badge text-bg-warning">Contraseña temporal</span>
            <?php else: ?><span class="badge text-bg-success">Activo</span><?php endif ?></td>
        <td class="nowrap"><?= fecha($f['ultimo_acceso'], true) ?></td>
        <td class="nowrap"><?= fecha($f['creado_en']) ?><?= $f['creador'] ? '<br><small class="text-body-secondary">por ' . e($f['creador']) . '</small>' : '' ?></td>
        <td class="text-end nowrap">
          <a class="btn btn-sm btn-outline-secondary" href="/admin/usuarios/editar?id=<?= $f['id'] ?>" title="Editar"><i class="bi bi-pencil"></i></a>
          <?php if (($f['origen'] ?? 'local') !== 'sso'): ?><form method="post" action="/admin/usuarios/reset" class="d-inline" data-confirma="¿Generar una contraseña temporal nueva para <?= e($f['usuario']) ?>? La actual dejará de servir."><?= csrf_field() ?><input type="hidden" name="id" value="<?= $f['id'] ?>">
            <button class="btn btn-sm btn-outline-secondary" title="Contraseña temporal / desbloquear"><i class="bi bi-key"></i></button></form><?php endif ?>
          <?php if (!$soyYo): ?>
          <form method="post" action="/admin/usuarios/estado" class="d-inline" data-confirma="¿<?= $f['activo'] ? 'Desactivar' : 'Activar' ?> a <?= e($f['usuario']) ?>?"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $f['id'] ?>">
            <button class="btn btn-sm <?= $f['activo'] ? 'btn-outline-danger' : 'btn-outline-success' ?>" title="<?= $f['activo'] ? 'Desactivar' : 'Activar' ?>"><i class="bi bi-<?= $f['activo'] ? 'person-x' : 'person-check' ?>"></i></button></form>
          <?php endif ?>
        </td>
      </tr>
    <?php endforeach ?>
    </tbody>
  </table>
  </div>
</div>
