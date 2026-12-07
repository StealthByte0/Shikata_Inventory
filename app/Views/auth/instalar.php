<?php $tituloPagina = 'Configuración inicial'; require __DIR__ . '/_auth_head.php'; ?>
    <div class="atl-form-box">
      <div class="atl-mobile-brand"><?php require BASE_PATH . '/app/Views/layout/_logo.php' ?></div>
      <span class="badge rounded-pill text-bg-primary mb-2"><i class="bi bi-stars"></i> Primer arranque</span>
      <h2>Crea la cuenta de administrador</h2>
      <p class="sub">Shikata ya tiene inicio de sesión. Esta cuenta podrá dar de alta a tu equipo y asignarle roles.</p>
      <?php if ($error): ?><div class="alert alert-danger d-flex gap-2 py-2 atl-shake"><i class="bi bi-exclamation-triangle-fill"></i><span><?= e($error) ?></span></div><?php endif ?>
      <form method="post" action="/instalar" data-cargando="Creando…">
        <?= csrf_field() ?>
        <div class="row g-3">
          <div class="col-sm-6"><label class="form-label" for="usuario">Usuario</label>
            <input class="form-control" id="usuario" name="usuario" value="<?= e($d['usuario'] ?? '') ?>" placeholder="ej. jperez" autocomplete="username" required autofocus></div>
          <div class="col-sm-6"><label class="form-label" for="nombre">Nombre</label>
            <input class="form-control" id="nombre" name="nombre" value="<?= e($d['nombre'] ?? '') ?>" placeholder="Nombre y apellido" required></div>
          <div class="col-12"><label class="form-label" for="correo">Correo <small class="text-body-secondary">(opcional)</small></label>
            <input class="form-control" id="correo" name="correo" type="email" value="<?= e($d['correo'] ?? '') ?>"></div>
          <div class="col-sm-6"><label class="form-label" for="password">Contraseña</label>
            <div class="atl-input"><input class="form-control" id="password" name="password" type="password" autocomplete="new-password" data-medidor="med1" required>
            <button type="button" class="atl-ver" data-ver="password" aria-label="Mostrar contraseña"><i class="bi bi-eye"></i></button></div>
            <div class="atl-medidor" id="med1"><span></span></div><small class="text-body-secondary"></small></div>
          <div class="col-sm-6"><label class="form-label" for="password2">Repítela</label>
            <input class="form-control" id="password2" name="password2" type="password" autocomplete="new-password" required></div>
        </div>
        <div id="atlCaps" class="atl-caps" hidden><i class="bi bi-capslock-fill"></i> Bloq Mayús está activado</div>
        <p class="atl-reglas"><i class="bi bi-info-circle"></i> Mínimo 12 caracteres y 3 de: minúsculas, mayúsculas, números, símbolos.</p>
        <button type="submit" class="btn btn-primary w-100 atl-entrar">Crear administrador y entrar <i class="bi bi-arrow-right ms-1"></i></button>
      </form>
    </div>
<?php require __DIR__ . '/_auth_foot.php';
