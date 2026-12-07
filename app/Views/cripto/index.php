<?php
use App\Services\Respaldos;
$pq = $sop['mlkem'] && $sop['mldsa'];
$algB = fn(string $a) => str_contains($a, 'mlkem') || str_contains($a, 'mldsa')
    ? '<span class="badge text-bg-success fw-normal"><i class="bi bi-shield-check me-1"></i>híbrido postcuántico</span>'
    : '<span class="badge text-bg-warning text-dark fw-normal"><i class="bi bi-shield-exclamation me-1"></i>solo clásico</span>';
?>
<div class="small text-body-secondary mb-3" style="max-width:1000px"><i class="bi bi-info-circle me-1"></i>
  Los respaldos de Shikata (base de datos, llaves y configuración) se cifran con criptografía <b>híbrida postcuántica</b>: ML-KEM-768 (estándar NIST FIPS 203) junto con X25519,
  y los datos con XChaCha20-Poly1305. Solo los dueños de las llaves privadas pueden abrirlos, ni siquiera quien tenga acceso a este servidor.
  Además, cada reporte Excel/PDF que sale de Shikata va firmado con ML-DSA-65 + Ed25519 para comprobar después que nadie lo alteró.</div>

<div class="row g-3 mb-3">
  <div class="col-lg-4"><div class="sg-kpi"><i class="bi bi-<?= $pq ? 'shield-check' : 'shield-exclamation' ?> ico" style="background:var(--bs-<?= $pq ? 'success' : 'warning' ?>-bg-subtle);color:var(--bs-<?= $pq ? 'success' : 'warning' ?>)"></i>
    <div><div class="v fs-6"><?= $pq ? 'Postcuántico disponible' : 'Solo clásico' ?></div><div class="t"><?= e($sop['version']) ?></div></div></div></div>
  <div class="col-lg-4"><div class="sg-kpi"><i class="bi bi-key ico" style="background:var(--bs-primary-bg-subtle);color:var(--bs-primary)"></i>
    <div><div class="v"><?= count(array_filter($dest, fn($d) => $d['activo'])) ?></div><div class="t">Llaves de destinatario activas</div></div></div></div>
  <div class="col-lg-4"><div class="sg-kpi"><i class="bi bi-patch-check ico" style="background:var(--bs-info-bg-subtle);color:var(--bs-info)"></i>
    <div><div class="v"><?= number_format($nFirmas) ?></div><div class="t">Reportes firmados</div></div></div></div>
</div>
<?php if (!$pq): ?><div class="alert alert-warning small"><i class="bi bi-exclamation-triangle me-1"></i>El <code>openssl</code> de este servidor (<?= e($sop['version']) ?>) no trae ML-KEM/ML-DSA.
  Todo sigue funcionando con X25519/Ed25519 (clásico) y queda marcado así. Para la protección postcuántica instala OpenSSL 3.5 o más nuevo (ver el manual).</div><?php endif ?>

