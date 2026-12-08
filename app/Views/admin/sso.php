<?php use App\Core\Auth; use App\Services\Sso;
$sel = array_map('intval', (array) json_decode((string) $c['cuentas'], true)); ?>
<div class="atl-card mb-3"><div class="p-3 d-flex flex-wrap gap-3 align-items-center">
  <?php if ($listo): ?><span class="badge text-bg-success fs-6"><i class="bi bi-check-circle me-1"></i>Habilitado</span>
  <?php else: ?><span class="badge text-bg-secondary fs-6"><i class="bi bi-pause-circle me-1"></i>Deshabilitado</span><?php endif ?>
  <div class="small text-body-secondary flex-grow-1">Inicio de sesión con el proveedor de identidad de la empresa (OpenID Connect): Microsoft Entra ID, Okta, Google Workspace, Keycloak, Authentik…
    El MFA lo pone el proveedor. <b>El login con usuario y contraseña de Shikata sigue funcionando</b> (cuenta de emergencia). Usuarios creados por SSO: <b><?= $usuarios ?></b>.
    <a href="/ayuda#sso">Cómo configurarlo</a>.</div>
  <form method="post" action="/admin/sso/probar"><?= csrf_field() ?><button class="btn btn-outline-primary btn-sm" <?= $c['emisor'] === '' ? 'disabled' : '' ?>><i class="bi bi-plug me-1"></i>Probar conexión con el proveedor</button></form>
</div>
<?php if ($prueba): ?>
  <div class="px-3 pb-3"><?php if ($prueba['ok']): ?>
    <div class="alert alert-success small mb-0"><i class="bi bi-check-circle me-1"></i>El proveedor contestó: emisor <code><?= e($prueba['issuer']) ?></code>, <?= (int) $prueba['llaves'] ?> llave(s) de firma, algoritmos <?= e($prueba['algs']) ?>,
      PKCE S256 <?= $prueba['pkce'] ? 'sí' : '<b>no anunciado</b>' ?>, userinfo <?= $prueba['userinfo'] ? 'sí' : 'no' ?>. (No se inició sesión ni se cambió nada.)</div>
  <?php else: ?><div class="alert alert-danger small mb-0"><i class="bi bi-x-circle me-1"></i><?= e($prueba['error']) ?></div><?php endif ?></div>
<?php endif ?>
</div>

