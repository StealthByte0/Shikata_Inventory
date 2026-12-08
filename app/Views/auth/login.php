<?php $tituloPagina = 'Iniciar sesión'; require __DIR__ . '/_auth_head.php'; $avisos = flash(); ?>
    <div class="atl-form-box">
      <div class="atl-mobile-brand"><?php require BASE_PATH . '/app/Views/layout/_logo.php' ?></div>
      <h2>Bienvenido a SHIKATA</h2>
      <p class="sub">Accede con tus credenciales para continuar.</p>
      <?php foreach ($avisos as [$t, $m]): ?><div class="alert alert-<?= $t === 'error' ? 'danger' : 'success' ?> py-2"><?= e($m) ?></div><?php endforeach ?>
      <?php if ($error): ?><div class="alert alert-danger d-flex gap-2 py-2 atl-shake"><i class="bi bi-exclamation-triangle-fill"></i><span><?= e($error) ?></span></div><?php endif ?>
      <form method="post" action="/login" data-cargando="Accediendo…" autocomplete="on">
        <?= csrf_field() ?>
        <label class="form-label" for="usuario">Usuario</label>
        <div class="atl-input mb-3"><i class="bi bi-person"></i>
          <input class="form-control" id="usuario" name="usuario" value="<?= e($usuario) ?>" autocomplete="username" autocapitalize="none" spellcheck="false" required <?= $usuario === '' ? 'autofocus' : '' ?>></div>
        <label class="form-label" for="password">Contraseña</label>
        <div class="atl-input mb-1"><i class="bi bi-key"></i>
          <input class="form-control" id="password" name="password" type="password" autocomplete="current-password" required <?= $usuario !== '' ? 'autofocus' : '' ?>>
          <button type="button" class="atl-ver" data-ver="password" aria-label="Mostrar contraseña"><i class="bi bi-eye"></i></button></div>
        <div id="atlCaps" class="atl-caps" hidden><i class="bi bi-capslock-fill"></i> Bloq Mayús está activado</div>
        <button type="submit" class="btn btn-primary w-100 atl-entrar mt-3">Acceder a SHIKATA <i class="bi bi-arrow-right ms-1"></i></button>
      </form>
      <?php $sso = App\Services\Sso::config(); if (App\Services\Sso::habilitado($sso)): ?>
        <div class="d-flex align-items-center gap-2 my-3 text-body-secondary small"><hr class="flex-grow-1 m-0"><span>o</span><hr class="flex-grow-1 m-0"></div>
        <a class="btn btn-outline-primary w-100" href="/sso/entrar"><i class="bi bi-person-badge me-1"></i><?= e($sso['nombre_boton']) ?></a>
      <?php endif ?>
      <p class="atl-ayuda"><i class="bi bi-question-circle"></i> ¿Olvidaste tu contraseña? Pídele a un administrador que te genere una temporal.</p>
    </div>
<?php require __DIR__ . '/_auth_foot.php';
