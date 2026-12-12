<?php
$v = fn($k, $d = '') => e($r[$k] ?? $d);
$secreto = function (string $k, string $etq, string $ayuda = '', bool $area = false) use ($tiene) {
    $ph = $tiene[$k] ? '•••••••• (guardado; déjalo vacío para conservarlo)' : '';
    $h = "<div class=\"mb-3\"><label class=\"form-label\">$etq " . ($tiene[$k] ? '<i class="bi bi-lock-fill text-success"></i>' : '') . '</label>';
    $h .= $area ? "<textarea class=\"form-control font-monospace small\" name=\"$k\" rows=\"5\" placeholder=\"" . ($tiene[$k] ? e($ph) : '-----BEGIN OPENSSH PRIVATE KEY-----') . "\" autocomplete=\"off\" spellcheck=\"false\"></textarea>"
                : "<input type=\"password\" class=\"form-control\" name=\"$k\" placeholder=\"" . e($ph) . "\" autocomplete=\"new-password\">";
    if ($ayuda) $h .= "<div class=\"form-text\">$ayuda</div>";
    if ($tiene[$k]) $h .= "<div class=\"form-check mt-1\"><input class=\"form-check-input\" type=\"checkbox\" name=\"quitar_$k\" id=\"q$k\"><label class=\"form-check-label small\" for=\"q$k\">Borrar el guardado</label></div>";
    return $h . '</div>';
};
$selBastion = function () use ($bastiones, $r) {
    $h = '<div class="mb-3"><label class="form-label">Bastión</label><select class="form-select" name="bastion_id"><option value="">Directo (sin salto)</option>';
    foreach ($bastiones as $b) $h .= '<option value="' . $b['id'] . '"' . (($r['bastion_id'] ?? null) == $b['id'] ? ' selected' : '') . '>' . e($b['nombre']) . '</option>';
    return $h . '</select></div>';
};
?>
<?php if ($tipo === 'credencial'): ?>
<ul class="nav nav-tabs atl-tabs-cred" style="max-width:780px" data-tour="tabs">
  <?php foreach ($hermanas as $n => $h): $act = ($r['id'] ?? 0) == $h['id']; ?>
    <li class="nav-item"><a class="nav-link <?= $act ? 'active' : '' ?> <?= $h['activo'] ? '' : 'text-body-secondary' ?>" href="/conexiones/editar?tipo=credencial&id=<?= $h['id'] ?>">
      <span class="badge rounded-pill text-bg-<?= $act ? 'primary' : 'secondary' ?> me-1"><?= $n + 1 ?></span><?= e($h['usuario']) ?></a></li>
  <?php endforeach ?>
  <li class="nav-item"><a class="nav-link <?= empty($r['id']) ? 'active' : '' ?>" href="/conexiones/editar?tipo=credencial"><i class="bi bi-plus-lg"></i> <?= empty($r['id']) ? 'Usuario ' . (count($hermanas) + 1) : 'Nuevo' ?></a></li>
</ul>
<?php endif ?>
<form method="post" action="/conexiones/guardar" enctype="multipart/form-data" class="atl-card p-4 <?= $tipo === 'credencial' ? 'rounded-top-0' : '' ?>" style="max-width:780px" autocomplete="off">
  <?= csrf_field() ?><input type="hidden" name="tipo" value="<?= e($tipo) ?>"><input type="hidden" name="id" value="<?= (int) ($r['id'] ?? 0) ?>">
  <div class="mb-3"><label class="form-label">Nombre</label><input class="form-control" name="nombre" value="<?= $v('nombre') ?>" required maxlength="60" autofocus></div>

