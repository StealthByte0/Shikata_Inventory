<?php
use App\Services\Cve;
$tab = 'avisos'; require __DIR__ . '/_tabs.php';
?>
<div class="atl-card">
  <div class="card-header d-flex flex-wrap align-items-center gap-2">
    <span><i class="bi bi-bug me-2"></i>Avisos pendientes en la flota</span>
    <small class="text-body-secondary">último escaneo de <?= (int) $escaneados ?> servidor(es)</small>
    <form class="ms-auto d-flex gap-1" method="get" action="/cve/avisos">
      <input type="search" class="form-control form-control-sm" name="q" value="<?= e($q) ?>" placeholder="CVE-2024-6387, openssh, RHSA-…" style="width:260px" aria-label="Buscar CVE, paquete o aviso">
      <button class="btn btn-sm btn-primary"><i class="bi bi-search"></i></button>
      <a class="btn btn-sm btn-outline-secondary" href="/cve/avisos?<?= http_build_query(array_filter(['q' => $q, 'csv' => 1])) ?>"><i class="bi bi-filetype-csv me-1"></i>CSV</a>
    </form>
  </div>
  <?php if ($q !== ''): ?><div class="px-3 py-2 small border-bottom"><?= count($rows) ?> aviso(s) con «<b><?= e($q) ?></b>» · <a href="/cve/avisos">quitar filtro</a></div><?php endif ?>
  <table class="table table-sm table-hover align-middle mb-0 small atl-dt" data-pagina="50" id="tAv">
    <thead class="table-light"><tr><th>Aviso</th><th>Severidad</th><th>Qué corrige</th><th>CVE</th><th>CVSS máx</th><th>Servidores</th><th>Fecha</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): [$st, $sc, $ord] = Cve::SEV[$r['severidad']] ?? [$r['severidad'], 'secondary', 0]; $cv = array_column(json_decode($r['cves'], true) ?: [], 0); ?>
      <tr>
        <td class="text-nowrap"><a class="fw-semibold" href="/cve/aviso?a=<?= urlencode($r['aviso']) ?>"><?= e($r['aviso']) ?></a></td>
        <td data-order="<?= $ord ?>"><span class="badge text-bg-<?= $sc ?>"><?= e($st) ?></span></td>
        <td style="white-space:normal;min-width:240px"><?= e($r['titulo']) ?></td>
        <td style="white-space:normal;max-width:280px" class="text-body-secondary"><?= e(implode(', ', array_slice($cv, 0, 4))) ?><?= count($cv) > 4 ? ' +' . (count($cv) - 4) : '' ?></td>
        <td><?= $r['cvss_max'] !== null ? e($r['cvss_max']) : '—' ?></td>
        <td data-order="<?= (int) $r['servidores'] ?>"><a class="fw-semibold" href="/cve/aviso?a=<?= urlencode($r['aviso']) ?>"><?= (int) $r['servidores'] ?></a><?= $r['solo_reinicio'] ? ' <span class="text-body-secondary" title="En estos solo falta reiniciar">(' . (int) $r['solo_reinicio'] . ' solo reiniciar)</span>' : '' ?></td>
        <td class="text-nowrap"><?= e((string) $r['fecha_aviso']) ?></td>
      </tr>
    <?php endforeach ?>
    <?php if (!$rows): ?><tr><td colspan="7" class="text-body-secondary"><?= $escaneados ? 'Ningún aviso pendiente' . ($q !== '' ? ' con ese texto' : '') . '.' : 'Todavía no hay escaneos. Ve a Servidores y usa «Escanear CVE».' ?></td></tr><?php endif ?>
    </tbody>
  </table>
</div>
