<?php $v = fn($k, $d = '') => e($r[$k] ?? $d); $auth = $r['auth'] ?? 'gcloud'; ?>
<?php if (!$gcloud): ?><div class="alert alert-warning" style="max-width:780px"><i class="bi bi-exclamation-triangle me-2"></i>No encontré <code>gcloud</code> en el servidor de Shikata. Instala el Google Cloud SDK (o ajusta <code>gcloud</code> en <code>config/config.php</code>) antes de barrer.</div><?php endif ?>
<form method="post" action="/conexiones/gcp/guardar" enctype="multipart/form-data" class="atl-card p-4" style="max-width:780px" autocomplete="off">
  <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) ($r['id'] ?? 0) ?>">
  <div class="mb-3"><label class="form-label">Nombre</label><input class="form-control" name="nombre" value="<?= $v('nombre', $orgs ? reset($orgs) : '') ?>" required maxlength="60" autofocus placeholder="Mi organización en GCP"></div>

  <div class="mb-3"><label class="form-label">Alcance</label>
    <input class="form-control font-monospace" name="alcance" value="<?= $v('alcance', $orgs ? array_key_first($orgs) : '') ?>" required list="orgsGcp" placeholder="organizations/123456789012">
    <datalist id="orgsGcp"><?php foreach ($orgs as $k => $n): ?><option value="<?= e($k) ?>"><?= e($n) ?></option><?php endforeach ?></datalist>
    <div class="form-text">Dónde buscar las VMs: <code>organizations/NÚMERO</code> (toda la organización, una sola consulta), <code>folders/NÚMERO</code> o <code>projects/ID</code>.
      <?php if ($orgs): ?><br><i class="bi bi-magic me-1"></i>gcloud ve: <?php foreach ($orgs as $k => $n): ?><code><?= e($k) ?></code> (<?= e($n) ?>) <?php endforeach ?><?php endif ?></div></div>

  <div class="mb-3"><label class="form-label">Identidad de Google</label>
    <div class="form-check"><input class="form-check-input" type="radio" name="auth" value="gcloud" id="aG" <?= $auth === 'gcloud' ? 'checked' : '' ?>>
      <label class="form-check-label" for="aG"><b>Cuenta de Google</b> <small class="text-body-secondary">— la de una persona (p. ej. tu correo de la organización). Inicias sesión desde aquí con el navegador;
        la sesión se guarda solo para esta conexión. Google puede pedir renovarla cada cierto tiempo.</small></label></div>
    <div class="form-check mt-1"><input class="form-check-input" type="radio" name="auth" value="service_account" id="aS" <?= $auth === 'service_account' ? 'checked' : '' ?>>
      <label class="form-check-label" for="aS"><b>Service account</b> <small class="text-body-secondary">— lo recomendable para que barra y escanee sola: no vence.</small></label></div>
    <div class="form-text">Permisos en el alcance: <b>Cloud Asset Viewer</b> (lista de VMs) y, para escanear las Linux, <b>Compute Viewer</b> + <b>IAP-secured Tunnel User</b>.</div>
  </div>
  <div class="mb-3" id="bloqueCta">
    <label class="form-label">Cuenta de Google</label>
    <input type="email" class="form-control" name="cuenta_google" value="<?= $v('cuenta_google') ?>" placeholder="nombre@tu-organizacion.com" autocomplete="off">
    <?php if (!empty($r['id'])): ?>
      <div class="d-flex flex-wrap align-items-center gap-2 mt-2 small"><span data-gses="<?= (int) $r['id'] ?>"></span>
        <button type="button" class="gSesBtn btn btn-sm d-none" data-id="<?= (int) $r['id'] ?>" data-cuenta="<?= $v('cuenta_google') ?>"></button></div>
      <div class="form-text">Si cambias la cuenta, guarda primero y luego inicia sesión con la nueva.</div>
    <?php else: ?>
      <div class="form-text">Guarda la conexión y después aparece el botón <b>Iniciar sesión</b> para esta cuenta.</div>
    <?php endif ?>
  </div>
  <div class="mb-3" id="bloqueSa">
    <label class="form-label">Llave JSON de la service account <?= $tieneLlave ? '<i class="bi bi-lock-fill text-success" title="Guardada cifrada"></i>' : '' ?></label>
    <input type="file" class="form-control mb-2" name="llave_archivo" accept=".json,application/json">
    <textarea class="form-control font-monospace small" name="llave_sa" rows="3" spellcheck="false" placeholder="<?= $tieneLlave ? '•••••••• (guardada; déjalo vacío para conservarla)' : '{ &quot;type&quot;: &quot;service_account&quot;, … } (o sube el archivo)' ?>"></textarea>
    <div class="form-text">Se guarda <b>cifrada</b> y nunca se vuelve a mostrar. Al barrer se usa en una configuración temporal de gcloud que se borra al terminar (no toca la sesión del servidor).</div>
    <?php if ($tieneLlave): ?><div class="form-check mt-1"><input class="form-check-input" type="checkbox" name="quitar_llave" id="qLl"><label class="form-check-label small" for="qLl">Borrar la llave guardada</label></div><?php endif ?>
  </div>
  <div class="mb-3">
    <label class="form-label">Certificado de la red <small class="text-body-secondary fw-normal">(opcional)</small></label>
    <?php if ($certs): ?>
      <div class="small mb-2"><?php foreach ($certs as $cd): ?><div><i class="bi bi-patch-check-fill text-success me-1"></i><?= e($cd) ?></div><?php endforeach ?></div>
    <?php endif ?>
    <input type="file" class="form-control mb-2" name="ca_archivo" accept=".crt,.pem,.cer,.der">
    <textarea class="form-control font-monospace small" name="ca_texto" rows="2" spellcheck="false" placeholder="-----BEGIN CERTIFICATE----- … (o sube el archivo)"></textarea>
    <div class="form-text">Solo si la red tiene un proxy con <b>inspección SSL</b> y el barrido marca <i>SSLCertVerification</i>: carga la CA de ese proxy (.crt/.pem/.cer, uno o varios).
      Se <b>suma</b> a los certificados del sistema<?= $caSistema ? ' (<code>' . e($caSistema) . '</code>)' : '' ?>; no los reemplaza.<?= $certs ? ' Déjalo vacío para conservar el cargado.' : '' ?></div>
    <?php if ($certs): ?><div class="form-check mt-1"><input class="form-check-input" type="checkbox" name="quitar_ca" id="qCa"><label class="form-check-label small" for="qCa">Quitar el certificado cargado</label></div><?php endif ?>
  </div>
  <?php $esc = App\Services\Gcp::ambientesEscaneo($r); ?>
  <hr class="my-4">
  <h6 class="mb-1"><i class="bi bi-terminal me-1"></i>Escaneo de las Linux por IAP</h6>
  <p class="small text-body-secondary">Después de traer la lista, Shikata entra a cada Linux <b>RUNNING</b> por el túnel IAP (con la identidad de arriba) y lee el SO con un usuario del sistema
    (solo lectura): SO exacto, kernel, RAM, swap, uuid, último parche y hostname. <b>1 intento de contraseña por VM</b>; si la rechaza, esa VM no se reintenta en 24 h.</p>
  <div class="mb-3"><label class="form-label">Credencial del SO</label>
    <select class="form-select" name="credencial_id"><option value="">— No escanear (solo la lista de GCP) —</option>
      <?php foreach ($creds as $cr): ?><option value="<?= (int) $cr['id'] ?>" <?= (int) ($r['credencial_id'] ?? 0) === (int) $cr['id'] ? 'selected' : '' ?>><?= e($cr['nombre']) ?> (<?= e($cr['usuario']) ?>, <?= $cr['auth'] === 'llave' ? 'llave' : 'contraseña' ?>)<?= $cr['activo'] ? '' : ' · inactiva en on-prem' ?></option><?php endforeach ?>
    </select>
    <div class="form-text">Puede ser una credencial <b>inactiva</b>: así se usa solo en GCP y la recolección de VMware no la prueba en on-prem.</div></div>
  <div class="mb-3"><label class="form-label">Ambientes a escanear</label>
    <div class="d-flex flex-wrap gap-3">
    <?php foreach (array_keys(App\Services\Gcp::AMBIENTES) as $a): $prod = in_array($a, App\Services\Gcp::PROD, true); ?>
      <div class="form-check"><input class="form-check-input" type="checkbox" name="escanear[]" value="<?= e($a) ?>" id="esc<?= e($a) ?>" <?= in_array($a, $esc, true) ? 'checked' : '' ?>>
        <label class="form-check-label <?= $prod ? 'text-danger fw-semibold' : '' ?>" for="esc<?= e($a) ?>"><?= e($a) ?><?= $prod ? ' <i class="bi bi-shield-exclamation" title="Producción: actívalo solo con autorización"></i>' : '' ?></label></div>
    <?php endforeach ?></div>
    <div class="form-text">PRD, PRD-DR y PCI vienen apagados: actívalos solo con autorización.</div></div>
  <div class="form-check form-switch mb-4"><input class="form-check-input" type="checkbox" name="activo" id="act" <?= ($r['activo'] ?? 1) ? 'checked' : '' ?>><label class="form-check-label" for="act">Activa (entra en los barridos)</label></div>
  <div class="d-flex gap-2"><a class="btn btn-secondary" href="/conexiones">Cancelar</a><?php if (!empty($r['id'])): ?><button type="button" class="gPrbBtn btn btn-outline-info" data-id="<?= (int) $r['id'] ?>" data-nombre="<?= $v('nombre') ?>" title="Con lo ya guardado"><i class="bi bi-plug me-1"></i>Probar conexión</button><?php endif ?><button class="btn btn-primary ms-auto"><i class="bi bi-check-lg me-1"></i>Guardar</button></div>
</form>
<?php ob_start() ?>
<script>
const sa = () => { const esSa = document.getElementById('aS').checked; document.getElementById('bloqueSa').classList.toggle('d-none', !esSa); document.getElementById('bloqueCta').classList.toggle('d-none', esSa);
  document.querySelector('[name=cuenta_google]').required = !esSa; };
document.querySelectorAll('[name=auth]').forEach(r => r.addEventListener('change', sa)); sa();
</script>
<?php $scripts = ob_get_clean() ?>
<?php if (!empty($r['id'])) { require __DIR__ . '/_sesion.php'; $scripts .= $jsSesion; } ?>
