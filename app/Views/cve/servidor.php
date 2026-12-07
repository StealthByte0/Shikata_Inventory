<?php
use App\Services\Cve;
$tab = 'servidores'; require __DIR__ . '/_tabs.php';
$ok = $e && $e['estado'] === 'ok';
$cvssCls = fn($v) => $v === null ? 'secondary' : ($v >= 9 ? 'danger' : ($v >= 7 ? 'warning' : ($v >= 4 ? 'info' : 'secondary')));
?>
<div class="atl-card p-4 mb-3">
  <div class="d-flex flex-wrap align-items-start gap-3">
    <div><h5 class="mb-1"><i class="bi bi-hdd me-2"></i><?= e($s['hostname']) ?></h5>
      <div class="small text-body-secondary"><code><?= e((string) $s['ip_acceso']) ?></code> · <?= e((string) $s['so']) ?>
        <?php if ($e): ?> · escaneado <?= fecha($e['fecha'], true) ?><?= $e['paquetes'] ? ' · ' . (int) $e['paquetes'] . ' paquetes' : '' ?><?php endif ?></div>
      <?php if ($ok): ?><div class="small text-body-secondary">Kernel que corre <code><?= e((string) $e['kernel_corre']) ?></code><?= $e['kernel_instalado'] ? ' · el más nuevo instalado <code>' . e($e['kernel_instalado']) . '</code>' : '' ?>
        <?= $e['reinicio'] ? ' <span class="badge text-bg-secondary"><i class="bi bi-arrow-clockwise me-1"></i>falta reiniciar</span>' : '' ?></div><?php endif ?>
    </div>
    <div class="ms-auto d-flex gap-1">
      <?php if (count($hist) > 1): ?>
      <select class="form-select form-select-sm" style="width:auto" onchange="location='/cve/servidor?id=<?= (int) $s['id'] ?>&e=' + this.value" aria-label="Escaneo">
        <?php foreach ($hist as $x): ?><option value="<?= (int) $x['id'] ?>" <?= $e && $x['id'] == $e['id'] ? 'selected' : '' ?>><?= fecha($x['fecha'], true) ?> · <?= $x['estado'] === 'ok' ? (int) $x['criticos'] . ' crít / ' . (int) $x['importantes'] . ' imp / ' . (int) $x['cves'] . ' CVE' : e($x['estado']) ?></option><?php endforeach ?>
      </select><?php endif ?>
      <?php if ($ok): ?><a class="btn btn-sm btn-outline-secondary" href="/cve/servidor?id=<?= (int) $s['id'] ?>&e=<?= (int) $e['id'] ?>&csv=1"><i class="bi bi-filetype-csv me-1"></i>CSV</a><?php endif ?>
    </div>
  </div>
  <?php if ($ok): ?>
  <div class="row g-3 mt-1">
    <?php foreach ([['Críticos', $e['criticos'], 'danger', 'shield-exclamation'], ['Importantes', $e['importantes'], 'warning', 'exclamation-triangle'], ['Moderados', $e['moderados'], 'info', 'exclamation-circle'],
                   ['Bajos', $e['bajos'], 'secondary', 'dash-circle'], ['CVE distintos', $e['cves'], 'primary', 'bug'], ['CVSS máx', $e['cvss_max'] ?? '—', 'primary', 'speedometer2']] as [$t, $n, $c, $i]): ?>
      <div class="col-6 col-md-2"><div class="sg-kpi"><i class="bi bi-<?= $i ?> ico" style="background:var(--bs-<?= $c ?>-bg-subtle);color:var(--bs-<?= $c ?>)"></i><div><div class="v"><?= e((string) $n) ?></div><div class="t"><?= $t ?></div></div></div></div>
    <?php endforeach ?>
  </div>
  <?php endif ?>
</div>

<?php if (!$e): ?>
  <div class="alert alert-info">Este servidor no se ha escaneado. Márcalo en <a href="/cve">Servidores</a> y usa <b>Escanear CVE</b>.</div>
<?php elseif (!$ok): ?>
  <div class="alert alert-<?= $e['estado'] === 'sin_fuente' ? 'warning' : 'danger' ?>"><?= e((string) $e['error']) ?></div>
<?php elseif (!$h): ?>
  <div class="alert alert-success"><i class="bi bi-check-circle-fill me-1"></i>Sin avisos pendientes: todos los paquetes están en la versión que corrige o en una más nueva.</div>