<?php if ($tipo === 'vcenter'): ?>
  <div class="row g-3"><div class="col-md-9 mb-3"><label class="form-label">Host o IP del vCenter</label><input class="form-control" name="host" value="<?= $v('host') ?>" required></div>
    <div class="col-md-3 mb-3"><label class="form-label">Puerto</label><input class="form-control" type="number" name="puerto" value="<?= $v('puerto', 443) ?>"></div></div>
  <div class="mb-3"><label class="form-label">Usuario</label><input class="form-control" name="usuario" value="<?= $v('usuario') ?>" placeholder="usuario@vsphere.local" required autocomplete="off"></div>
  <?= $secreto('secreto', 'Contraseña', 'Basta un usuario con rol de solo lectura en vCenter.') ?>
  <?= $selBastion() ?>
  <div class="form-check form-switch mb-2"><input class="form-check-input" type="checkbox" name="verificar_tls" id="vt" <?= !empty($r['verificar_tls']) ? 'checked' : '' ?>><label class="form-check-label" for="vt">Verificar certificado TLS (solo conexión directa)</label></div>
  <div class="mb-2 p-2 rounded border small"><div class="fw-semibold mb-1"><i class="bi bi-fingerprint me-1"></i>Huella del certificado (SHA-256)</div>
    <?php if (!empty($r['huella_tls'])): ?>
      <code class="d-block text-break"><?= e(implode(':', str_split(strtoupper($r['huella_tls']), 2))) ?></code>
      <div class="text-body-secondary mt-1"><span>Fijada:</span> <b><?= e(fecha($r['huella_en'] ?? '', true)) ?></b>. <span>Si otro equipo contesta en ese host y puerto, el barrido se detiene.</span></div>
      <div class="form-check mt-1"><input class="form-check-input" type="checkbox" name="olvidar_huella" value="1" id="olvH"><label class="form-check-label" for="olvH">Olvidar huella (renovaron el certificado): se vuelve a fijar en el siguiente «Probar» o barrido</label></div>
    <?php else: ?>
      <div class="text-body-secondary">Todavía no hay huella: se fija sola en el primer «Probar» o barrido que salga bien, y desde ahí se exige en cada conexión (también por bastión o túnel).</div>
    <?php endif ?></div>
  <div class="form-check form-switch mb-2"><input class="form-check-input" type="checkbox" name="activo" id="ac" <?= ($r['activo'] ?? 1) ? 'checked' : '' ?>><label class="form-check-label" for="ac">Activo (se incluye en los barridos)</label></div>

<?php elseif ($tipo === 'credencial'): $auth = $r['auth'] ?? 'password'; ?>
  <div class="row g-3"><div class="col-md-8 mb-3"><label class="form-label">Usuario SSH</label><input class="form-control" name="usuario" value="<?= $v('usuario') ?>" required autocomplete="off"></div>
    <div class="col-md-4 mb-3"><label class="form-label">Prioridad</label><input class="form-control" type="number" name="prioridad" value="<?= $v('prioridad', 10) ?>"><div class="form-text">Menor = se prueba primero</div></div></div>
  <div class="mb-3"><label class="form-label d-block">Autenticación</label>
    <div class="btn-group" role="group">
      <input type="radio" class="btn-check" name="auth" id="aP" value="password" <?= $auth === 'password' ? 'checked' : '' ?>><label class="btn btn-outline-primary" for="aP"><i class="bi bi-asterisk me-1"></i>Contraseña</label>
      <input type="radio" class="btn-check" name="auth" id="aL" value="llave" <?= $auth === 'llave' ? 'checked' : '' ?>><label class="btn btn-outline-primary" for="aL"><i class="bi bi-key-fill me-1"></i>Llave privada</label>
    </div></div>
  <div data-auth="password"><?= $secreto('secreto', 'Contraseña SSH') ?></div>
  <div data-auth="llave">
    <?= $secreto('llave', 'Llave privada (pega el contenido)', 'O súbela:', true) ?>
    <input type="file" class="form-control mb-3" name="llave_archivo">
    <?= $secreto('passphrase', 'Passphrase de la llave', 'Solo si la llave está protegida.') ?>
  </div>
  <div class="row g-3"><div class="col-md-5 mb-3"><label class="form-label">Escalar privilegio</label><select class="form-select" name="become">
      <?php foreach (['sudo' => 'sudo', 'su' => 'su', 'ninguno' => 'Ninguno'] as $k => $t): ?><option value="<?= $k ?>" <?= ($r['become'] ?? 'sudo') === $k ? 'selected' : '' ?>><?= $t ?></option><?php endforeach ?></select>
      <div class="form-text">Solo para leer el UUID y el último parche. Si falla, el UUID se toma de VMware.</div></div>
    <div class="col-md-7"><?= $secreto('become_pass', 'Contraseña de sudo/su', 'Vacío = la misma contraseña SSH (o sudo sin contraseña).') ?></div></div>
  <?= $selBastion() ?>
  <div class="form-check form-switch mb-2"><input class="form-check-input" type="checkbox" name="activo" id="ac" <?= ($r['activo'] ?? 1) ? 'checked' : '' ?>><label class="form-check-label" for="ac">Activa</label></div>

