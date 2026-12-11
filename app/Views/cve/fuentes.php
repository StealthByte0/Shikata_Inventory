<?php
use App\Services\Cve;
$tab = 'fuentes'; require __DIR__ . '/_tabs.php';
$esAdmin = puede('admin');
?>
<div class="atl-card mb-3">
  <div class="card-header d-flex align-items-center gap-2"><span><i class="bi bi-cloud-download me-2"></i>Fuentes de CVE</span>
    <div class="ms-auto d-flex gap-1">
      <form method="post" action="/cve/reevaluar"><?= csrf_field() ?><input type="hidden" name="volver" value="fuentes">
        <button class="btn btn-sm btn-outline-secondary" title="Comparar los últimos escaneos contra estas fuentes sin entrar a los servidores"><i class="bi bi-arrow-repeat me-1"></i>Re-evaluar escaneos</button></form>
      <?php if ($esAdmin): ?><form method="post" action="/admin/cve/fuentes/actualizar" id="fAct"><?= csrf_field() ?>
        <button class="btn btn-sm btn-primary" id="bAct"><i class="bi bi-cloud-download me-1"></i>Actualizar ahora</button></form><?php endif ?>
    </div>
  </div>
  <table class="table table-sm align-middle mb-0 small">
    <thead class="table-light"><tr><th>SO</th><th>Estado</th><th>Generada por el proveedor</th><th>Bajada a Shikata</th><th>Avisos con CVE</th><th>Paquetes cubiertos</th><th>Origen</th></tr></thead>
    <tbody>
    <?php foreach ($fuentes as $f): ?>
      <tr><td><b><?= e($f['nombre']) ?></b></td>
        <td><?= $f['existe'] ? '<span class="badge text-bg-success">lista</span>' : '<span class="badge text-bg-warning">falta</span>' ?></td>
        <td><?= e(str_replace('T', ' ', (string) $f['generado'])) ?: '—' ?></td><td><?= $f['actualizado'] ? fecha($f['actualizado'], true) : '—' ?></td>
        <td><?= $f['avisos'] !== null ? number_format($f['avisos']) : '—' ?></td><td><?= $f['paquetes'] !== null ? number_format($f['paquetes']) : '—' ?></td>
        <td class="text-body-secondary" style="max-width:320px;white-space:normal"><?= e((string) ($f['origen'] ?? $f['url'])) ?></td></tr>
    <?php endforeach ?>
    <?php foreach (Cve::SIN_FUENTE as $k => $m): ?>
      <tr class="text-body-secondary"><td><?= e(['rhel10' => 'Red Hat Enterprise Linux 10', 'ubuntu' => 'Ubuntu', 'debian' => 'Debian', 'suse' => 'SUSE'][$k] ?? $k) ?></td><td><span class="badge text-bg-light border">sin fuente</span></td><td colspan="5" style="white-space:normal"><?= e($m) ?></td></tr>
    <?php endforeach ?>
    </tbody>
  </table>
  <div class="small text-body-secondary px-3 py-2 border-top">
    Se bajan solas al escanear si tienen más de <?= Cve::VIGENCIA_FUENTE_H ?> h. Son los OVAL oficiales de Red Hat: por cada aviso (RHSA) traen sus CVE y la versión de cada paquete que lo corrige.
    Se usa el flujo principal de cada versión; los servidores en EUS/E4S (versión menor fija) pueden salir con avisos que en su canal ya se corrigieron con otra versión.
  </div>
</div>

<?php if ($esAdmin): ?>
<div class="atl-card">
  <div class="card-header"><i class="bi bi-upload me-2"></i>Subir una fuente a mano (Shikata sin internet)</div>
  <form method="post" action="/admin/cve/fuentes/subir" enctype="multipart/form-data" class="p-3 row g-2 align-items-end"><?= csrf_field() ?>
    <div class="col-md-2"><label class="form-label small" for="fVer">Versión</label>
      <select class="form-select form-select-sm" name="ver" id="fVer"><?php foreach (array_keys(Cve::FUENTES['rhel']['versiones']) as $v): ?><option value="<?= e($v) ?>">RHEL <?= e($v) ?></option><?php endforeach ?></select></div>
    <div class="col-md-6"><label class="form-label small" for="fArch">Archivo <code>rhel-N.oval.xml.bz2</code></label><input type="file" class="form-control form-control-sm" name="oval" id="fArch" accept=".bz2,.xml" required></div>
    <div class="col-md-2"><button class="btn btn-sm btn-primary w-100"><i class="bi bi-upload me-1"></i>Cargar</button></div>
    <div class="col-12 small text-body-secondary">Bájalo en una máquina con internet de <code>https://security.access.redhat.com/data/oval/v2/RHEL9/rhel-9.oval.xml.bz2</code> (cambia el 9 por la versión). Para <b>RHEL 7</b> usa <code>RHEL7/rhel-7-els.oval.xml.bz2</code>: el <code>rhel-7.oval</code> normal dejó de actualizarse en julio de 2024.</div>
  </form>
</div>
<?php endif ?>
<?php ob_start() ?>
<script>
document.getElementById('fAct')?.addEventListener('submit', () => { const b = document.getElementById('bAct'); b.disabled = true; b.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Bajando y procesando… (hasta 1 min)'; });
</script>
<?php $scripts = ($scripts ?? '') . ob_get_clean() ?>