<div class="row g-3">
  <div class="col-xl-5">
    <div class="atl-card mb-3">
      <div class="card-header d-flex align-items-center"><span><i class="bi bi-key me-2"></i>Llaves de destinatario</span>
        <button class="btn btn-sm btn-primary ms-auto" data-bs-toggle="modal" data-bs-target="#mLlave"><i class="bi bi-plus-lg me-1"></i>Nueva llave</button></div>
      <?php if (!$dest): ?><div class="p-4 text-center text-body-secondary small">Aún no hay llaves. Da de alta al menos una (idealmente dos, guardadas por personas distintas) para poder respaldar.</div>
      <?php else: ?>
      <table class="table table-sm mb-0 small align-middle"><thead class="table-light"><tr><th>Nombre</th><th>Huella</th><th>Tipo</th><th></th></tr></thead><tbody>
      <?php foreach ($dest as $d): ?>
        <tr class="<?= $d['activo'] ? '' : 'opacity-50' ?>"><td class="fw-semibold"><?= e($d['nombre']) ?><?= $d['protegida'] ? ' <i class="bi bi-lock text-body-secondary" title="La llave privada tiene frase de paso"></i>' : '' ?>
            <div class="text-body-secondary fw-normal"><?= e((string) $d['creado_por']) ?> · <?= fecha($d['creado_en']) ?></div></td>
          <td class="font-monospace"><?= e($d['huella']) ?></td><td><?= $algB($d['alg']) ?></td>
          <td class="text-end"><form method="post" action="/admin/cripto/llave/activar" class="d-inline"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $d['id'] ?>">
            <button class="btn btn-sm btn-outline-secondary" title="<?= $d['activo'] ? 'Pausar: los siguientes respaldos ya no se cifran para ella' : 'Activar' ?>"><i class="bi bi-<?= $d['activo'] ? 'pause-fill' : 'play-fill' ?>"></i></button></form></td></tr>
      <?php endforeach ?></tbody></table>
      <?php endif ?>
    </div>

    <div class="atl-card">
      <div class="card-header d-flex align-items-center"><span><i class="bi bi-patch-check me-2"></i>Firma de reportes</span>
        <a class="btn btn-sm btn-outline-primary ms-auto" href="/admin/cripto/llaves-firma"><i class="bi bi-download me-1"></i>Llaves públicas</a></div>
      <div class="p-3 small">
        <div class="mb-2">Huella de la llave de firma: <span class="font-monospace fw-semibold"><?= e($llaves['huella']) ?></span> <?= $algB($llaves['alg']) ?></div>
        <div class="text-body-secondary mb-2">Cada Excel y PDF que se descarga queda firmado y registrado. Para comprobar uno, súbelo en <a href="/verificar">Verificar documento</a>.</div>
        <?php if ($ultFirmas): ?><table class="table table-sm mb-0 small"><tbody>
          <?php foreach ($ultFirmas as $f): ?><tr><td class="text-truncate" style="max-width:260px"><?= e((string) $f['archivo']) ?></td><td><?= e((string) $f['usuario']) ?></td><td class="text-nowrap"><?= fecha(str_replace('T', ' ', substr($f['fecha'], 0, 19)), true) ?></td></tr><?php endforeach ?>
        </tbody></table><?php endif ?>
      </div>
    </div>
  </div>

  <div class="col-xl-7">
    <div class="atl-card">
      <div class="card-header d-flex align-items-center"><span><i class="bi bi-archive me-2"></i>Respaldos cifrados</span>
        <form method="post" action="/admin/cripto/respaldar" class="ms-auto" id="fResp"><?= csrf_field() ?>
          <button class="btn btn-sm btn-primary" <?= array_filter($dest, fn($d) => $d['activo']) ? '' : 'disabled' ?>><i class="bi bi-archive me-1"></i>Respaldar ahora</button></form></div>
      <div class="px-3 pt-2 small text-body-secondary">Carpeta <code><?= e($dir) ?></code> · se conservan los últimos <?= (int) $conservar ?> · para respaldar solo cada semana usa <a href="/programaciones">Programaciones</a> (tipo «Respaldo cifrado»).</div>
      <div class="table-responsive"><table class="table table-sm mb-0 small align-middle mt-2"><thead class="table-light"><tr><th>Archivo</th><th>Tamaño</th><th>Cifrado</th><th>Para</th><th></th></tr></thead><tbody>
      <?php foreach ($resp as $r): ?>
        <tr><td><div class="fw-semibold font-monospace text-break"><?= e($r['archivo']) ?></div><div class="text-body-secondary"><?= fecha($r['creado_en'], true) ?> · <?= e((string) $r['creado_por']) ?> · <?= e((string) $r['contenido']) ?></div></td>
          <td class="text-nowrap"><?= Respaldos::tam((int) $r['bytes']) ?></td><td><?= $algB((string) $r['alg']) ?></td>
          <td><?php foreach (json_decode((string) $r['destinatarios'], true) ?: [] as $x): $p = strrpos($x, ' '); ?><div><?= e(substr($x, 0, $p)) ?> <span class="font-monospace text-body-secondary" style="font-size:.75em"><?= e(substr($x, $p + 1, 9)) ?>…</span></div><?php endforeach ?></td>
          <td class="text-end text-nowrap"><a class="btn btn-sm btn-outline-primary" href="/admin/cripto/descargar?id=<?= (int) $r['id'] ?>" title="Descargar"><i class="bi bi-download"></i></a>
            <button type="button" class="btn btn-sm btn-outline-danger" title="Borrar" onclick="respBorrar(<?= (int) $r['id'] ?>, <?= e(json_encode($r['archivo'])) ?>)"><i class="bi bi-trash"></i></button></td></tr>
      <?php endforeach ?>
      <?php if (!$resp): ?><tr><td colspan="5" class="text-body-secondary p-3">Aún no hay respaldos.</td></tr><?php endif ?>
      </tbody></table></div>
      <div class="card-footer small text-body-secondary"><i class="bi bi-terminal me-1"></i>Para abrir uno (en cualquier máquina con PHP + sodium y OpenSSL ≥ 3.5, sin red):
        <code>php bin/shikata_pq.php descifrar respaldo.tgz.shkpq mi_llave.shkkey</code></div>
    </div>
  </div>
