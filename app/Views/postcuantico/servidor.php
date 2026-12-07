<?php
use App\Services\Postcuantico as PQ;
$lista = function (?string $json, string $tipo, array $deb) use ($e): string {
    $malos = array_column(array_filter($deb, fn($d) => $d[0] === $tipo), 2, 1);
    $h = '';
    foreach (json_decode((string) $json, true) ?: [] as $a) {
        $cls = isset($malos[$a]) ? 'text-bg-danger' : (isset(PQ::HIBRIDOS[$a]) ? 'text-bg-success' : 'text-bg-light border');
        $t = $malos[$a] ?? (PQ::HIBRIDOS[$a] ?? '');
        $h .= '<span class="badge ' . $cls . ' fw-normal font-monospace me-1 mb-1"' . ($t ? ' title="' . e($t) . '"' : '') . '>' . e($a) . ($a === ($e['negociado'] ?? null) ? ' <i class="bi bi-check2-circle" title="el que usa Shikata"></i>' : '') . '</span>';
    }
    return $h ?: '<span class="text-body-tertiary">—</span>';
};
?>
<div class="mb-3"><a href="/postcuantico" class="small text-decoration-none">← Preparación postcuántica</a></div>
<div class="atl-card p-4 mb-3">
  <div class="d-flex flex-wrap align-items-center gap-3">
    <div><h5 class="mb-0"><i class="bi bi-shield-lock text-primary me-2"></i><?= e($s['hostname']) ?></h5>
      <small class="text-body-secondary font-monospace"><?= e($s['ip_acceso']) ?></small> <small class="text-body-secondary">· <?= e((string) $s['so']) ?></small></div>
    <?php if ($e): [$t, $c, $i] = PQ::NIVELES[$e['nivel']]; ?>
      <span class="badge fs-6 ms-auto text-bg-<?= $c ?><?= $c === 'warning' ? ' text-dark' : '' ?>"><i class="bi bi-<?= $i ?> me-1"></i><?= e($t) ?></span>
    <?php endif ?>
  </div>
  <?php if (!$e): ?><div class="text-body-secondary mt-3">Aún no se revisa. Márcalo en la lista y dale «Revisar».</div>
  <?php else: ?>
    <div class="row g-3 mt-1 small">
      <div class="col-md-3"><div class="text-body-secondary">SSH</div><div class="fw-semibold"><?= e((string) $e['banner']) ?></div></div>
      <div class="col-md-3"><div class="text-body-secondary">Intercambio que usa Shikata</div><div class="fw-semibold font-monospace"><?= e((string) $e['negociado'] ?: '—') ?></div></div>
      <div class="col-md-3"><div class="text-body-secondary">Revisado</div><div class="fw-semibold"><?= fecha($e['fecha'], true) ?></div></div>
      <div class="col-md-3"><div class="text-body-secondary">Algoritmos débiles</div><div class="fw-semibold"><?= count(json_decode((string) $e['debiles'], true) ?: []) ?></div></div>
    </div>
    <div class="alert alert-<?= $e['nivel'] === 'hibrido' && !json_decode((string) $e['debiles'], true) ? 'success' : 'warning' ?> small mt-3 mb-0"><i class="bi bi-lightbulb me-1"></i><b>Qué hacer:</b> <?= e(PQ::recomendacion($e)) ?></div>
  <?php endif ?>
</div>

<?php if ($e && $e['estado'] === 'ok'): $deb = json_decode((string) $e['debiles'], true) ?: []; ?>
<div class="atl-card mb-3">
  <div class="card-header"><i class="bi bi-list-ul me-2"></i>Lo que anuncia el servidor
    <span class="small text-body-secondary ms-2"><span class="badge text-bg-success fw-normal">híbrido postcuántico</span> <span class="badge text-bg-danger fw-normal">débil</span> <i class="bi bi-check2-circle"></i> el que usa Shikata</span></div>
  <table class="table table-sm mb-0 small align-middle">
    <tbody>
      <tr><th style="width:170px">Intercambio de llaves</th><td><?= $lista($e['kex'], 'kex', $deb) ?></td></tr>
      <tr><th>Llaves de host</th><td><?= $lista($e['hostkey'], 'hostkey', $deb) ?></td></tr>
      <tr><th>Cifrados</th><td><?= $lista($e['cifrados'], 'cifrado', $deb) ?></td></tr>
      <tr><th>MAC</th><td><?= $lista($e['macs'], 'mac', $deb) ?></td></tr>
    </tbody>
  </table>
</div>
<?php endif ?>

<?php if (count($hist) > 1): ?>
<div class="atl-card">
  <div class="card-header"><i class="bi bi-clock-history me-2"></i>Historial</div>
  <table class="table table-sm mb-0 small align-middle"><thead class="table-light"><tr><th>Fecha</th><th>SSH</th><th>Nivel</th><th>Intercambio</th><th>Débiles</th></tr></thead><tbody>
  <?php foreach ($hist as $h): [$t, $c] = PQ::NIVELES[$h['nivel']]; ?>
    <tr><td><?= fecha($h['fecha'], true) ?></td><td><?= e((string) $h['version']) ?></td><td><span class="badge text-bg-<?= $c ?><?= $c === 'warning' ? ' text-dark' : '' ?>"><?= e($t) ?></span></td>
      <td class="font-monospace"><?= e((string) ($h['negociado'] ?: $h['error'])) ?></td><td><?= count(json_decode((string) $h['debiles'], true) ?: []) ?></td></tr>
  <?php endforeach ?>
  </tbody></table>
</div>
<?php endif ?>
