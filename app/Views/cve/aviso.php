<?php
use App\Services\Cve;
$tab = 'avisos'; require __DIR__ . '/_tabs.php';
[$st, $sc] = Cve::SEV[$x['severidad']] ?? [$x['severidad'], 'secondary'];
$cv = json_decode($x['cves'], true) ?: [];
?>
<div class="atl-card p-4 mb-3">
  <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
    <h5 class="mb-0"><i class="bi bi-bug me-2"></i><?= e($x['aviso']) ?></h5><span class="badge text-bg-<?= $sc ?>"><?= e($st) ?></span>
    <span class="text-body-secondary small"><?= e((string) $x['fecha_aviso']) ?></span>
    <a class="ms-auto small" href="<?= e($x['url']) ?>" target="_blank" rel="noopener">Ver en Red Hat <i class="bi bi-box-arrow-up-right"></i></a>
  </div>
  <div class="mb-2"><?= e($x['titulo']) ?></div>
  <div><?php foreach ($cv as $c): ?><a class="badge text-bg-light border text-decoration-none fw-normal me-1 mb-1" href="https://access.redhat.com/security/cve/<?= e($c[0]) ?>" target="_blank" rel="noopener"><?= e($c[0]) ?><?= $c[1] !== null ? ' · ' . e($c[1]) : '' ?></a><?php endforeach ?></div>
  <div class="small text-body-secondary mt-2"><i class="bi bi-terminal me-1"></i>Corregir en un servidor: <code>dnf update --advisory=<?= e($x['aviso']) ?></code> (revisa antes con <code>--assumeno</code>).</div>
</div>
<div class="atl-card">
  <div class="card-header"><i class="bi bi-hdd-stack me-2"></i><?= count($rows) ?> servidor(es) lo tienen pendiente</div>
  <table class="table table-sm align-middle mb-0 small atl-dt" data-pagina="50">
    <thead class="table-light"><tr><th>Servidor</th><th>Paquetes (instalado → corrige)</th><th>Escaneado</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
      <tr><td><a class="fw-semibold" href="/cve/servidor?id=<?= (int) $r['servidor_id'] ?>"><?= e($r['host']) ?></a><?= $r['prod'] ? ' <span class="badge text-bg-danger">PROD</span>' : '' ?><?= $r['reinicio'] ? ' <span class="badge text-bg-secondary">solo reiniciar</span>' : '' ?>
        <div class="text-body-secondary"><code class="small"><?= e((string) $r['ip']) ?></code></div></td>
        <td><?php foreach (json_decode($r['paquetes'], true) ?: [] as [$n, $i, $f]): ?><div><b><?= e($n) ?></b> <span class="text-body-secondary"><?= e($i) ?></span> → <span class="text-success-emphasis"><?= e($f) ?></span></div><?php endforeach ?></td>
        <td class="text-nowrap"><?= fecha($r['fecha'], true) ?></td></tr>
    <?php endforeach ?>
    </tbody>
  </table>
</div>