<form method="post" action="/admin/sso/guardar" autocomplete="off"><?= csrf_field() ?>
<div class="row g-3">
  <div class="col-lg-6"><div class="atl-card h-100"><div class="card-header"><i class="bi bi-building-lock me-2"></i>Proveedor</div><div class="p-3">
    <label class="form-label">Emisor (issuer)</label>
    <input class="form-control mb-1" name="emisor" value="<?= e($c['emisor']) ?>" placeholder="https://login.microsoftonline.com/&lt;tenant-id&gt;/v2.0">
    <div class="form-text mb-3">Keycloak: <code>https://sso.ejemplo.com/realms/&lt;realm&gt;</code> · Google: <code>https://accounts.google.com</code> · Okta: <code>https://&lt;org&gt;.okta.com</code></div>
    <label class="form-label">Client ID</label><input class="form-control mb-3" name="client_id" value="<?= e($c['client_id']) ?>">
    <label class="form-label">Client secret</label>
    <input class="form-control mb-1" name="client_secret" type="password" placeholder="<?= $c['client_secret'] ? '•••••••• (guardado; déjalo vacío para conservarlo)' : '' ?>" autocomplete="new-password">
    <?php if ($c['client_secret']): ?><div class="form-check small mb-3"><input class="form-check-input" type="checkbox" name="quitar_secreto" value="1" id="qs"><label class="form-check-label" for="qs">Quitar el secreto (cliente público, solo PKCE)</label></div><?php else: ?><div class="mb-3"></div><?php endif ?>
    <label class="form-label">URL pública de Shikata</label>
    <input class="form-control mb-1" name="url_base" value="<?= e($c['url_base']) ?>" placeholder="https://shikata.ejemplo.com">
    <div class="form-text mb-3">En el proveedor registra esta URL de regreso (redirect URI): <code><?= e($c['url_base'] !== '' ? Sso::redirectUri($c) : 'https://shikata.ejemplo.com/sso/regreso') ?></code></div>
    <label class="form-label">Texto del botón</label><input class="form-control mb-3" name="nombre_boton" value="<?= e($c['nombre_boton']) ?>">
    <label class="form-label">Scopes</label><input class="form-control mb-3" name="scopes" value="<?= e($c['scopes']) ?>">
    <details class="small"><summary>Red (proxy y CA propia)</summary>
      <label class="form-label mt-2">Proxy para llegar al proveedor</label><input class="form-control mb-2" name="proxy" value="<?= e($c['proxy']) ?>" placeholder="http://proxy.ejemplo.com:3128">
      <label class="form-label">CA del proveedor (PEM), si usa un certificado interno o hay inspección SSL</label>
      <textarea class="form-control font-monospace" name="ca_pem" rows="3" placeholder="-----BEGIN CERTIFICATE-----"><?= e($c['ca_pem']) ?></textarea></details>
  </div></div></div>

  <div class="col-lg-6"><div class="atl-card h-100"><div class="card-header"><i class="bi bi-people me-2"></i>Usuarios y roles</div><div class="p-3">
    <div class="row g-2 mb-3">
      <div class="col-6"><label class="form-label small">Claim del usuario</label><input class="form-control form-control-sm" name="claim_usuario" value="<?= e($c['claim_usuario']) ?>"></div>
      <div class="col-6"><label class="form-label small">Claim de los grupos</label><input class="form-control form-control-sm" name="claim_grupos" value="<?= e($c['claim_grupos']) ?>" placeholder="groups"></div>
      <div class="col-6"><label class="form-label small">Claim del nombre</label><input class="form-control form-control-sm" name="claim_nombre" value="<?= e($c['claim_nombre']) ?>"></div>
      <div class="col-6"><label class="form-label small">Claim del correo</label><input class="form-control form-control-sm" name="claim_correo" value="<?= e($c['claim_correo']) ?>"></div>
    </div>
    <div class="form-text mb-3">Keycloak con roles del realm: <code>realm_access.roles</code>. Entra ID manda los grupos por su ID (GUID) en <code>groups</code>.</div>
    <p class="small mb-2">Grupos del proveedor que dan cada rol (separados por coma; gana el rol más alto). El rol se actualiza en cada inicio de sesión.</p>
    <?php foreach (['admin' => 'grupos_admin', 'operador' => 'grupos_operador', 'consulta' => 'grupos_consulta'] as $r => $campo): ?>
      <label class="form-label small mb-1"><span class="atl-rol <?= $r ?>"><?= e(Auth::ROLES[$r][0]) ?></span></label>
      <input class="form-control form-control-sm mb-2" name="<?= $campo ?>" value="<?= e($c[$campo]) ?>" placeholder="Shikata-<?= ucfirst($r) ?>s">
    <?php endforeach ?>
    <label class="form-label small mt-2">Si no está en ninguno de esos grupos</label>
    <select class="form-select form-select-sm mb-3" name="rol_defecto">
      <option value="" <?= $c['rol_defecto'] === '' ? 'selected' : '' ?>>No entra (recomendado)</option>
      <option value="consulta" <?= $c['rol_defecto'] === 'consulta' ? 'selected' : '' ?>>Entra como Consulta</option>
      <option value="operador" <?= $c['rol_defecto'] === 'operador' ? 'selected' : '' ?>>Entra como Operador</option></select>
    <label class="form-label small">Solo estos dominios de correo (opcional)</label>
    <input class="form-control form-control-sm mb-3" name="dominios" value="<?= e($c['dominios']) ?>" placeholder="ejemplo.com, filial.ejemplo.com">
    <div class="form-check mb-2"><input class="form-check-input" type="checkbox" name="crear_usuarios" value="1" id="cu" <?= (int) $c['crear_usuarios'] ? 'checked' : '' ?>>
      <label class="form-check-label" for="cu">Crear el usuario en Shikata la primera vez que entra</label></div>
    <label class="form-label small">Cuentas que se le asignan al crearlo</label>
    <div class="d-flex flex-wrap gap-2 mb-1"><?php foreach ($cuentas as $ct): ?>
      <div class="form-check"><input class="form-check-input" type="checkbox" name="cuentas[]" value="<?= (int) $ct['id'] ?>" id="ct<?= (int) $ct['id'] ?>" <?= in_array((int) $ct['id'], $sel, true) ? 'checked' : '' ?>>
        <label class="form-check-label small" for="ct<?= (int) $ct['id'] ?>"><?= e($ct['nombre']) ?></label></div><?php endforeach ?></div>
    <div class="form-text">Los administradores ven todas las cuentas. Después se ajustan en Usuarios y roles.</div>
  </div></div></div>
</div>

<div class="atl-card mt-3"><div class="p-3 d-flex flex-wrap align-items-center gap-3">
  <div class="form-check form-switch m-0"><input class="form-check-input" type="checkbox" role="switch" name="habilitado" value="1" id="hab" <?= (int) $c['habilitado'] ? 'checked' : '' ?>>
    <label class="form-check-label fw-semibold" for="hab">Habilitar el inicio de sesión único</label></div>
  <span class="small text-body-secondary">Al habilitarlo se prueba la conexión con el proveedor; si no contesta, se guarda deshabilitado.</span>
  <button class="btn btn-primary ms-auto"><i class="bi bi-save me-1"></i>Guardar</button>
</div>
<?php if (!empty($c['actualizado_en'])): ?><div class="px-3 pb-2 small text-body-secondary">Última modificación: <?= fecha($c['actualizado_en'], true) ?> por <?= e($c['actualizado_por']) ?></div><?php endif ?></div>
</form>