</div>

<div class="modal fade" id="mLlave" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content">
<form method="post" action="/admin/cripto/llave/nueva" id="fLlave"><?= csrf_field() ?>
  <div class="modal-header"><h5 class="modal-title"><i class="bi bi-key text-primary me-2"></i>Nueva llave de destinatario</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body">
    <label class="form-label fw-semibold" for="llN">Nombre (quién la guarda)</label>
    <input class="form-control mb-3" name="nombre" id="llN" maxlength="80" required placeholder="Ej. Bóveda del equipo de infraestructura">
    <label class="form-label fw-semibold" for="llF">Frase de paso <span class="fw-normal text-body-secondary">(opcional, mínimo 12 caracteres)</span></label>
    <input class="form-control" type="password" name="frase" id="llF" autocomplete="new-password" minlength="12">
    <div class="form-text">Protege el archivo de la llave con Argon2id. Si la olvidas, la llave no sirve.</div>
    <div class="alert alert-warning small mt-3 mb-0"><i class="bi bi-exclamation-triangle me-1"></i>Se descarga <b>una sola vez</b> el archivo <code>.shkkey</code> con la llave privada: Shikata solo guarda la pública.
      Guárdalo fuera de este servidor (bóveda de contraseñas o medio offline). Sin él no se pueden abrir los respaldos.</div>
  </div>
  <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-primary"><i class="bi bi-download me-1"></i>Generar y descargar</button></div>
</form></div></div></div>

<div class="modal fade" id="mBorrar" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content">
<form method="post" action="/admin/cripto/borrar"><?= csrf_field() ?><input type="hidden" name="id" id="rDelId">
  <div class="modal-header"><h5 class="modal-title"><i class="bi bi-trash text-danger me-2"></i>Borrar respaldo</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body">¿Borrar <b class="font-monospace" id="rDelN"></b>? El archivo se elimina de este servidor y no se puede recuperar.</div>
  <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-danger"><i class="bi bi-trash me-1"></i>Borrar</button></div>
</form></div></div></div>

<?php ob_start() ?>
<script>
function respBorrar(id, n) { document.getElementById('rDelId').value = id; document.getElementById('rDelN').textContent = n; bootstrap.Modal.getOrCreateInstance(document.getElementById('mBorrar')).show(); }
(() => {
  // La llave se descarga como archivo: al terminar se recarga la página para mostrarla en la lista
  document.getElementById('fLlave').addEventListener('submit', () => setTimeout(() => location.reload(), 2500));
  document.getElementById('fResp')?.addEventListener('submit', e => { const b = e.target.querySelector('button'); b.disabled = true; b.insertAdjacentHTML('afterbegin', '<span class="spinner-border spinner-border-sm me-1"></span>'); });
})();
</script>
<?php $scripts = ($scripts ?? '') . ob_get_clean() ?>