<?php else: $modo = $r['modo'] ?? 'manual'; $auth = $r['auth'] ?? 'llave'; ?>
  <div class="mb-3"><label class="form-label d-block">Modo</label>
    <div class="btn-group">
      <input type="radio" class="btn-check" name="modo" id="mM" value="manual" <?= $modo === 'manual' ? 'checked' : '' ?>><label class="btn btn-outline-primary" for="mM">Manual</label>
      <input type="radio" class="btn-check" name="modo" id="mA" value="alias" <?= $modo === 'alias' ? 'checked' : '' ?>><label class="btn btn-outline-primary" for="mA">Alias de ~/.ssh/config</label>
    </div></div>
  <div data-modo="alias"><div class="mb-3"><label class="form-label">Alias</label><input class="form-control" name="alias" value="<?= $v('alias') ?>"><div class="form-text">Un <code>Host</code> del ~/.ssh/config del usuario que corre Shikata (útil si ya tiene cadena de saltos y llaves).</div></div></div>
  <div data-modo="manual">
    <div class="row g-3"><div class="col-md-6 mb-3"><label class="form-label">Host</label><input class="form-control" name="host" value="<?= $v('host') ?>"></div>
      <div class="col-md-2 mb-3"><label class="form-label">Puerto</label><input class="form-control" type="number" name="puerto" value="<?= $v('puerto', 22) ?>"></div>
      <div class="col-md-4 mb-3"><label class="form-label">Usuario</label><input class="form-control" name="usuario" value="<?= $v('usuario') ?>" autocomplete="off"></div></div>
    <div class="mb-3"><select class="form-select" name="auth"><option value="llave" <?= $auth === 'llave' ? 'selected' : '' ?>>Llave privada</option><option value="password" <?= $auth === 'password' ? 'selected' : '' ?>>Contraseña</option></select></div>
    <?= $secreto('secreto', 'Contraseña') ?>
    <?= $secreto('llave', 'Llave privada', '', true) ?>
    <input type="file" class="form-control mb-3" name="llave_archivo">
    <?= $secreto('passphrase', 'Passphrase') ?>
  </div>
<?php endif ?>
  <div class="mt-3"><button class="btn btn-primary"><i class="bi bi-check2 me-1"></i>Guardar</button> <a class="btn btn-link" href="/conexiones">Cancelar</a></div>
</form>
<?php ob_start() ?>
<script>
function sync(nombre, attr) {
  const sel = document.querySelector('input[name="' + nombre + '"]:checked'); if (!sel) return;
  document.querySelectorAll('[' + attr + ']').forEach(d => d.style.display = d.getAttribute(attr) === sel.value ? '' : 'none');
}
['auth', 'modo'].forEach(n => document.querySelectorAll('input[name="' + n + '"]').forEach(i => i.addEventListener('change', () => sync(n, 'data-' + n))));
sync('auth', 'data-auth'); sync('modo', 'data-modo');
</script>
<?php $scripts = ob_get_clean() ?>
