<?php use App\Core\Auth; $nuevo = empty($d['id']); $ico = ['admin' => 'shield-fill-check', 'operador' => 'tools', 'consulta' => 'eye']; ?>
<div class="row justify-content-center"><div class="col-xl-8">
<div class="atl-card">
  <div class="card-header"><i class="bi bi-<?= $nuevo ? 'person-plus' : 'pencil-square' ?> me-2"></i><?= $nuevo ? 'Nuevo usuario' : 'Editar ' . e($d['usuario']) ?></div>
  <form method="post" action="/admin/usuarios/guardar" class="p-4">
    <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) ($d['id'] ?? 0) ?>">
    <div class="row g-3">
      <div class="col-md-4"><label class="form-label">Usuario</label>
        <input class="form-control" name="usuario" value="<?= e($d['usuario'] ?? '') ?>" <?= $nuevo ? 'required autofocus pattern="[a-z][a-z0-9._-]{2,31}"' : 'disabled' ?> placeholder="ej. jperez">
        <?php if ($nuevo): ?><small class="text-body-secondary">minúsculas, números, punto o guion</small><?php endif ?></div>
      <div class="col-md-4"><label class="form-label">Nombre</label><input class="form-control" name="nombre" value="<?= e($d['nombre'] ?? '') ?>" required></div>
      <div class="col-md-4"><label class="form-label">Correo</label><input class="form-control" type="email" name="correo" value="<?= e($d['correo'] ?? '') ?>"></div>
    </div>
    <label class="form-label mt-4">Rol</label>
    <div class="row g-3">
      <?php foreach (Auth::ROLES as $k => [$nom, $desc]): ?>
        <div class="col-md-4"><label class="atl-opcion-rol w-100">
          <input type="radio" name="rol" value="<?= $k ?>" <?= ($d['rol'] ?? 'consulta') === $k ? 'checked' : '' ?>>
          <span><i class="bi bi-<?= $ico[$k] ?>"></i><b><?= e($nom) ?></b><small><?= e($desc) ?></small></span>
        </label></div>
      <?php endforeach ?>
    </div>
    <?php if ($nuevo): ?><div class="alert alert-info mt-4 mb-0 py-2 small"><i class="bi bi-info-circle me-1"></i>Al guardar, Shikata genera una <b>contraseña temporal</b> que verás una sola vez. El usuario la cambiará en su primer acceso.</div><?php endif ?>
    <div class="d-flex gap-2 mt-4">
      <button class="btn btn-primary"><i class="bi bi-check2 me-1"></i><?= $nuevo ? 'Crear usuario' : 'Guardar cambios' ?></button>
      <a class="btn btn-outline-secondary" href="/admin/usuarios">Cancelar</a>
    </div>
  </form>
</div>
</div></div>
