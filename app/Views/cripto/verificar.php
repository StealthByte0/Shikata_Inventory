<?php
$ok = fn($b, $t) => $b === null ? '<span class="text-body-tertiary"><i class="bi bi-dash-circle me-1"></i>' . $t . ': no aplica</span>'
    : ($b ? '<span class="text-success"><i class="bi bi-check-circle-fill me-1"></i>' . $t . ': válida</span>' : '<span class="text-danger"><i class="bi bi-x-circle-fill me-1"></i>' . $t . ': NO válida</span>');
?>
<div class="row g-3">
  <div class="col-xl-5">
    <div class="atl-card p-4">
      <h6 class="mb-2"><i class="bi bi-patch-check text-primary me-2"></i>¿Este reporte salió de Shikata tal cual?</h6>
      <p class="small text-body-secondary">Cada Excel y PDF que genera Shikata queda firmado con <b>ML-DSA-65</b> (firma postcuántica, estándar NIST FIPS 204) y <b>Ed25519</b>.
        Sube el archivo y se comprueba que no cambió ni un byte. El archivo no se guarda.</p>
      <form method="post" action="/verificar" enctype="multipart/form-data"><?= csrf_field() ?>
        <input class="form-control mb-2" type="file" name="archivo" required>
        <button class="btn btn-primary"><i class="bi bi-search me-1"></i>Verificar</button>
      </form>
      <div class="small text-body-secondary mt-3">Llave de firma de esta instalación: <span class="font-monospace"><?= e($llaves['huella']) ?></span></div>
    </div>
  </div>
  <div class="col-xl-7">
    <?php if ($res): $f = $res['firma']; $r = $res['res']; ?>
      <?php if (!$f): ?>
        <div class="alert alert-danger"><h6 class="alert-heading"><i class="bi bi-x-octagon me-1"></i>No hay firma de Shikata para este archivo</h6>
          <div class="small"><b><?= e($res['nombre']) ?></b> (<?= number_format($res['bytes']) ?> bytes) no coincide con ningún reporte generado aquí. O lo generó otra instalación,
          o lo modificaron después de descargarlo (aunque sea abrirlo y volverlo a guardar cambia su contenido).</div>
          <div class="small font-monospace mt-2 text-break">SHA-256 <?= e($res['sha256']) ?></div></div>
      <?php else: ?>
        <div class="alert alert-<?= $r['valida'] ? 'success' : 'danger' ?>">
          <h6 class="alert-heading"><i class="bi bi-<?= $r['valida'] ? 'patch-check-fill' : 'x-octagon' ?> me-1"></i><?= $r['valida'] ? 'Auténtico: es exactamente el reporte que generó Shikata' : 'La firma no es válida' ?></h6>
          <div class="small">
            <div><b><?= e((string) $f['archivo']) ?></b> · descargado por <b><?= e((string) ($f['usuario'] ?: 'el programador')) ?></b> el <?= fecha(str_replace('T', ' ', substr($f['fecha'], 0, 19)), true) ?></div>
            <div class="mt-2 d-flex flex-wrap gap-3"><?= $ok($r['mldsa'], 'ML-DSA-65 (postcuántica)') ?><?= $ok($r['ed25519'], 'Ed25519') ?></div>
            <?php if (!$r['llave_actual']): ?><div class="mt-2 text-warning-emphasis"><i class="bi bi-exclamation-triangle me-1"></i>Se firmó con otra llave (<?= e($f['llave']) ?>): la de esta instalación cambió.</div><?php endif ?>
            <div class="font-monospace mt-2 text-break">SHA-256 <?= e($res['sha256']) ?></div>
          </div>
          <a class="btn btn-sm btn-outline-secondary mt-3" href="/verificar/paquete?id=<?= (int) $f['id'] ?>"><i class="bi bi-download me-1"></i>Firma para verificar fuera de Shikata</a>
        </div>
      <?php endif ?>
    <?php else: ?>
      <div class="atl-card p-4 small text-body-secondary">
        <h6 class="text-body">Verificar sin Shikata</h6>
        Descarga aquí el paquete de firma (<code>.firma.json</code>) y, en cualquier máquina con PHP y OpenSSL 3.5 o más nuevo:
        <pre class="bg-body-tertiary border rounded p-2 mt-2 mb-0">php bin/shikata_pq.php verificar reporte.pdf reporte.pdf.firma.json</pre>
        El comando revisa que el SHA-256 del archivo coincida y que las dos firmas (ML-DSA-65 y Ed25519) sean válidas con las llaves públicas incluidas. Compara la huella con la de arriba.
      </div>
    <?php endif ?>
  </div>
</div>
