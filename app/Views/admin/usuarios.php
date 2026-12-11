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

<?php $ahora = time(); $enLinea = array_flip(array_map('intval', array_column($conectados, 'usuario_id'))); ?>
<div class="atl-card mb-3">
  <div class="card-header d-flex align-items-center">
    <span><span class="atl-enlinea me-2"></span>Conectados ahora <small class="text-body-secondary fw-normal">(<?= count($enLinea) ?> <?= count($enLinea) === 1 ? 'usuario' : 'usuarios' ?><?= count($conectados) > count($enLinea) ? ', ' . count($conectados) . ' sesiones' : '' ?>)</small></span>
    <small class="ms-auto text-body-secondary">Con la app abierta en los últimos <?= Auth::CONECTADO_MIN ?> min · <a href="/admin/usuarios">actualizar</a></small>
  </div>
  <?php if (!$conectados): ?>
    <div class="card-body text-body-secondary small">Nadie más tiene la app abierta en este momento.</div>
  <?php else: ?>
  <div class="table-responsive">
  <table class="table table-sm table-hover align-middle mb-0">
    <thead><tr><th>Usuario</th><th>Rol</th><th>Conectado desde</th><th title="Tiempo desde que inició sesión">Tiempo conectado</th><th title="Última vez que abrió una página o hizo algo (las consultas automáticas no cuentan)">Última actividad</th><th>IP</th><th>Navegador</th></tr></thead>
    <tbody>
    <?php foreach ($conectados as $s):
      $inact = $ahora - strtotime($s['actividad']); $soyYo = (int) $s['usuario_id'] === (int) $yo['id']; ?>
      <tr>
        <td><div class="d-flex align-items-center gap-2"><?= avatar($s) ?><div class="lh-sm"><b><?= e($s['nombre']) ?></b><?= $soyYo ? ' <span class="badge text-bg-light border">tú</span>' : '' ?><br><small class="text-body-secondary"><?= e($s['usuario']) ?></small></div></div></td>
        <td><span class="atl-rol <?= e($s['rol']) ?>"><i class="bi bi-<?= $ico[$s['rol']] ?? 'person' ?>"></i><?= e(Auth::ROLES[$s['rol']][0] ?? $s['rol']) ?></span></td>
        <td class="nowrap"><?= fecha($s['inicio'], true) ?></td>
        <td class="nowrap"><b><?= duracion($ahora - strtotime($s['inicio'])) ?></b></td>
        <td class="nowrap"><?= $inact < 120 ? '<span class="badge text-bg-success">activo ahora</span>' : ($inact < 900 ? '<span class="text-body-secondary">hace ' . duracion($inact) . '</span>' : '<span class="badge text-bg-warning" title="La pestaña sigue abierta pero no ha hecho nada">inactivo · ' . duracion($inact) . '</span>') ?></td>
        <td class="font-monospace small"><?= e((string) $s['ip']) ?></td>
        <td class="small" title="<?= e((string) $s['navegador']) ?>"><?= e(navegador_corto($s['navegador'])) ?></td>
      </tr>
    <?php endforeach ?>
    </tbody>
  </table>
  </div>
  <?php endif ?>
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
          <div class="lh-sm"><b><?= e($f['nombre']) ?></b><?= isset($enLinea[(int) $f['id']]) ? ' <span class="atl-enlinea" title="Conectado ahora"></span>' : '' ?><?= $soyYo ? ' <span class="badge text-bg-light border">tú</span>' : '' ?><?= ($f['origen'] ?? 'local') === 'sso' ? ' <span class="badge text-bg-info" title="Entra con inicio de sesión único">SSO</span>' : '' ?><br><small class="text-body-secondary"><?= e($f['usuario']) ?><?= $f['correo'] ? ' · ' . e($f['correo']) : '' ?></small></div></div></td>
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