<?php else: ?>
<div class="atl-card">
  <div class="card-header d-flex flex-wrap align-items-center gap-2">
    <span><i class="bi bi-bug me-2"></i>Avisos pendientes</span>
    <div class="btn-group btn-group-sm" id="chips">
      <button type="button" class="btn btn-primary" data-f="">Todos (<?= count($h) ?>)</button>
      <?php foreach (Cve::SEV as $k => [$t, $c]): $n = count(array_filter($h, fn($x) => $x['severidad'] === $k)); if (!$n) continue; ?>
        <button type="button" class="btn btn-outline-secondary" data-f="<?= $k ?>"><?= $t ?> (<?= $n ?>)</button>
      <?php endforeach ?>
    </div>
    <input type="search" class="form-control form-control-sm ms-auto" id="buscar" placeholder="CVE, paquete, aviso…" style="max-width:240px" aria-label="Buscar">
  </div>
  <div class="px-3 py-2 small text-body-secondary border-bottom"><i class="bi bi-terminal me-1"></i>Para corregir todo lo de seguridad en el servidor: <code>dnf update --security</code> (RHEL 7: <code>yum update --security</code>). Un aviso suelto: <code>dnf update --advisory=RHSA-…</code>. Revísalo antes con <code>--assumeno</code>.</div>
  <table class="table table-sm align-middle mb-0 small" id="tH">
    <thead class="table-light"><tr><th>Aviso</th><th>Severidad</th><th>Qué corrige</th><th>CVE</th><th>Paquetes (instalado → corrige)</th><th>Fecha</th></tr></thead>
    <tbody>
    <?php foreach ($h as $x): $cv = json_decode($x['cves'], true) ?: []; $pq = json_decode($x['paquetes'], true) ?: []; [$st, $sc] = Cve::SEV[$x['severidad']] ?? [$x['severidad'], 'secondary']; ?>
      <tr data-sev="<?= e($x['severidad']) ?>" data-txt="<?= e(mb_strtolower($x['aviso'] . ' ' . $x['titulo'] . ' ' . implode(' ', array_column($cv, 0)) . ' ' . implode(' ', array_column($pq, 0)))) ?>">
        <td class="text-nowrap"><a href="<?= e($x['url']) ?>" target="_blank" rel="noopener"><?= e($x['aviso']) ?></a>
          <div><a class="small text-body-secondary" href="/cve/aviso?a=<?= urlencode($x['aviso']) ?>">¿quién más lo tiene?</a></div></td>
        <td><span class="badge text-bg-<?= $sc ?>"><?= e($st) ?></span><?= $x['reinicio'] ? '<div><span class="badge text-bg-light border mt-1" title="El paquete ya está actualizado; falta reiniciar para que corra el kernel nuevo"><i class="bi bi-arrow-clockwise"></i> solo reiniciar</span></div>' : '' ?></td>
        <td style="min-width:220px;white-space:normal"><?= e($x['titulo']) ?></td>
        <td style="min-width:200px;white-space:normal">
          <?php foreach (array_slice($cv, 0, 6) as $c): ?><a class="badge text-bg-<?= $cvssCls($c[1]) ?> bg-opacity-75 text-decoration-none fw-normal me-1 mb-1" href="https://access.redhat.com/security/cve/<?= e($c[0]) ?>" target="_blank" rel="noopener" title="CVSS3 <?= e((string) ($c[1] ?? '—')) ?> · <?= e($c[2]) ?>"><?= e($c[0]) ?><?= $c[1] !== null ? ' · ' . e($c[1]) : '' ?></a><?php endforeach ?>
          <?php if (count($cv) > 6): ?><details class="d-inline"><summary class="small">+<?= count($cv) - 6 ?> más</summary>
            <?php foreach (array_slice($cv, 6) as $c): ?><a class="badge text-bg-<?= $cvssCls($c[1]) ?> bg-opacity-75 text-decoration-none fw-normal me-1 mb-1" href="https://access.redhat.com/security/cve/<?= e($c[0]) ?>" target="_blank" rel="noopener"><?= e($c[0]) ?><?= $c[1] !== null ? ' · ' . e($c[1]) : '' ?></a><?php endforeach ?></details><?php endif ?>
        </td>
        <td style="white-space:normal;min-width:260px"><?php $pqLinea = fn($p) => '<div><b>' . e($p[0]) . '</b> <span class="text-body-secondary">' . e($p[1]) . '</span> → <span class="text-success-emphasis">' . e($p[2]) . '</span></div>'; ?>
          <?= implode('', array_map($pqLinea, array_slice($pq, 0, 3))) ?><?php if (count($pq) > 3): ?><details><summary class="small">+<?= count($pq) - 3 ?> paquetes más</summary><?= implode('', array_map($pqLinea, array_slice($pq, 3))) ?></details><?php endif ?></td>
        <td class="text-nowrap"><?= e((string) $x['fecha_aviso']) ?></td>
      </tr>
    <?php endforeach ?>
    </tbody>
  </table>
  <div class="small text-body-secondary px-3 py-2 border-top"><i class="bi bi-database me-1"></i>Fuente <?= e(strtoupper((string) $e['fuente'])) ?> de Red Hat generada el <?= e((string) $e['fuente_fecha']) ?>.<?= $e['error'] ? ' ' . e($e['error']) : '' ?>
    Si el servidor está en un canal EUS/E4S (versión menor fija), algunos avisos pueden estar corregidos ahí con otra versión.</div>
</div>
<?php ob_start() ?>
<script>
(() => {
  const filas = [...document.querySelectorAll('#tH tbody tr')]; let f = '', q = '';
  const pintar = () => filas.forEach(r => r.hidden = !((!f || r.dataset.sev === f) && (!q || r.dataset.txt.includes(q))));
  document.querySelectorAll('#chips [data-f]').forEach(b => b.addEventListener('click', () => { f = b.dataset.f;
    document.querySelectorAll('#chips [data-f]').forEach(x => x.className = 'btn ' + (x === b ? 'btn-primary' : 'btn-outline-secondary')); pintar(); }));
  document.getElementById('buscar').addEventListener('input', e => { q = e.target.value.trim().toLowerCase(); pintar(); });
})();
</script>
<?php $scripts = ($scripts ?? '') . ob_get_clean() ?>
<?php endif ?>
